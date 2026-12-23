<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\Package;
use App\Services\WhatsApp\CobroWhatsapp;
use App\Support\Permisos;

/**
 * Enviar un paquete a domicilio a mano (23 de diciembre, a pedido de Franz): un cliente llamó al corporativo y mandó su
 * ubicación; el personal pone la ubicación y el costo desde el sistema, sin que el cliente lo pida otra vez por WhatsApp.
 *
 * Reusa lo de siempre: MarcarUbicacion guarda el lugar, CobroDomicilio arma el cobro (domicilio + almacenaje) y, según lo
 * que elija el personal, se le manda el QR por WhatsApp o se deja para pagar en la puerta. Después sigue como cualquier
 * domicilio: se ve en el Mapa de domicilios, se asigna repartidor y se entrega.
 */
final class DomicilioAMano
{
    /** ¿Se le puede armar un domicilio a mano? Un paquete que espera en la oficina y todavía no es domicilio. */
    public static function sePuede(Package $paquete): bool
    {
        return Permisos::puede(Permisos::COBRAR)
            && $paquete->estado === 'pendiente'
            && ! $paquete->domicilio
            && filled($paquete->destinatario_telefono);
    }

    /**
     * Arma el domicilio: guarda la ubicación, cobra (con el monto que puso el personal) y, según $modo, manda el QR o lo
     * deja para pagar en la puerta. $modo: 'qr' o 'puerta'.
     *
     * @return array{ok: bool, estado?: string, motivo?: string}
     */
    public static function armar(Package $paquete, float $lat, float $lng, string $referencia, float $monto, string $modo, ?int $usuario): array
    {
        if (! self::sePuede($paquete)) {
            return ['ok' => false, 'motivo' => 'Este paquete ya no se puede enviar a domicilio.'];
        }

        if (! in_array($modo, ['qr', 'puerta'], true)) {
            return ['ok' => false, 'motivo' => 'Elige cómo se cobra.'];
        }

        // Lo ponemos en el flujo del domicilio, como si hubiera tocado «Quiero domicilio», para poder marcar su ubicación
        $paquete->forceFill(['domicilio_estado' => 'esperando_ubicacion'])->save();

        $guardado = MarcarUbicacion::guardar($paquete, $lat, $lng, $referencia, avisar: false);

        if ($guardado === 'no_se_puede') {
            return ['ok' => false, 'motivo' => 'No se pudo guardar la ubicación. Vuelve a intentarlo.'];
        }

        $paquete->refresh();
        $cobro = CobroDomicilio::cobrar($paquete, max(0.0, round($monto, 2)));

        if ($cobro === null) {
            return ['ok' => false, 'motivo' => 'No se pudo armar el cobro del domicilio.'];
        }

        $paquete->refresh();

        if ($modo === 'puerta') {
            // Marcado como cobro «enviado» para que se pueda asignar y cobrar en la puerta (CobroDomicilio::seCobraEnLaPuerta)
            $paquete->forceFill(['domicilio_cobro_enviado_at' => now()])->save();
            $estado = 'puerta';
        } elseif ($cobro['total'] <= 0) {
            // Sin costo (sin domicilio ni almacenaje): queda pagado y listo para programar
            CobroDomicilio::confirmarPago($paquete, Domicilio::siguienteDiaHabil());
            $estado = 'sin_costo';
        } else {
            // El QR con el total, como cuando cobra el personal. Si no sale (pasaron 24 h), queda para enviarlo a mano
            $estado = app(CobroWhatsapp::class)->enviar($paquete)['enviado'] ? 'qr_enviado' : 'qr_sin_enviar';
        }

        Bitacora::anotar('cobros', 'Envió a domicilio a mano el paquete ' . $paquete->codigo, $paquete, array_values(array_filter([
            Bitacora::dato('Domicilio', CobroDomicilio::bs($cobro['domicilio'])),
            Bitacora::dato('Cómo se cobra', $modo === 'puerta' ? 'En la puerta' : 'QR por WhatsApp'),
        ])));

        return ['ok' => true, 'estado' => $estado];
    }
}
