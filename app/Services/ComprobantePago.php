<?php

namespace App\Services;

use App\Models\Package;
use App\Services\WhatsApp\CloudApi;
use App\Support\Domicilio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * El comprobante de pago que el cliente envía por WhatsApp después de pagar el QR.
 *
 * El archivo se baja de WhatsApp y se guarda dentro de storage (no en la carpeta pública):
 * en el panel se ve por una ruta que pide haber iniciado sesión.
 */
class ComprobantePago
{
    /** Lo que se acepta como comprobante, con la extensión con la que se guarda. */
    public const TIPOS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    public const MAX_MB = 10;

    private const DISCO = 'local';

    private const CARPETA = 'comprobantes';

    private const RUTA = 'filament.admin.domicilio.comprobante';

    /** El cliente envió su comprobante: queda anotado en el paquete. El archivo se baja aparte. */
    public static function anotar(Package $p, string $mediaId): void
    {
        // Si ya había enviado otro para este mismo cobro, vale el último
        if (self::guardado($p)) {
            Storage::disk(self::DISCO)->delete($p->domicilio_comprobante);
        }

        $p->forceFill([
            'domicilio_comprobante_at' => now(),
            'domicilio_comprobante' => null,
            'domicilio_comprobante_media' => $mediaId,
        ])->save();
    }

    /** Baja de WhatsApp el archivo anotado y lo guarda. Devuelve false si no se pudo (se reintenta al abrirlo). */
    public static function bajar(Package $p, CloudApi $api): bool
    {
        if (blank($p->domicilio_comprobante_media)) {
            return false;
        }

        try {
            $archivo = $api->descargarMedia((string) $p->domicilio_comprobante_media, self::MAX_MB * 1024 * 1024);
            $extension = self::TIPOS[$archivo['mime']] ?? null;

            if ($extension === null) {
                Log::info("Comprobante de {$p->codigo}: no se guarda un archivo de tipo {$archivo['mime']}.");

                return false;
            }

            $ruta = self::CARPETA . '/' . $p->id . '-' . now()->format('Ymd-His') . '-' . Str::lower(Str::random(6)) . '.' . $extension;

            Storage::disk(self::DISCO)->put($ruta, $archivo['contenido']);
            $p->forceFill(['domicilio_comprobante' => $ruta])->save();

            return true;
        } catch (Throwable $e) {
            Log::warning("WhatsApp: no se pudo bajar el comprobante de {$p->codigo}: {$e->getMessage()}");

            return false;
        }
    }

    /** El cliente ya envió un comprobante para el cobro actual. */
    public static function tiene(Package $p): bool
    {
        return $p->domicilio_comprobante_at !== null;
    }

    /** El archivo ya está guardado en el sistema. */
    public static function guardado(Package $p): bool
    {
        return filled($p->domicilio_comprobante) && Storage::disk(self::DISCO)->exists($p->domicilio_comprobante);
    }

    /**
     * El archivo, para mostrarlo. Si todavía no se había podido bajar, lo intenta ahora.
     *
     * @return array{ruta: string, mime: string, nombre: string}|null
     */
    public static function archivo(Package $p, CloudApi $api): ?array
    {
        if (! self::tiene($p) || (! self::guardado($p) && ! self::bajar($p, $api))) {
            return null;
        }

        $extension = strtolower(pathinfo((string) $p->domicilio_comprobante, PATHINFO_EXTENSION));

        return [
            'ruta' => Storage::disk(self::DISCO)->path($p->domicilio_comprobante),
            'mime' => array_search($extension, self::TIPOS, true) ?: 'application/octet-stream',
            'nombre' => 'comprobante-' . $p->codigo . '.' . $extension,
        ];
    }

    /** Se puede mostrar como imagen (un PDF se abre aparte). */
    public static function esImagen(Package $p): bool
    {
        return self::guardado($p)
            && in_array(strtolower(pathinfo((string) $p->domicilio_comprobante, PATHINFO_EXTENSION)), ['jpg', 'png', 'webp'], true);
    }

    /** Dirección para ver el comprobante en el panel. Null si el cliente no envió ninguno. */
    public static function url(Package $p): ?string
    {
        if (! self::tiene($p) || ! Route::has(self::RUTA)) {
            return null;
        }

        // ?v= cambia si el cliente envía otro comprobante, así el navegador no muestra el anterior
        return route(self::RUTA, ['paquete' => $p->id, 'v' => substr(md5((string) $p->domicilio_comprobante_at), 0, 8)]);
    }

    /** "Comprobante recibido a las 14:52." Null si no hay. */
    public static function texto(Package $p): ?string
    {
        if (! self::tiene($p)) {
            return null;
        }

        $cuando = Carbon::parse($p->domicilio_comprobante_at);

        return 'Comprobante recibido '
            . ($cuando->isToday() ? 'a las ' . $cuando->format('H:i') : 'el ' . Domicilio::fechaLegible($cuando) . ' a las ' . $cuando->format('H:i'))
            . '.';
    }
}
