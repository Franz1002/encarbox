<?php

namespace App\Services\WhatsApp;

use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;
use App\Services\CobroDomicilio;
use App\Services\QrCobro;
use App\Support\EstadoDomicilio;
use App\Support\TiempoLimite;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Envía al cliente, por la API de WhatsApp, el cobro del domicilio: el QR con el monto a pagar.
 *
 * Es un mensaje libre (no una plantilla): WhatsApp solo lo entrega si el cliente escribió
 * en las últimas 24 horas. Cuando no se puede, el personal lo envía a mano desde la ficha.
 */
class CobroWhatsapp
{
    /** WhatsApp da 24 horas desde el último mensaje del cliente; se dejan 10 minutos de margen. */
    private const MINUTOS_PARA_RESPONDER = 24 * 60 - 10;

    public function __construct(private CloudApi $api)
    {
    }

    /** El sistema puede enviar mensajes por su cuenta (API oficial de WhatsApp encendida). */
    public static function activo(): bool
    {
        return (bool) config('encarbox.whatsapp_api_enabled');
    }

    /**
     * Envía el cobro de un paquete que espera el pago.
     * Si no se envió, "motivo" dice por qué; queda en null cuando el envío automático está apagado.
     *
     * @return array{enviado: bool, motivo: ?string}
     */
    public function enviar(Package $p): array
    {
        if (! self::activo()) {
            return ['enviado' => false, 'motivo' => null];
        }

        if (EstadoDomicilio::de($p) !== 'esperando_pago') {
            return ['enviado' => false, 'motivo' => 'Ese paquete no está esperando un pago.'];
        }

        if ($motivo = self::impedimento($p)) {
            return ['enviado' => false, 'motivo' => $motivo];
        }

        // Son dos llamadas a WhatsApp (subir la imagen y enviar el mensaje): se les da tiempo
        TiempoLimite::alMenos(90);

        try {
            $qr = QrCobro::datos();

            $mediaId = $this->api->subirImagen(
                (string) file_get_contents(QrCobro::ruta()),
                QrCobro::nombreDescarga(),
                $qr['mime'],
            );

            $respuesta = $this->api->enviarImagen(
                self::numero($p->destinatario_telefono),
                $mediaId,
                CobroDomicilio::mensaje($p, conElQr: true),
                $p->id,
            );
        } catch (Throwable $e) {
            // El detalle técnico queda en el registro del sistema; en pantalla va un motivo que se entienda
            Log::warning("WhatsApp: no se pudo enviar el cobro de {$p->codigo}: {$e->getMessage()}");

            return ['enviado' => false, 'motivo' => self::motivoDe($e)];
        }

        CobroDomicilio::registrarEnvio($p, $respuesta['messages'][0]['id'] ?? null);

        return ['enviado' => true, 'motivo' => null];
    }

    /** Lo que se le dice al personal cuando WhatsApp no deja enviar. Nunca muestra el error tal cual. */
    private static function motivoDe(Throwable $e): string
    {
        $detalle = mb_strtolower($e->getMessage());

        return match (true) {
            $e instanceof ConnectionException => 'No se pudo conectar con WhatsApp. Revisa el internet.',
            str_contains($detalle, 'access token') => 'WhatsApp rechazó la clave de acceso del sistema (el token venció o está mal puesto).',
            str_contains($detalle, 'faltan whatsapp_') => 'Falta configurar la API de WhatsApp en el sistema.',
            default => 'WhatsApp no aceptó el mensaje.',
        };
    }

    /**
     * Avisa al cliente que su pago quedó confirmado y qué día se entrega.
     * Igual que enviar(): si no salió, "motivo" dice por qué (null con el envío automático apagado).
     *
     * @return array{enviado: bool, motivo: ?string}
     */
    public function avisarPago(Package $p): array
    {
        if (! self::activo()) {
            return ['enviado' => false, 'motivo' => null];
        }

        if ($motivo = self::impedimento($p, conQr: false)) {
            return ['enviado' => false, 'motivo' => $motivo];
        }

        try {
            $this->api->enviarConEnlaces(
                self::numero($p->destinatario_telefono),
                CobroDomicilio::mensajePagoConfirmado($p),
                $p->id,
            );
        } catch (Throwable $e) {
            Log::warning("WhatsApp: no se pudo avisar el pago confirmado de {$p->codigo}: {$e->getMessage()}");

            return ['enviado' => false, 'motivo' => self::motivoDe($e)];
        }

        return ['enviado' => true, 'motivo' => null];
    }

    /**
     * Por qué el sistema no puede escribirle a este cliente. Null si puede.
     * $conQr: el mensaje lleva el QR de cobro, así que además tiene que estar cargado y vigente.
     */
    public static function impedimento(Package $p, bool $conQr = true): ?string
    {
        $telefono = self::numero($p->destinatario_telefono);

        return match (true) {
            $telefono === '' => 'El paquete no tiene el celular del destinatario.',
            $conQr && ! QrCobro::existe() => 'Falta subir el QR de cobro.',
            $conQr && QrCobro::vencido() => 'El QR de cobro está vencido.',
            WhatsappBaja::estaDeBaja($telefono) => 'El cliente pidió no recibir mensajes por este WhatsApp.',
            ! self::puedeResponder($telefono) => 'El cliente no escribió a este WhatsApp en las últimas 24 horas.',
            default => null,
        };
    }

    /** El cliente escribió hace menos de 24 horas: WhatsApp deja responderle con un mensaje libre. */
    public static function puedeResponder(?string $telefono): bool
    {
        $numero = self::numero($telefono);

        if ($numero === '') {
            return false;
        }

        $ultimo = WhatsappMensaje::query()
            ->where('direccion', 'entrante')
            ->where('telefono', $numero)
            ->latest('id')
            ->first(['id', 'payload', 'created_at']);

        if (! $ultimo) {
            return false;
        }

        // La hora que WhatsApp le puso al mensaje; si no viene, la hora en que llegó al sistema
        $marca = (int) ($ultimo->payload['timestamp'] ?? 0);
        $cuando = $marca > 0 ? Carbon::createFromTimestamp($marca) : $ultimo->created_at;

        return $cuando !== null && $cuando->gt(now()->subMinutes(self::MINUTOS_PARA_RESPONDER));
    }

    /**
     * Cómo van los mensajes de cobro de varios paquetes, para mostrar si llegaron o se leyeron.
     *
     * @param  iterable<Package>  $paquetes
     * @return array<string, string> ID del mensaje => sent, delivered, read o failed
     */
    public static function estados(iterable $paquetes): array
    {
        $wamids = collect($paquetes)->pluck('domicilio_cobro_wamid')->filter()->unique()->values();

        return $wamids->isEmpty()
            ? []
            : WhatsappMensaje::query()->whereIn('wamid', $wamids)->pluck('estado', 'wamid')->all();
    }

    /** Solo dígitos y con código de país, como los guarda WhatsApp: 59175630825 */
    private static function numero(?string $telefono): string
    {
        $digitos = preg_replace('/\D+/', '', (string) $telefono);

        return strlen($digitos) === 8 ? '591' . $digitos : $digitos;
    }
}
