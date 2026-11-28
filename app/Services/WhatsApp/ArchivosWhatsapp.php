<?php

namespace App\Services\WhatsApp;

use App\Models\WhatsappMensaje;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Los archivos de Conversaciones (28 de noviembre, a pedido de Franz): las fotos, audios, videos, documentos y stickers
 * que mandan los clientes, y lo que el personal manda desde el panel. Meta los guarda solo 30 días, así que el sistema
 * baja los que llegan (en la cola, App\Jobs\GuardarArchivoWhatsapp) y los guarda privados, como los comprobantes: en
 * storage/app/private/whatsapp, fuera de la carpeta pública, y se ven por una ruta con sesión
 * (WhatsappArchivoController). Se borran solos a los 90 días (lo eligió Franz). Los comprobantes de pago siguen
 * guardándose aparte, como siempre (ComprobantePago).
 */
final class ArchivosWhatsapp
{
    public const DISCO = 'local';

    public const CARPETA = 'whatsapp';

    public const DIAS = 90;

    /** Lo más pesado que se baja o se manda. Un video largo no: se ve en el celular de la oficina. */
    public const MAX_BYTES = 16 * 1024 * 1024;

    /** Los mensajes que traen un archivo. */
    public const TIPOS = ['image', 'audio', 'video', 'document', 'sticker'];

    /** Lo que se muestra en la página (el resto se descarga). */
    private const EXTENSIONES = [
        'image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif',
        'audio/ogg' => 'ogg', 'audio/mpeg' => 'mp3', 'audio/mp4' => 'm4a', 'audio/aac' => 'aac', 'audio/amr' => 'amr',
        'video/mp4' => 'mp4', 'video/3gpp' => '3gp',
        'application/pdf' => 'pdf',
    ];

    /** El archivo de un mensaje que llegó, según Meta: su id, su tipo y su nombre (los documentos lo traen). */
    public static function deMeta(WhatsappMensaje $m): ?array
    {
        $datos = (array) (($m->payload ?? [])[$m->tipo] ?? []);

        if (! in_array($m->tipo, self::TIPOS, true) || empty($datos['id'])) {
            return null;
        }

        return [
            'id' => (string) $datos['id'],
            'mime' => strtolower(trim(explode(';', (string) ($datos['mime_type'] ?? ''))[0])),
            'nombre' => isset($datos['filename']) ? Str::limit((string) $datos['filename'], 200, '') : null,
        ];
    }

    /**
     * Baja de Meta el archivo de un mensaje que llegó y lo guarda. Nunca lanza errores: si no se pudo, lo anota en el
     * mensaje («muy_grande» o «no_se_pudo», en error) y la conversación lo dice.
     */
    public static function guardarEntrante(WhatsappMensaje $m): bool
    {
        $meta = self::deMeta($m);

        if ($meta === null || filled($m->media_ruta)) {
            return false;
        }

        try {
            $archivo = app(CloudApi::class)->descargarMedia($meta['id'], self::MAX_BYTES);
        } catch (Throwable $e) {
            $grande = str_contains($e->getMessage(), 'pesa demasiado');
            Log::warning('WhatsApp: no se pudo bajar un archivo de Conversaciones: ' . Str::limit($e->getMessage(), 160));
            $m->forceFill(['error' => $grande ? 'muy_grande' : 'no_se_pudo', 'media_mime' => $meta['mime'] ?: null, 'media_nombre' => $meta['nombre']])->save();

            return false;
        }

        self::guardar($m, $archivo['contenido'], $archivo['mime'] ?: $meta['mime'], $meta['nombre']);

        return true;
    }

    /** Guarda el archivo de un mensaje (llegado o mandado desde el panel) y lo anota en el mensaje. */
    public static function guardar(WhatsappMensaje $m, string $contenido, string $mime, ?string $nombre): void
    {
        $mime = strtolower(trim(explode(';', $mime)[0]));
        $extension = self::EXTENSIONES[$mime] ?? 'bin';
        $ruta = self::CARPETA . '/' . now()->format('Y-m') . '/' . $m->getKey() . '-' . Str::lower(Str::random(12)) . '.' . $extension;

        Storage::disk(self::DISCO)->put($ruta, $contenido);

        $m->forceFill([
            'media_ruta' => $ruta,
            'media_mime' => $mime,
            'media_nombre' => $nombre,
            'media_bytes' => strlen($contenido),
            // En lo que llega, «error» decía por qué no se bajó; en lo que sale es el de Meta y se queda
            'error' => $m->direccion === 'entrante' ? null : $m->error,
        ])->save();
    }

    /** Lo que el personal puede mandar desde Conversaciones: fotos y documentos, como en WhatsApp. */
    public const FOTOS = ['image/jpeg', 'image/png', 'image/webp'];

    public const DOCUMENTOS = [
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'text/plain' => 'txt',
    ];

    /** Lo más pesado que se manda: un documento hasta 10 MB; una foto se achica antes (WhatsApp acepta hasta 5 MB). */
    public const MAX_BYTES_ENVIO = 10 * 1024 * 1024;

    private const MAX_PIXELES = 40_000_000;

    private const LADO_MAXIMO = 2048;

    /**
     * La foto lista para WhatsApp: derecha (el giro que guardó la cámara), de hasta 2048 píxeles de lado, en JPEG y sin
     * los datos de la cámara, que a veces dicen dónde se tomó. Null si GD no la puede leer.
     */
    public static function fotoParaEnviar(string $ruta): ?string
    {
        $info = @getimagesize($ruta);

        if (! is_array($info) || ! function_exists('imagecreatefromstring') || (int) $info[0] * (int) $info[1] > self::MAX_PIXELES) {
            return null;
        }

        $imagen = @imagecreatefromstring((string) @file_get_contents($ruta));

        if ($imagen === false) {
            return null;
        }

        $giro = ($info['mime'] ?? '') === 'image/jpeg' && function_exists('exif_read_data') ? (int) (@exif_read_data($ruta)['Orientation'] ?? 1) : 1;
        $imagen = \App\Services\Incidencias::enderezar($imagen, $giro);

        $ancho = imagesx($imagen);
        $alto = imagesy($imagen);
        $escala = min(1, self::LADO_MAXIMO / max($ancho, $alto));
        $nuevoAncho = max(1, (int) round($ancho * $escala));
        $nuevoAlto = max(1, (int) round($alto * $escala));

        // Sobre blanco: un PNG transparente en JPEG quedaría con el fondo negro
        $lienzo = imagecreatetruecolor($nuevoAncho, $nuevoAlto);
        imagefill($lienzo, 0, 0, imagecolorallocate($lienzo, 255, 255, 255));
        imagecopyresampled($lienzo, $imagen, 0, 0, 0, 0, $nuevoAncho, $nuevoAlto, $ancho, $alto);
        imagedestroy($imagen);

        foreach ([85, 70, 55] as $calidad) {
            ob_start();
            $hecho = imagejpeg($lienzo, null, $calidad);
            $jpeg = (string) ob_get_clean();

            if ($hecho && $jpeg !== '' && strlen($jpeg) <= 5 * 1024 * 1024) {
                imagedestroy($lienzo);

                return $jpeg;
            }
        }

        imagedestroy($lienzo);

        return null;
    }

    /** ¿Está el archivo guardado? */
    public static function hay(WhatsappMensaje $m): bool
    {
        return filled($m->media_ruta) && Storage::disk(self::DISCO)->exists($m->media_ruta);
    }

    /** ¿Se puede mostrar en la página (imagen, audio, video o PDF)? Lo demás se descarga. */
    public static function seMuestra(?string $mime): bool
    {
        return $mime !== null && isset(self::EXTENSIONES[$mime]);
    }

    /** «240 KB», «1,2 MB» */
    public static function peso(?int $bytes): ?string
    {
        if (! $bytes) {
            return null;
        }

        return $bytes >= 1048576
            ? number_format($bytes / 1048576, 1, ',', '.') . ' MB'
            : max(1, (int) round($bytes / 1024)) . ' KB';
    }

    /**
     * Los archivos de hace más de 90 días se borran (los dos sentidos). El mensaje queda con su tipo y su nombre, sin el
     * archivo: la conversación dice que ya se borró. Lo corre la pantalla Conversaciones, una de cada 50 veces que se
     * abre, sin tarea programada, de a 500.
     */
    public static function olvidarViejos(): int
    {
        $borrados = 0;

        WhatsappMensaje::query()
            ->whereNotNull('media_ruta')
            ->where('media_ruta', 'like', self::CARPETA . '/%')
            ->where('created_at', '<', now()->subDays(self::DIAS))
            ->orderBy('id')
            ->limit(500)
            ->get()
            ->each(function (WhatsappMensaje $m) use (&$borrados): void {
                Storage::disk(self::DISCO)->delete($m->media_ruta);
                $m->forceFill(['media_ruta' => null])->save();
                $borrados++;
            });

        return $borrados;
    }

    /**
     * Cómo está el archivo de un mensaje, para dibujarlo: «listo», «bajando» (llegó hace poco y la cola todavía no lo
     * bajó), «muy_grande», «no_se_pudo» o «borrado» (pasaron los 90 días). Null si el mensaje no trae archivo.
     */
    public static function estado(WhatsappMensaje $m): ?string
    {
        if (filled($m->media_ruta)) {
            return 'listo';
        }

        if ($m->direccion === 'entrante' && in_array($m->error, ['muy_grande', 'no_se_pudo'], true)) {
            return $m->error;
        }

        if ($m->created_at !== null && $m->created_at->lt(now()->subDays(self::DIAS)) && (filled($m->media_mime) || self::deMeta($m) !== null)) {
            return 'borrado';
        }

        if ($m->direccion === 'entrante' && self::deMeta($m) !== null) {
            // La cola lo baja en menos de un minuto; si pasó más, no se pudo
            return $m->created_at !== null && $m->created_at->gt(now()->subMinutes(10)) ? 'bajando' : 'no_se_pudo';
        }

        return null;
    }
}
