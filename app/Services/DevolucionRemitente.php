<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\User;
use App\Support\Domicilio;
use App\Support\Permisos;
use App\Support\Telefono;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * «Devolver al remitente» (28 de noviembre, a pedido de Franz): el comprador canceló el pedido y el paquete vuelve a
 * quien lo envió, en la oficina o cuando se pasa a recoger sus otros pedidos. Pasó con un paquete de su mejor
 * vendedora, a la que no se le cobró nada.
 *
 * Lo que eligió Franz, con las opciones recomendadas: un estado propio, «devuelto», que no cuenta como entregado al
 * cliente; el almacenaje se elige al devolverlo, sin cobro por defecto; se ve en la página del vendedor, en el
 * seguimiento web (sin el motivo) y en Paquetes → Entregados, con su marca; y lo hacen administradores y caja, con la
 * bitácora.
 *
 * Solo un paquete que espera en la oficina, sin domicilio: uno con un domicilio en marcha primero se quita del mapa.
 */
final class DevolucionRemitente
{
    public const MAX_MOTIVO = 160;

    /** Lo que se escribe en la ventana, para no empezar de cero. */
    public const MOTIVO_SUGERIDO = 'El comprador canceló el pedido';

    /** ¿Se puede devolver? Espera en la oficina, sin domicilio, y quien lo pide registra paquetes (admin y caja). */
    public static function puede(Package $paquete, ?User $quien = null): bool
    {
        return $paquete->estado === 'pendiente'
            && ! $paquete->domicilio
            && Permisos::puede(Permisos::REGISTRAR, $quien);
    }

    /** El almacenaje que falta pagar hoy (lo que pagó por adelantado ya no cuenta). */
    public static function porCobrar(Package $paquete): float
    {
        return max(0.0, round($paquete->almacenajeTotal() - (float) $paquete->almacenaje_pagado, 2));
    }

    /**
     * Lo devuelve: revisa y cambia en una sola consulta (si otra persona lo entregó mientras tanto, no cambia nada y
     * devuelve false). Con cobro, entra a la caja como almacenaje que pagó el remitente. Queda en la bitácora. Libera su
     * casillero solo: el casillero cuenta lo que espera.
     */
    public static function devolver(Package $paquete, User $quien, string $motivo, float $cobro = 0.0, ?string $metodo = null): bool
    {
        $motivo = trim((string) preg_replace('/\s+/u', ' ', $motivo));
        $cobro = round(max(0.0, $cobro), 2);

        if ($motivo === '') {
            throw new InvalidArgumentException('Escribe por qué se devuelve.');
        }

        if (mb_strlen($motivo) > self::MAX_MOTIVO) {
            throw new InvalidArgumentException('El motivo puede tener hasta ' . self::MAX_MOTIVO . ' letras.');
        }

        if ($cobro > 0 && ! in_array($metodo, ['efectivo', 'qr'], true)) {
            throw new InvalidArgumentException('Elige cómo pagó.');
        }

        if (! self::puede($paquete, $quien)) {
            return false;
        }

        $calculado = self::porCobrar($paquete);
        $adelantado = round((float) $paquete->almacenaje_pagado, 2);

        return DB::transaction(function () use ($paquete, $quien, $motivo, $cobro, $metodo, $calculado, $adelantado): bool {
            // Cuándo, quién y quién lo recibió van también en los datos de la entrega: así los días dejan de contar, la
            // lista de Entregados lo ordena con los demás y el detalle dice lo cobrado. No cuenta como entrega: lo que
            // cuenta entregas pide «entregado»
            $cambiados = Package::query()
                ->whereKey($paquete->getKey())
                ->where('estado', 'pendiente')
                ->where('domicilio', false)
                ->update([
                    'estado' => 'devuelto',
                    'devuelto_at' => now(),
                    'devuelto_por' => $quien->getKey(),
                    'devuelto_motivo' => $motivo,
                    'devuelto_cobro' => $cobro,
                    'devuelto_metodo' => $cobro > 0 ? $metodo : null,
                    'fecha_entrega' => now(),
                    'entregado_por' => $quien->getKey(),
                    'retirado_por' => mb_substr((trim((string) $paquete->remitente_nombre) ?: 'El remitente'), 0, 107) . ' (remitente)',
                    'dias_almacenaje' => $paquete->diasAlmacenaje(),
                    'recargo_calculado' => round($calculado + $adelantado, 2),
                    'recargo_cobrado' => round($cobro + $adelantado, 2),
                    'recargo_motivo' => abs($cobro - $calculado) > 0.001 ? 'Devuelto al remitente: ' . $motivo : null,
                    'metodo_pago_entrega' => $cobro > 0 ? $metodo : null,
                ]);

            if ($cambiados === 0) {
                return false;
            }

            if ($cobro > 0) {
                $periodo = max(1, (int) config('encarbox.periodo_dias'));

                Movimiento::create([
                    'tipo' => 'registro',
                    'package_id' => $paquete->id,
                    'codigo' => $paquete->codigo,
                    'lote' => $paquete->lote,
                    'monto' => $cobro,
                    'metodo' => $metodo,
                    'user_id' => $quien->getKey(),
                    'concepto' => 'Almacenaje: lo pagó el remitente al devolvérselo (' . $paquete->diasAlmacenaje() . ' días, de a ' . $periodo . ')',
                    'calculado' => $calculado,
                    'modificado' => abs($cobro - $calculado) > 0.001,
                    'nota' => abs($cobro - $calculado) > 0.001 ? 'Devuelto al remitente: ' . $motivo : null,
                ]);
            }

            Bitacora::anotar('paquetes', 'Devolvió al remitente el paquete ' . $paquete->codigo, $paquete, [
                Bitacora::dato('Destinatario', $paquete->destinatario_nombre),
                Bitacora::dato('Remitente', trim($paquete->remitente_nombre . ' · ' . Telefono::corto($paquete->remitente_telefono), ' ·')),
                Bitacora::dato('Por qué', $motivo),
                Bitacora::dato('Almacenaje', self::textoCobro($cobro, $cobro > 0 ? $metodo : null, $calculado)),
                Bitacora::dato('Casillero', $paquete->ubicacion),
            ]);

            $paquete->refresh();

            return true;
        });
    }

    /** «Sin cobro (Bs 6 pendientes)», «Bs 6 en efectivo», «Bs 3 por QR (Bs 6 pendientes)» */
    public static function textoCobro(float $cobro, ?string $metodo, ?float $calculado = null): string
    {
        $pendiente = $calculado !== null && abs($cobro - $calculado) > 0.001 && $calculado > 0
            ? ' (' . CobroDomicilio::bs($calculado) . ' pendientes)'
            : '';

        if ($cobro <= 0) {
            return 'Sin cobro' . $pendiente;
        }

        return CobroDomicilio::bs($cobro) . ($metodo === 'qr' ? ' por QR' : ' en efectivo') . $pendiente;
    }

    /** «Devuelto al remitente el 28 de noviembre por Ana. Sin cobro.» para el personal. */
    public static function resumen(Package $paquete): ?string
    {
        if ($paquete->estado !== 'devuelto' || $paquete->devuelto_at === null) {
            return null;
        }

        $quien = $paquete->devueltoPor?->name;

        return 'Devuelto al remitente el ' . Domicilio::fechaLegible($paquete->devuelto_at)
            . ' a las ' . $paquete->devuelto_at->format('H:i')
            . ($quien ? ' por ' . $quien : '') . '. '
            . self::textoCobro((float) $paquete->devuelto_cobro, $paquete->devuelto_metodo) . '.';
    }
}
