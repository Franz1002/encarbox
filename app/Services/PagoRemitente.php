<?php

namespace App\Services;

use App\Filament\Resources\PackageResource;
use App\Models\Bitacora;
use App\Models\Movimiento;
use App\Models\Package;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * El remitente que paga el almacenaje al dejar el paquete (20 de noviembre, a pedido de Franz). Lo de siempre es que lo
 * pague el destinatario al retirar; si el remitente (un vendedor) prefiere pagarlo él, se marca en el registro, paquete
 * por paquete.
 *
 * Lo que eligió Franz: paga la tarifa del paquete, que cubre los primeros 7 días; si el destinatario lo retira después,
 * paga solo los períodos que empezaron desde ahí. Va en el recibo impreso y en el PDF del remitente, y al retirar no hay
 * nada que cobrar ni que imprimir.
 *
 * Entra a la caja al registrar, como el primer período de cualquier paquete ("Almacenaje", tipo registro), con quien
 * registró y cómo pagó. Y cuenta como almacenaje ya pagado (`packages.almacenaje_pagado`), igual que lo que se paga con
 * un domicilio: así Entregar paquete, "A cobrar hoy" y el cobro del domicilio lo descuentan solos. Aparte queda cuánto
 * pagó el remitente y cómo (`remitente_pago`, `remitente_pago_metodo`), para decirlo en los recibos y en el detalle.
 */
class PagoRemitente
{
    public const CONCEPTO = 'Almacenaje (primeros %d días): lo pagó el remitente al dejarlo';

    /** El del ajuste en negativo de quitar(): con él, el Excel del contador no cuenta ese pago como cobrado. */
    public const CONCEPTO_QUITADO = 'Se quitó el pago del remitente: se había marcado por error';

    /**
     * Al registrar, dentro de la misma transacción que crea el paquete: si algo falla, no queda ni el paquete ni el pago.
     * Con la tarifa en 0 no hay nada que cobrar.
     *
     * $caja: la sucursal a cuya caja entra la plata, cuando el paquete viaja a otra (lo elige quien registra:
     * App\Services\Traslados). Sin decirla, la del paquete.
     */
    public static function cobrar(Package $paquete, string $metodo, ?int $caja = null): void
    {
        if (! array_key_exists($metodo, PackageResource::METODOS_PAGO)) {
            throw new InvalidArgumentException("Cómo pagó el remitente: «{$metodo}» no es una forma de pago.");
        }

        $monto = round((float) $paquete->costo_almacenaje, 2);

        if ($monto <= 0) {
            return;
        }

        $paquete->forceFill([
            'remitente_pago' => $monto,
            'remitente_pago_metodo' => $metodo,
            'almacenaje_pagado' => round((float) $paquete->almacenaje_pagado + $monto, 2),
        ])->save();

        Movimiento::create([
            'sucursal_id' => $caja,
            'tipo' => 'registro',
            'package_id' => $paquete->id,
            'codigo' => $paquete->codigo,
            'lote' => $paquete->lote,
            'monto' => $monto,
            'metodo' => $metodo,
            'concepto' => sprintf(self::CONCEPTO, (int) config('encarbox.periodo_dias')),
            'calculado' => $monto,
            'modificado' => false,
        ]);
    }

    /** ¿Lo pagó el remitente? */
    public static function pagado(Package $paquete): bool
    {
        return (float) $paquete->remitente_pago > 0;
    }

    /** «Bs 3.00 en efectivo», para el personal y los recibos. */
    public static function texto(Package $paquete): string
    {
        $metodo = $paquete->remitente_pago_metodo === 'qr' ? 'por QR' : 'en efectivo';

        return CobroDomicilio::bs((float) $paquete->remitente_pago) . ' ' . $metodo;
    }

    /**
     * «Quitar el pago del remitente», solo el administrador: para cuando se marcó por error. Mientras el paquete espera
     * y su domicilio no se cobró (ese cobro ya lo contó). En la caja va como un ajuste en negativo, con la misma forma
     * de pago (el libro de caja no se borra), y queda en la bitácora. Revisa y cambia en una sola consulta: si dos lo
     * tocan a la vez, cuenta una vez.
     */
    public static function quitar(Package $paquete): bool
    {
        return DB::transaction(function () use ($paquete): bool {
            $fresco = Package::query()->find($paquete->id);

            if (! $fresco || ! self::sePuedeQuitar($fresco)) {
                return false;
            }

            $monto = round((float) $fresco->remitente_pago, 2);
            $metodo = $fresco->remitente_pago_metodo;
            $numero = number_format($monto, 2, '.', '');

            // Sin tocar updated_at: Mi ruta lo mira para saber si un "No estaba" es de hoy
            $cambio = Package::query()
                ->whereKey($fresco->id)
                ->conLugar()
                ->where('remitente_pago', $monto)
                ->whereNull('domicilio_cobrado_at')
                ->toBase()
                ->update([
                    'remitente_pago' => 0,
                    'remitente_pago_metodo' => null,
                    'almacenaje_pagado' => DB::raw("CASE WHEN almacenaje_pagado > {$numero} THEN almacenaje_pagado - {$numero} ELSE 0 END"),
                ]);

            if ($cambio !== 1) {
                return false;
            }

            Movimiento::create([
                // La misma caja donde entró: si el paquete viajó, puede no ser la de su sucursal
                'sucursal_id' => Movimiento::withoutGlobalScope(Movimiento::FILTRO_SUCURSAL)
                    ->where('package_id', $fresco->id)->where('tipo', 'registro')->latest('id')->value('sucursal_id'),
                'tipo' => 'ajuste',
                'package_id' => $fresco->id,
                'codigo' => $fresco->codigo,
                'lote' => $fresco->lote,
                'monto' => -$monto,
                'metodo' => $metodo,
                'concepto' => self::CONCEPTO_QUITADO,
            ]);

            Bitacora::anotar('cobros', 'Quitó el pago del remitente de ' . $fresco->codigo, $fresco, [
                Bitacora::cambio('Lo pagó el remitente', self::texto($fresco), 'No'),
            ]);

            return true;
        });
    }

    /** Se puede quitar mientras el paquete espera y su domicilio no se cobró (ese cobro ya contó lo pagado). */
    public static function sePuedeQuitar(Package $paquete): bool
    {
        return self::pagado($paquete)
            && in_array($paquete->estado, ['pendiente', Package::EN_CAMINO], true)
            && $paquete->domicilio_cobrado_at === null;
    }
}
