<?php

namespace App\Services;

use App\Models\Package;
use App\Models\WhatsappMensaje;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DocumentoPdf;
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
}
