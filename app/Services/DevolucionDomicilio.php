<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\Movimiento;
use App\Models\Package;
use App\Support\Domicilio;
use Illuminate\Support\Carbon;

/**
 * La devolución del domicilio (parte 5 del plan del 17 de noviembre): el cliente pagó la entrega a domicilio y
 * prefiere recogerlo en la oficina.
 *
 * Lo que decidió Franz:
 * - Si toca "Retiro en oficina" con la entrega pagada, el sistema le pregunta con dos botones, "Sí, lo recojo"
 *   o "No, tráiganmelo" (gratis: acaba de escribir). También se puede hacer en la oficina, en Entregar paquete.
 * - Si lo recoge, se le devuelve lo que pagó por la entrega y paga solo el almacenaje (el que ya pagó cuenta).
 *   La plata se devuelve en la oficina, al entregarle el paquete: quien entrega elige cómo (efectivo o
 *   transferencia) y queda en la caja como salida. Al cliente no se le dice cuánto le devolvemos: eso se ve
 *   en la oficina (lo pidieron los socios el 18 de noviembre).
 * - Si el paquete ya salió en ruta, se le dice al cliente y se avisa al personal y al repartidor (en el Mapa de
 *   domicilios y en Mi ruta).
 * - Si tocó "Sí, lo recojo" sin querer o cambia de idea antes de venir, el personal lo vuelve a domicilio, ya
 *   pagado (Paquetes → "Volver a domicilio").
 *
 * En la caja va como "Domicilio", en negativo ("Devolución del domicilio…"): así el cierre, el informe del
 * contador y el resumen siguen cuadrando, y lo cobrado por domicilios es lo de las entregas que se hicieron.
 */
final class DevolucionDomicilio
{
    /** ¿Se le puede ofrecer recogerlo en la oficina, con la devolución? Una entrega pagada que todavía no salió. */
    public static function puedePasarAOficina(Package $p): bool
    {
        return $p->estado === 'pendiente'
            && CobroDomicilio::pagado($p)
            && $p->domicilio_estado === 'programado';
    }

    /** ¿Va en camino? Pagado y con el repartidor en la calle: ahí ya no se cambia. */
    public static function enCamino(Package $p): bool
    {
        return $p->estado === 'pendiente' && CobroDomicilio::pagado($p) && $p->domicilio_estado === 'en_ruta';
    }

    /**
     * El cliente prefiere recogerlo en la oficina: deja de ser domicilio (sale del mapa y de Mi ruta) y queda
     * anotado cuánto devolverle al entregarlo. Revisa y cambia en una sola consulta: si ya salió en ruta o ya
     * se pasó, no cambia nada y devuelve false. $desde dice dónde se hizo, para la bitácora (que anota quién).
     */
    public static function pasarAOficina(Package $p, string $desde): bool
    {
        $monto = round((float) $p->domicilio_monto, 2);

        $cambiados = Package::query()
            ->whereKey($p->getKey())
            ->where('estado', 'pendiente')
            ->where('domicilio', true)
            ->where('domicilio_estado', 'programado')
            ->whereNotNull('domicilio_pagado_at')
            ->update([
                'domicilio' => false,
                'domicilio_estado' => null,
                'domicilio_fecha' => null,
                'domicilio_repartidor_id' => null,
                'domicilio_repartidor' => null,
                'devolucion_monto' => $monto,
                'devolucion_pedida_at' => now(),
                'devolucion_at' => null,
                'domicilio_pide_oficina_at' => null,
            ]);

        $p->refresh();

        if ($cambiados === 0) {
            return false;
        }

        Bitacora::anotar('cobros', 'Pasó a retiro en oficina el domicilio pagado de ' . $p->codigo, $p, [
            Bitacora::dato('A devolver al entregarlo', CobroDomicilio::bs($monto)),
            Bitacora::dato('Desde', $desde),
        ]);

        return true;
    }

    /** ¿Se puede volver a domicilio? Lo pasó a la oficina con la entrega pagada y todavía no se lo entregamos. */
    public static function puedeVolverADomicilio(Package $p): bool
    {
        return $p->estado === 'pendiente'
            && ! $p->domicilio
            && $p->devolucion_pedida_at !== null
            && $p->devolucion_at === null
            && $p->domicilio_pagado_at !== null;
    }

    /**
     * Vuelve a ser a domicilio, ya pagado: queda "Por entregar", sin día y sin repartidor (los dos se borraron al
     * pasarlo a la oficina). El personal le asigna uno en el mapa y le avisa al cliente qué día va. Ya no hay nada
     * que devolverle. Como pasarAOficina, revisa y cambia en una sola consulta.
     */
    public static function volverADomicilio(Package $p): bool
    {
        $cambiados = Package::query()
            ->whereKey($p->getKey())
            ->where('estado', 'pendiente')
            ->where('domicilio', false)
            ->whereNotNull('devolucion_pedida_at')
            ->whereNull('devolucion_at')
            ->whereNotNull('domicilio_pagado_at')
            ->update([
                'domicilio' => true,
                'domicilio_estado' => 'programado',
                'devolucion_monto' => null,
                'devolucion_pedida_at' => null,
                'domicilio_pide_oficina_at' => null,
            ]);

        $p->refresh();

        if ($cambiados === 0) {
            return false;
        }

        Bitacora::anotar('cobros', 'Volvió a domicilio el paquete ' . $p->codigo, $p, [
            Bitacora::dato('Queda', 'Por entregar, ya pagado, sin día ni repartidor'),
        ]);

        return true;
    }

    /**
     * Para el detalle del paquete: "Devolverle Bs 15 al entregarlo. Pidió recogerlo en la oficina el 18 de
     * noviembre a las 14:05." Null si nunca la pidió (o si volvió a domicilio).
     */
    public static function resumen(Package $p): ?string
    {
        if ($p->devolucion_pedida_at === null) {
            return null;
        }

        $monto = CobroDomicilio::bs((float) $p->devolucion_monto);
        $pidio = self::cuando($p->devolucion_pedida_at);

        if ($p->devolucion_at !== null) {
            return "Se le devolvieron {$monto} el " . self::cuando($p->devolucion_at) . ". Había pedido recogerlo en la oficina el {$pidio}.";
        }

        return self::pendiente($p) !== null
            ? "Devolverle {$monto} al entregarlo. Pidió recogerlo en la oficina el {$pidio}."
            : "Pidió recogerlo en la oficina el {$pidio}. No se le devolvieron los {$monto}.";
    }

    /** "18 de noviembre a las 14:05", en la hora de Bolivia. */
    private static function cuando(mixed $fecha): string
    {
        $fecha = Carbon::parse($fecha)->setTimezone(config('app.timezone'));

        return Domicilio::fechaLegible($fecha) . ' a las ' . $fecha->format('H:i');
    }

    /** Lo que falta devolverle al entregarlo, o null si no hay nada pendiente. */
    public static function pendiente(Package $p): ?float
    {
        $monto = round((float) $p->devolucion_monto, 2);

        return $p->estado === 'pendiente' && $monto > 0 && $p->devolucion_at === null ? $monto : null;
    }

    /**
     * Anota la devolución, dentro de la entrega en la oficina (EntregaPaquete): la salida de la caja y la hora.
     * $metodo: "efectivo" o "qr" (la transferencia sale de la cuenta del banco, como entra el QR).
     */
    public static function devolver(Package $p, float $monto, string $metodo): void
    {
        Movimiento::create([
            'tipo' => 'domicilio',
            'package_id' => $p->id,
            'codigo' => $p->codigo,
            'lote' => $p->lote,
            'monto' => -round($monto, 2),
            'metodo' => $metodo,
            'concepto' => 'Devolución del domicilio: lo recogió en la oficina',
        ]);

        $p->forceFill(['devolucion_at' => now()])->save();

        Bitacora::anotar('cobros', 'Devolvió el domicilio de ' . $p->codigo, $p, [
            Bitacora::dato('Monto', CobroDomicilio::bs($monto)),
            Bitacora::dato('Cómo', $metodo === 'qr' ? 'Transferencia' : 'Efectivo'),
        ]);
    }

    /**
     * El cliente pidió recogerlo en la oficina cuando ya no se podía pasar solo: con el paquete en camino o con su
     * pago todavía por confirmar. Se le avisa al personal y a quien lo lleva (aviso()).
     */
    public static function anotarQuePideOficina(Package $p): void
    {
        if ($p->domicilio_pide_oficina_at === null) {
            $p->forceFill(['domicilio_pide_oficina_at' => now()])->save();
        }
    }

    /**
     * Para el Mapa de domicilios y Mi ruta, de "tú": "El cliente pidió recogerlo en la oficina (a las 14:05)…".
     * En camino, a quien lo lleva se le dice qué hacer; antes de salir, que se hable con el cliente.
     */
    public static function aviso(Package $p): ?string
    {
        if ($p->domicilio_pide_oficina_at === null || $p->estado !== 'pendiente' || ! $p->domicilio) {
            return null;
        }

        $cuando = Carbon::parse($p->domicilio_pide_oficina_at)->setTimezone(config('app.timezone'));
        $pidio = 'El cliente pidió recogerlo en la oficina (a las ' . $cuando->format('H:i')
            . ($cuando->isToday() ? '' : ' del ' . Domicilio::fechaLegible($cuando)) . ')';

        return $p->domicilio_estado === 'en_ruta'
            ? $pidio . '. Ya sabe que va en camino: llámalo antes de ir.'
            : $pidio . ': confírmalo con él antes de enviarlo.';
    }

    /* ---------- Lo que se le dice al cliente, de "usted" ---------- */

    /** La pregunta, con los botones "Sí, lo recojo" y "No, tráiganmelo". */
    public static function pregunta(Package $p): string
    {
        $dia = rtrim(CobroDomicilio::diaDeEntrega($p), ',');

        return "Su entrega a domicilio del paquete {$p->codigo} ya está pagada" . ($dia !== '' ? ' para' . $dia : '')
            . '. ¿Prefiere recogerlo en nuestra oficina?';
    }

    /** "Sí, lo recojo": dónde y cuándo, sin decir cuánto se le devuelve (eso se ve en la oficina). */
    public static function respuestaRecojo(Package $p): string
    {
        $sitio = config('encarbox.sitio');

        return "Listo. Puede recoger su paquete {$p->codigo} en nuestra oficina.\n\n"
            . "Dirección: {$sitio['direccion']}.\n"
            . "Horario: {$sitio['horario']}.\n"
            . "Ver en el mapa: {$sitio['mapa_url']}\n\n"
            . 'Muestre el QR de la imagen de nuestro aviso o diga su número de paquete y su celular. '
            . 'Si lo recoge otra persona, debe presentar los mismos datos y además su carnet de identidad. '
            . 'Lo que pagó por la entrega a domicilio lo arreglamos aquí, al recogerlo.'
            . "\n\nPuede ver su paquete aquí: " . SeguimientoPaquete::enlace($p);
    }

    /** "No, tráiganmelo": sigue todo igual. */
    public static function respuestaLlevar(Package $p): string
    {
        $dia = rtrim(CobroDomicilio::diaDeEntrega($p), ',');

        return "Perfecto. Le llevamos su paquete {$p->codigo}" . ($dia !== '' ? $dia . ',' : '') . ' como quedamos.';
    }

    /** Ya salió con el repartidor: no se cambia, se le avisa. */
    public static function respuestaEnCamino(Package $p): string
    {
        return "Su paquete {$p->codigo} ya salió con el repartidor y llega hoy. Si no va a estar, avísenos por aquí.\n\n"
            . 'Puede ver por dónde va aquí: ' . SeguimientoPaquete::enlace($p);
    }

    /** Mandó el comprobante y el pago todavía no se confirmó: no se cambia solo, lo coordina el personal. */
    public static function respuestaPagoEnRevision(Package $p): string
    {
        return "Estamos revisando su pago del paquete {$p->codigo}. "
            . 'Le escribimos por aquí para coordinar que lo recoja en nuestra oficina.';
    }

    /** Pidió recogerlo y después toca "Quiero domicilio": no se rehace solo, lo coordina el personal. */
    public static function respuestaQuiereDomicilio(Package $p): string
    {
        return "Su paquete {$p->codigo} quedó para recoger en nuestra oficina. "
            . 'Si prefiere que se lo llevemos, escríbanos por aquí y lo coordinamos.';
    }
}
