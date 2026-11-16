<?php

namespace App\Services;

use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;
use App\Support\Telefono;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DocumentoPdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * El comprobante del remitente: un PDF por recibo con todos sus paquetes
 * (destinatario, celular y código de retiro de cada uno).
 *
 * Es la versión digital del ticket que se imprime al registrar. Sirve sobre todo cuando un
 * remitente deja muchos paquetes para personas distintas: ahí tiene el código de cada una.
 */
class ComprobanteRemitente
{
    /** Un comprobante que no llegó se avisa en el panel durante estos días; después ya no sirve insistir. */
    public const DIAS_DE_AVISO = 7;

    /**
     * Minutos que se le dan a la cola para enviarlo (con sus reintentos al minuto y a los 5 minutos)
     * antes de avisar que no salió.
     */
    public const MINUTOS_PARA_ENVIAR = 10;

    /** Los paquetes del mismo recibo, en el orden en que se registraron. */
    public static function paquetes(Package $paquete): Collection
    {
        if (! $paquete->lote) {
            return collect([$paquete]);
        }

        return Package::where('lote', $paquete->lote)->orderBy('id')->get();
    }

    /** "R-00123", igual que en el ticket impreso. */
    public static function numero(Package $paquete): string
    {
        return $paquete->lote ?: 'R-' . str_pad((string) $paquete->id, 5, '0', STR_PAD_LEFT);
    }

    public static function nombreArchivo(Package $paquete): string
    {
        return 'Encarbox-' . self::numero($paquete) . '.pdf';
    }

    /** "1 paquete" o "20 paquetes" */
    public static function cantidad(int $paquetes): string
    {
        return $paquetes === 1 ? '1 paquete' : "{$paquetes} paquetes";
    }

    /** El PDF, en hoja A5: en el celular se lee sin tener que agrandar. */
    public static function pdf(Collection $paquetes): DocumentoPdf
    {
        $primero = $paquetes->first();

        return Pdf::loadView('pdf.comprobante-remitente', [
            'paquetes' => $paquetes->values(),
            'primero' => $primero,
            'numero' => self::numero($primero),
            'cantidad' => self::cantidad($paquetes->count()),
            // La tarifa se fija por paquete según su tamaño: se muestra la más baja como "desde"
            'tarifaDesde' => (float) $paquetes->min('costo_almacenaje'),
            'tarifaUnica' => $paquetes->pluck('costo_almacenaje')->map(fn ($t) => (float) $t)->unique()->count() === 1,
            'negocio' => config('encarbox.negocio'),
        ])->setPaper('a5');
    }

    /**
     * El último comprobante de este recibo que salió bien por WhatsApp, o null si no hubo.
     * El mensaje queda anotado en el primer paquete del recibo.
     */
    public static function ultimoEnvio(Collection $paquetes): ?WhatsappMensaje
    {
        return WhatsappMensaje::whereIn('package_id', $paquetes->pluck('id'))
            ->where('direccion', 'saliente')
            ->where('plantilla', config('encarbox.whatsapp_plantillas.comprobante_remitente'))
            ->where('estado', '!=', 'failed')
            ->latest('id')
            ->first();
    }

    /** ¿Ya salió bien el comprobante de este recibo? Para no repetirlo si la cola reintenta. */
    public static function yaEnviado(Collection $paquetes): bool
    {
        return self::ultimoEnvio($paquetes) !== null;
    }

    /**
     * Anota que este recibo pidió su comprobante por WhatsApp (al registrar o con "Enviar comprobante").
     * Desde aquí, si no llega, el panel lo avisa. Un pedido nuevo reabre un aviso que se había quitado.
     */
    public static function pedir(Package $paquete): void
    {
        // Columnas fuera de $fillable, como las demás nuevas de packages: se guardan con forceFill
        self::paquetes($paquete)->first()
            ->forceFill(['comprobante_pedido_at' => now(), 'comprobante_aviso_cerrado_at' => null])
            ->save();
    }

    /**
     * Los comprobantes que se pidieron por WhatsApp y no llegaron: el último intento falló (el número
     * no tiene WhatsApp, Meta lo rechazó) o pasó el tiempo y nunca salió. El remitente cree que lo va
     * a recibir, así que alguien tiene que enterarse: se muestran arriba en todo el panel hasta que
     * se reenvía bien o alguien quita el aviso.
     *
     * @return Collection<int, array{id: int, recibo: string, remitente: string, telefono: string, cantidad: string, motivo: string, cuando: Carbon}>
     */
    public static function sinEntregar(): Collection
    {
        $plantilla = config('encarbox.whatsapp_plantillas.comprobante_remitente');

        return Package::query()
            ->whereNotNull('comprobante_pedido_at')
            ->whereNull('comprobante_aviso_cerrado_at')
            ->where('comprobante_pedido_at', '>=', now()->subDays(self::DIAS_DE_AVISO))
            ->orderBy('comprobante_pedido_at')
            ->get()
            ->map(function (Package $primero) use ($plantilla): ?array {
                $pedido = Carbon::parse($primero->comprobante_pedido_at);

                // El mensaje queda anotado en el primer paquete del recibo. Manda el último intento
                $ultimo = WhatsappMensaje::where('package_id', $primero->id)
                    ->where('direccion', 'saliente')
                    ->where('plantilla', $plantilla)
                    ->latest('id')
                    ->first();

                $fallo = $ultimo?->estado === 'failed';
                $nuncaSalio = (! $ultimo || $ultimo->created_at->lt($pedido->copy()->subMinute()))
                    && $pedido->lt(now()->subMinutes(self::MINUTOS_PARA_ENVIAR));

                if (! $fallo && ! $nuncaSalio) {
                    return null;
                }

                return [
                    'id' => $primero->id,
                    'recibo' => self::numero($primero),
                    'remitente' => (string) $primero->remitente_nombre,
                    'telefono' => Telefono::corto($primero->remitente_telefono),
                    'cantidad' => self::cantidad(self::paquetes($primero)->count()),
                    'motivo' => self::motivoDeNoLlegar($primero, $fallo ? $ultimo : null),
                    'cuando' => $pedido,
                ];
            })
            ->filter()
            ->values();
    }

    /** Alguien ya lo resolvió por otro lado (se lo dio impreso, lo mandó a mano): el aviso se quita. */
    public static function cerrarAviso(Package $paquete): void
    {
        self::paquetes($paquete)->first()
            ->forceFill(['comprobante_aviso_cerrado_at' => now()])
            ->save();
    }

    /** Por qué no llegó, con palabras para el personal. El error de Meta tal cual queda en el mensaje guardado. */
    private static function motivoDeNoLlegar(Package $primero, ?WhatsappMensaje $fallido): string
    {
        if (WhatsappBaja::estaDeBaja($primero->remitente_telefono)) {
            return 'El remitente pidió no recibir mensajes por este WhatsApp.';
        }

        if (! $fallido) {
            return 'El sistema no llegó a enviarlo.';
        }

        $error = mb_strtolower((string) $fallido->error);

        return match (true) {
            str_contains($error, 'payment') => 'Meta no lo envió por un problema con el pago de la cuenta de WhatsApp.',
            str_contains($error, 'undeliverable'),
            str_contains($error, 'not a valid whatsapp'),
            str_contains($error, 'incapable') => 'Ese celular no tiene WhatsApp o no puede recibir el mensaje. Revisa el número.',
            str_contains($error, 'access token') => 'WhatsApp rechazó la clave de acceso del sistema.',
            str_contains($error, 'template') => 'Meta no aceptó la plantilla del comprobante.',
            default => 'WhatsApp no pudo entregarlo.',
        };
    }
}
