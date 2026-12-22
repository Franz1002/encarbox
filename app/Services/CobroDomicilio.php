<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\Movimiento;
use App\Models\Package;
use App\Services\Avisos\AvisosCelular;
use App\Support\Domicilio;
use App\Support\EstadoDomicilio;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Cobro del domicilio por adelantado (QR).
 * El cliente paga el domicilio y el almacenaje antes de la entrega o, desde el 28 de noviembre, al recibirlo
 * (seCobraEnLaPuerta).
 *
 * Por cobrar → (cobrar) → Esperando pago → (confirmar pago) → Por entregar.
 * Si pasan 24 horas sin pago queda en Pago vencido y se puede volver a cobrar. Ese plazo es
 * para ordenar el trabajo del personal: al cliente no se le dice una fecha límite.
 * El día de entrega se elige al confirmar el pago; hasta entonces al cliente no se le promete ninguno.
 */
class CobroDomicilio
{
    /** Plazo para pagar desde que se hace el cobro. Es interno: al cliente no se le dice. */
    public const HORAS_PARA_PAGAR = 24;

    /** Horas sin pago desde las que el sistema le avisa al personal que el cobro está por vencer. */
    public const HORAS_PARA_AVISAR = 23;

    /** Estados en los que se puede cobrar o volver a cobrar. */
    public const SE_COBRA = ['solicitado', 'esperando_pago', 'vencido', 'no_estaba'];

    /** Estados en los que se puede confirmar el pago (también si llegó tarde). */
    public const SE_CONFIRMA = ['esperando_pago', 'vencido'];

    /** Estados en los que el domicilio actual ya está pagado. */
    private const PAGADOS = ['programado', 'en_ruta', 'no_estaba'];

    public static function puedeCobrar(Package $p): bool
    {
        return self::pendiente($p) && in_array(EstadoDomicilio::de($p), self::SE_COBRA, true);
    }

    public static function puedeConfirmar(Package $p): bool
    {
        return self::pendiente($p) && in_array(EstadoDomicilio::de($p), self::SE_CONFIRMA, true);
    }

    /** Quitar el domicilio deja el paquete para retirar en la oficina. Solo si no hay una entrega pagada en camino. */
    public static function puedeQuitar(Package $p): bool
    {
        return self::pendiente($p) && in_array(EstadoDomicilio::de($p), self::SE_COBRA, true);
    }

    /**
     * ¿Se puede cobrar al entregarlo, en la puerta, en efectivo o por QR? (28 de noviembre, a pedido de Franz: a veces
     * el cliente prefiere pagar al recibirlo.) Con el cobro ya enviado y sin pagar todavía, así el monto del domicilio
     * ya lo fijó el personal. Lo pagado por adelantado se entrega como siempre.
     */
    public static function seCobraEnLaPuerta(Package $p): bool
    {
        return self::pendiente($p)
            && in_array(EstadoDomicilio::de($p), self::SE_CONFIRMA, true)
            && $p->domicilio_monto !== null;
    }

    /** Lo que se le cobra en la puerta: el domicilio y el almacenaje que falte hasta hoy. */
    public static function totalEnLaPuerta(Package $p): float
    {
        return round((float) $p->domicilio_monto + max(0.0, $p->almacenajeTotal() - (float) $p->almacenaje_pagado), 2);
    }

    /** El domicilio actual de este paquete ya se pagó por adelantado. */
    public static function pagado(Package $p): bool
    {
        return (bool) $p->domicilio
            && $p->domicilio_pagado_at !== null
            && in_array((string) $p->domicilio_estado, self::PAGADOS, true);
    }

    /** Lo que se cobra por adelantado: el domicilio y el almacenaje que falte hasta el día de entrega. */
    public static function calcular(Package $p, ?float $domicilio = null): array
    {
        $almacenaje = max(0.0, round(self::almacenajeAl($p, Domicilio::siguienteDiaHabil()) - (float) $p->almacenaje_pagado, 2));
        $domicilio = round(max(0.0, $domicilio ?? (float) $p->domicilio_monto), 2);

        return [
            'domicilio' => $domicilio,
            'almacenaje' => $almacenaje,
            'total' => round($domicilio + $almacenaje, 2),
        ];
    }

    /** Almacenaje total del paquete si se entrega ese día: la tarifa por cada período que empezó. */
    public static function almacenajeAl(Package $p, CarbonInterface $fecha): float
    {
        // La misma regla que al retirar en la oficina (también la tarifa sola del paro: Package::periodosEntre)
        return round(Package::periodosEntre($p->almacenajeDesde(), $fecha) * (float) $p->costo_almacenaje, 2);
    }

    /**
     * Fija el monto y abre el plazo de pago. Devuelve lo cobrado, o null si ese paquete no se puede cobrar.
     *
     * $promocion: la promoción con la que se cobra (App\Services\Promociones), o null. Cada cobro lo decide: uno
     * nuevo sin promoción deja de tenerla.
     */
    public static function cobrar(Package $p, float $domicilio, ?int $promocion = null): ?array
    {
        if (! self::puedeCobrar($p)) {
            return null;
        }

        $cobro = self::calcular($p, $domicilio);
        $ahora = now();

        // Si solo cambia el monto, el comprobante que ya envió el cliente se conserva.
        // Un cobro nuevo (por ejemplo, después de un "no estaba") empieza sin comprobante.
        $esNuevo = ! in_array(EstadoDomicilio::de($p), self::SE_CONFIRMA, true);

        $p->forceFill(($esNuevo ? [
            'domicilio_comprobante_at' => null,
            'domicilio_comprobante' => null,
            'domicilio_comprobante_media' => null,
        ] : []) + [
            'domicilio_monto' => $cobro['domicilio'],
            'domicilio_almacenaje' => $cobro['almacenaje'],
            'domicilio_estado' => 'esperando_pago',
            'domicilio_cobrado_at' => $ahora,
            'domicilio_vence_at' => $ahora->copy()->addHours(self::HORAS_PARA_PAGAR),
            'domicilio_pagado_at' => null,
            'domicilio_pago_ref' => null,
            // Un cobro nuevo (o con otro monto) todavía no se le envió al cliente
            'domicilio_cobro_enviado_at' => null,
            'domicilio_cobro_wamid' => null,
            'domicilio_promocion_id' => $promocion,
        ])->save();

        // Los avisos al celular de las 23 horas ("por vencer") y de las 24 ("vencido"), cada uno para su hora
        AvisosCelular::alCobrar($p);

        return $cobro;
    }

    /**
     * Anota que el cobro ya se le envió al cliente.
     * $wamid: el mensaje de WhatsApp con el que lo envió el sistema; null si lo envió el personal a mano.
     */
    public static function registrarEnvio(Package $p, ?string $wamid = null): bool
    {
        if (! self::pendiente($p) || EstadoDomicilio::de($p) !== 'esperando_pago') {
            return false;
        }

        $p->forceFill([
            'domicilio_cobro_enviado_at' => now(),
            'domicilio_cobro_wamid' => $wamid,
        ])->save();

        return true;
    }

    /**
     * Cómo va el envío del cobro, para la ficha. Null si el paquete no está esperando un pago.
     * $estadoMensaje: cómo va el mensaje de WhatsApp (sent, delivered, read, failed), si lo envió el sistema.
     *
     * @return array{texto: string, alerta: bool, enviado: bool}|null
     */
    public static function envio(Package $p, ?string $estadoMensaje = null): ?array
    {
        if (! self::pendiente($p) || EstadoDomicilio::de($p) !== 'esperando_pago') {
            return null;
        }

        if ($p->domicilio_cobro_enviado_at === null) {
            return ['texto' => 'Falta enviarle el cobro al cliente.', 'alerta' => true, 'enviado' => false];
        }

        $cuando = self::cuando(Carbon::parse($p->domicilio_cobro_enviado_at));

        if (blank($p->domicilio_cobro_wamid)) {
            return ['texto' => "Cobro enviado a mano {$cuando}.", 'alerta' => false, 'enviado' => true];
        }

        if ($estadoMensaje === 'failed') {
            return ['texto' => 'El cobro no le llegó por WhatsApp. Envíaselo a mano.', 'alerta' => true, 'enviado' => false];
        }

        $llego = match ($estadoMensaje) {
            'delivered' => ' Le llegó.',
            'read' => ' Ya lo leyó.',
            default => '',
        };

        return ['texto' => "Cobro enviado por WhatsApp {$cuando}.{$llego}", 'alerta' => false, 'enviado' => true];
    }

    /**
     * El pago llegó: entra al libro de caja como QR y el paquete queda "Por entregar" para ese día.
     * Devuelve false si el paquete ya no estaba esperando un pago.
     */
    public static function confirmarPago(Package $p, CarbonInterface $entrega, ?string $referencia = null): bool
    {
        return DB::transaction(function () use ($p, $entrega, $referencia) {
            $fresco = Package::lockForUpdate()->find($p->id);

            if (! $fresco || ! self::puedeConfirmar($fresco)) {
                return false;
            }

            $almacenaje = round((float) $fresco->domicilio_almacenaje, 2);
            $domicilio = round((float) $fresco->domicilio_monto, 2);
            $adelantado = round((float) $fresco->almacenaje_pagado, 2);
            $referencia = filled($referencia) ? mb_substr(trim($referencia), 0, 120) : null;

            $comunes = [
                'package_id' => $fresco->id,
                'codigo' => $fresco->codigo,
                'lote' => $fresco->lote,
                'metodo' => 'qr',
                'nota' => $referencia ? 'Comprobante: ' . $referencia : null,
            ];

            // El almacenaje se anota igual que en la entrega: el primer período ("registro")
            // y los adicionales ("recargo"). Lo que ya pagó antes no se vuelve a anotar.
            $periodo = max(1, (int) config('encarbox.periodo_dias'));
            $base = max(0.0, round((float) $fresco->costo_almacenaje - $adelantado, 2));
            $lineaBase = round(min($almacenaje, $base), 2);
            $lineaExtra = round($almacenaje - $lineaBase, 2);

            if ($lineaBase > 0) {
                Movimiento::create($comunes + [
                    'tipo' => 'registro',
                    'monto' => $lineaBase,
                    'concepto' => "Almacenaje (primeros {$periodo} días)",
                    'calculado' => $lineaBase,
                    'modificado' => false,
                ]);
            }

            if ($lineaExtra > 0) {
                Movimiento::create($comunes + [
                    'tipo' => 'recargo',
                    'monto' => $lineaExtra,
                    'concepto' => 'Recargo por almacenaje (pagado por adelantado)',
                    'calculado' => $lineaExtra,
                    'modificado' => false,
                ]);
            }

            if ($domicilio > 0) {
                Movimiento::create($comunes + [
                    'tipo' => 'domicilio',
                    'monto' => $domicilio,
                    'concepto' => 'Entrega a domicilio (pagada por adelantado)',
                ]);
            }

            $fresco->forceFill([
                'domicilio_estado' => 'programado',
                'domicilio_fecha' => $entrega->toDateString(),
                'domicilio_pagado_at' => now(),
                'domicilio_pago_ref' => $referencia,
                'almacenaje_pagado' => round($adelantado + $almacenaje, 2),
            ])->save();

            // A la bitácora: quién dio por bueno el pago, cuánto y para qué día
            Bitacora::anotar('cobros', 'Confirmó el pago del domicilio de ' . $fresco->codigo, $fresco, array_values(array_filter([
                Bitacora::dato('Monto', self::bs(round($domicilio + $almacenaje, 2))),
                Bitacora::dato('Entrega', Carbon::instance($entrega)->locale('es')->isoFormat('dddd D [de] MMMM')),
                $referencia !== null ? Bitacora::dato('Comprobante', $referencia) : null,
            ])));

            return true;
        });
    }

    /**
     * El paquete deja de ser a domicilio y queda para retirar en la oficina. Lo que ya pagó de almacenaje se respeta.
     * $porque: por qué se quitó, si no fue alguien del personal desde el panel (va a la bitácora).
     */
    public static function quitar(Package $p, ?string $porque = null): bool
    {
        if (! self::puedeQuitar($p)) {
            return false;
        }

        $estaba = EstadoDomicilio::ESTADOS[EstadoDomicilio::enMapa($p)][0] ?? null;

        $p->forceFill([
            'domicilio' => false,
            'domicilio_estado' => null,
            'domicilio_fecha' => null,
            'domicilio_cobrado_at' => null,
            'domicilio_vence_at' => null,
            'domicilio_pagado_at' => null,
            'domicilio_almacenaje' => null,
            'domicilio_cobro_enviado_at' => null,
            'domicilio_cobro_wamid' => null,
            'domicilio_repartidor_id' => null,
            'domicilio_repartidor' => null,
        ])->save();

        Bitacora::anotar('cobros', 'Quitó el domicilio de ' . $p->codigo, $p, array_values(array_filter([
            Bitacora::dato('Estaba', $estaba),
            $porque !== null ? Bitacora::dato('Por qué', $porque) : null,
        ])));

        return true;
    }

    /**
     * Si el cobro pide atención del personal: "por_vencer" cuando lleva 23 horas o más sin pago,
     * "vencido" cuando ya pasaron las 24. Null si no hay nada que avisar: es reciente, ya pagó
     * o el cliente ya mandó su comprobante (eso se ve como "Pago por confirmar").
     */
    public static function alerta(Package $p): ?string
    {
        if (! self::pendiente($p)
            || ! in_array(EstadoDomicilio::de($p), self::SE_CONFIRMA, true)
            || $p->domicilio_comprobante_at !== null
            || $p->domicilio_vence_at === null) {
            return null;
        }

        $vence = Carbon::parse($p->domicilio_vence_at);

        return match (true) {
            $vence->lte(now()) => 'vencido',
            $vence->lte(self::limiteDeAviso()) => 'por_vencer',
            default => null,
        };
    }

    /** Para el aviso de la página: "vence a las 17:40" o "venció el 12 de noviembre a las 11:05". Null si no hay nada que avisar. */
    public static function alertaTexto(Package $p): ?string
    {
        $alerta = self::alerta($p);

        if ($alerta === null) {
            return null;
        }

        return ($alerta === 'vencido' ? 'venció ' : 'vence ') . self::cuando(Carbon::parse($p->domicilio_vence_at));
    }

    /** Cuántos cobros piden atención (por vencer o vencidos). Va en el menú, al lado de "Mapa de domicilios". */
    public static function cuantosEnAlerta(): int
    {
        return Package::query()
            ->where('domicilio', true)
            ->where('estado', '!=', 'entregado')
            ->whereIn('domicilio_estado', self::SE_CONFIRMA)
            ->whereNull('domicilio_comprobante_at')
            ->whereNotNull('domicilio_vence_at')
            ->where('domicilio_vence_at', '<=', self::limiteDeAviso())
            ->count();
    }

    /** Un cobro que vence antes de este momento ya lleva 23 horas o más sin pago. */
    private static function limiteDeAviso(): Carbon
    {
        return now()->addHours(self::HORAS_PARA_PAGAR - self::HORAS_PARA_AVISAR);
    }

    /**
     * Pasa a "Pago vencido" los cobros que cumplieron el plazo sin pago. Devuelve cuántos. Lo hace el mapa al cargar
     * y, desde el 19 de noviembre, el aviso de las 24 horas con ese paquete ($paquete: App\Jobs\AvisarAlCelular).
     */
    public static function vencer(?int $paquete = null): int
    {
        return Package::query()
            ->when($paquete !== null, fn ($q) => $q->whereKey($paquete))
            ->where('domicilio', true)
            ->where('estado', '!=', 'entregado')
            ->where('domicilio_estado', 'esperando_pago')
            ->whereNotNull('domicilio_vence_at')
            // Como alerta(): a las 24 horas justas ya venció
            ->where('domicilio_vence_at', '<=', now())
            ->update(['domicilio_estado' => 'vencido']);
    }

    /** Una línea para la ficha (la lee el personal): qué se cobró y cuándo vence, o cuándo pagó. Null si no hay cobro. */
    public static function texto(Package $p): ?string
    {
        $estado = EstadoDomicilio::de($p);
        $total = self::total($p);

        if (self::pagado($p)) {
            $pago = self::bs($total) . ', el ' . Domicilio::fechaLegible(Carbon::parse($p->domicilio_pagado_at))
                . ($p->domicilio_pago_ref ? ' (' . $p->domicilio_pago_ref . ')' : '') . '.';

            return $estado === 'no_estaba'
                ? 'Ese intento ya se pagó por QR: ' . $pago . ' Para volver a llevarlo se cobra otro domicilio.'
                : 'Pagado por QR: ' . $pago;
        }

        if ($p->domicilio_vence_at === null || ! in_array($estado, self::SE_CONFIRMA, true)) {
            return null;
        }

        $vence = self::fechaHora(Carbon::parse($p->domicilio_vence_at));

        if ($estado === 'vencido') {
            return 'El cobro de ' . self::bs($total) . ' venció el ' . $vence . '.';
        }

        return 'Cobro de ' . self::detalle($p) . '. '
            . (self::alerta($p) === 'por_vencer'
                ? 'Lleva ' . self::HORAS_PARA_AVISAR . ' horas o más sin pagar: vence el ' . $vence . '.'
                : 'Si no paga, vence el ' . $vence . '.');
    }

    /**
     * El mensaje para el cliente con lo que tiene que pagar. Va solo el total: sin el detalle de
     * domicilio y almacenaje, sin fecha límite y sin prometer un día de entrega (ese día se le
     * confirma cuando el pago está verificado).
     * La línea del costo va entre asteriscos: WhatsApp la muestra en negrita, para que resalte.
     *
     * $conElQr: va debajo de la foto del QR (lo envía el sistema, CobroWhatsapp): dice «este QR». Si no, es el texto
     * de «Enviar cobro a mano», que el personal manda con el QR aparte.
     */
    public static function mensaje(Package $p, bool $conElQr = false): string
    {
        return 'Hola, ' . trim((string) $p->destinatario_nombre) . ". Le escribimos de Encarbox.\n\n"
            . "*La entrega a domicilio de su paquete {$p->codigo} cuesta " . self::bs(self::total($p)) . ".*\n\n"
            . ($conElQr ? 'Puede pagar con este QR.' : 'Puede pagar con el QR que le enviamos.')
            . ' Después de pagar, envíenos el comprobante por este medio.';
    }

    /** El mensaje para el cliente cuando su pago quedó confirmado: cuánto pagó y qué día se entrega. */
    public static function mensajePagoConfirmado(Package $p): string
    {
        $total = self::bs(self::total($p));
        $dia = self::diaDeEntrega($p);
        $esHoy = $p->domicilio_fecha !== null && Carbon::parse($p->domicilio_fecha)->isToday();

        return 'Hola, ' . trim((string) $p->destinatario_nombre) . ". Confirmamos su pago de {$total}.\n\n"
            . "Entregaremos su paquete {$p->codigo}{$dia} en la dirección que nos indicó.\n\n"
            // El seguimiento en la web: el día de la entrega muestra por dónde va el repartidor
            . 'Puede seguir su paquete aquí: ' . SeguimientoPaquete::enlace($p) . "\n\n"
            . 'Le pedimos estar pendiente' . ($esHoy ? '' : ' ese día')
            . '. Para cualquier consulta, nuestros números son 62208746 y 67547583.';
    }

    /**
     * El día de entrega como se le dice al cliente, listo para ir después de "su paquete ENB-…":
     * " el sábado 14 de noviembre", o " hoy, viernes 13 de noviembre," si es hoy. Vacío si no tiene día.
     */
    public static function diaDeEntrega(Package $p): string
    {
        if ($p->domicilio_fecha === null) {
            return '';
        }

        $fecha = Carbon::parse($p->domicilio_fecha);
        $texto = $fecha->locale('es')->isoFormat('dddd D [de] MMMM');

        return $fecha->isToday() ? " hoy, {$texto}," : " el {$texto}";
    }

    /** Lo que el cliente paga por adelantado: el domicilio más el almacenaje. */
    public static function total(Package $p): float
    {
        return round((float) $p->domicilio_monto + (float) $p->domicilio_almacenaje, 2);
    }

    /** "Bs 18 (domicilio Bs 15 + almacenaje Bs 3)" */
    public static function detalle(Package $p): string
    {
        $domicilio = (float) $p->domicilio_monto;
        $almacenaje = (float) $p->domicilio_almacenaje;
        $total = self::bs(round($domicilio + $almacenaje, 2));

        return $almacenaje > 0 && $domicilio > 0
            ? $total . ' (domicilio ' . self::bs($domicilio) . ' + almacenaje ' . self::bs($almacenaje) . ')'
            : $total;
    }

    /** 18.00 → "Bs 18"   18.50 → "Bs 18.50" */
    public static function bs(float $monto): string
    {
        return 'Bs ' . (fmod($monto, 1.0) == 0.0 ? (string) (int) $monto : number_format($monto, 2, '.', ''));
    }

    /** "12 de noviembre a las 11:05" */
    private static function fechaHora(CarbonInterface $fecha): string
    {
        return Domicilio::fechaLegible($fecha) . ' a las ' . $fecha->format('H:i');
    }

    /** "a las 11:05" si fue hoy; si no, "el 12 de noviembre a las 11:05" */
    private static function cuando(CarbonInterface $fecha): string
    {
        return $fecha->isToday() ? 'a las ' . $fecha->format('H:i') : 'el ' . self::fechaHora($fecha);
    }

    private static function pendiente(Package $p): bool
    {
        return (bool) $p->domicilio && $p->estado !== 'entregado';
    }
}
