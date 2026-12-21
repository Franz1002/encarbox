<?php

namespace App\Services;

use App\Models\Package;
use App\Models\WhatsappMensaje;
use App\Support\MotivoWhatsapp;
use App\Support\Telefono;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * El seguimiento del aviso de WhatsApp al destinatario ("tiene un paquete en Encarbox"): se anota
 * cuándo se pidió y, si no llega, el panel lo muestra arriba en grande. Sin ese mensaje el
 * destinatario no se entera de su paquete, y nadie en la oficina lo sabría.
 *
 * El envío en sí está en App\Services\WhatsApp\AvisosWhatsapp. El comprobante del remitente
 * tiene lo mismo en App\Services\ComprobanteRemitente.
 */
class AvisoDestinatario
{
    /** Un aviso que no llegó se muestra durante estos días; después ya no sirve insistir. */
    public const DIAS_DE_AVISO = 7;

    /** Minutos que se le dan a la cola para enviarlo (con sus reintentos) antes de avisar que no salió. */
    public const MINUTOS_PARA_ENVIAR = 10;

    /** Las del aviso hasta el 30 de noviembre: lo que se mandó con ellas sigue siendo un aviso. */
    private const DE_ANTES = ['aviso_paquete_con_pdf', 'aviso_paquete_destinatario'];

    /**
     * Las plantillas del aviso: las que se usan (con la imagen del ticket, con el PDF y, si fallan, la de solo texto)
     * primero, y después las de antes, para que lo que ya se mandó con ellas se siga reconociendo (en Conversaciones, en
     * Costos, al revisar si el aviso llegó y para no mandarlo dos veces).
     *
     * La de la imagen faltaba hasta el 5 de diciembre: desde que Meta la aprobó, cada aviso con imagen salía arriba como
     * «no salió» a los 10 minutos (ese día, 80 de un recibo que habían llegado) y un reintento lo habría mandado otra vez.
     */
    public static function plantillas(): array
    {
        $plantillas = config('encarbox.whatsapp_plantillas');

        return array_values(array_unique(array_filter([
            // Las de cada sucursal (21 de diciembre): sin ellas, lo que salga con ellas saldría como «no salió»
            $plantillas['aviso_domicilio_sucursal'] ?? null,
            $plantillas['aviso_imagen_sucursal'] ?? null,
            $plantillas['aviso_texto_sucursal'] ?? null,
            // La del domicilio de la tienda (9 de diciembre) también es el aviso: sin ella, saldría como «no salió»
            $plantillas['aviso_domicilio'] ?? null,
            $plantillas['aviso_con_imagen'] ?? null,
            $plantillas['aviso_con_pdf'] ?? null,
            $plantillas['aviso_solo_texto'] ?? null,
            ...self::DE_ANTES,
        ])));
    }

    /**
     * Los paquetes cuyo aviso todavía espera su turno en la cola. Con un recibo grande (80 paquetes), la cola del hosting
     * los manda de a poco, una vuelta por minuto: mientras sigan ahí no se dice que «no salió».
     *
     * @return array<int, true>
     */
    private static function enLaCola(): array
    {
        try {
            return DB::table('jobs')
                ->where('payload', 'like', '%EnviarAvisoWhatsapp%')
                ->pluck('payload')
                ->map(fn (string $payload): ?int => preg_match('/packageId\\\\?";i:(\d+);/', $payload, $m) === 1 ? (int) $m[1] : null)
                ->filter()
                ->mapWithKeys(fn (int $id): array => [$id => true])
                ->all();
        } catch (\Throwable) {
            // Sin la tabla de la cola (otra cola, como en las pruebas): se mira solo el tiempo, como antes
            return [];
        }
    }

    /** Anota que se pidió avisarle. Un pedido nuevo reabre un aviso del panel que se había quitado. */
    public static function pedir(Package $paquete): void
    {
        // Columnas fuera de $fillable, como las demás nuevas de packages: se guardan con forceFill
        $paquete->forceFill(['aviso_pedido_at' => now(), 'aviso_cerrado_at' => null])->save();
    }

    /**
     * Los avisos que se pidieron y no llegaron: el último intento falló (el número no tiene WhatsApp,
     * Meta lo rechazó, también si lo rechaza más tarde) o pasó el tiempo y nunca salió.
     * Solo de paquetes que siguen en la oficina: uno ya entregado no necesita aviso.
     *
     * @return Collection<int, array{id: int, codigo: string, destinatario: string, telefono: string, motivo: string, cuando: Carbon}>
     */
    public static function sinEntregar(): Collection
    {
        $enLaCola = self::enLaCola();

        return Package::query()
            ->whereNotNull('aviso_pedido_at')
            ->whereNull('aviso_cerrado_at')
            ->where('aviso_pedido_at', '>=', now()->subDays(self::DIAS_DE_AVISO))
            ->where('estado', 'pendiente')
            ->orderBy('aviso_pedido_at')
            ->orderBy('id')
            ->get()
            ->map(function (Package $paquete) use ($enLaCola): ?array {
                $pedido = Carbon::parse($paquete->aviso_pedido_at);

                // Manda el último intento: si el PDF falló y salió la plantilla de solo texto, llegó
                $ultimo = WhatsappMensaje::where('package_id', $paquete->id)
                    ->where('direccion', 'saliente')
                    ->whereIn('plantilla', self::plantillas())
                    ->latest('id')
                    ->first();

                $fallo = $ultimo?->estado === 'failed';
                // Mientras su envío espera en la cola no «nunca salió»: va saliendo de a poco
                $nuncaSalio = (! $ultimo || $ultimo->created_at->lt($pedido->copy()->subMinute()))
                    && $pedido->lt(now()->subMinutes(self::MINUTOS_PARA_ENVIAR))
                    && ! isset($enLaCola[$paquete->id]);

                if (! $fallo && ! $nuncaSalio) {
                    return null;
                }

                return [
                    'id' => $paquete->id,
                    'codigo' => (string) $paquete->codigo,
                    'destinatario' => (string) $paquete->destinatario_nombre,
                    'telefono' => Telefono::corto($paquete->destinatario_telefono),
                    'motivo' => MotivoWhatsapp::deNoLlegar($paquete->destinatario_telefono, $fallo ? $ultimo : null, 'El destinatario'),
                    'cuando' => $pedido,
                ];
            })
            ->filter()
            ->values();
    }

    /** Alguien ya lo resolvió por otro lado (lo llamó, le escribió a mano): el aviso del panel se quita. */
    public static function cerrarAviso(Package $paquete): void
    {
        $paquete->forceFill(['aviso_cerrado_at' => now()])->save();
    }
}
