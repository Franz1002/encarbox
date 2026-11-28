<?php

namespace App\Http\Controllers;

use App\Models\WhatsappMensaje;
use App\Services\WhatsApp\ArchivosWhatsapp;
use App\Support\Permisos;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Un archivo de Conversaciones (una foto, un audio, un documento; App\Services\WhatsApp\ArchivosWhatsapp). La ruta está
 * dentro del panel: solo responde a quien inició sesión y ve Conversaciones (administradores y caja).
 *
 * Lo manda un cliente, así que no se le cree el tipo: se muestra en la página solo lo de la lista (fotos, audios,
 * videos y PDF, nunca un SVG ni una página web), y lo demás se descarga. Con «?bajar=1», también se descarga.
 */
class WhatsappArchivoController extends Controller
{
    public function __invoke(int $mensaje): BinaryFileResponse
    {
        abort_unless(Permisos::puede(Permisos::CONVERSACIONES), 403);

        $m = WhatsappMensaje::query()->findOrFail($mensaje);

        abort_unless(ArchivosWhatsapp::hay($m), 404, 'Ese archivo ya no está.');

        $mime = ArchivosWhatsapp::seMuestra($m->media_mime) ? $m->media_mime : 'application/octet-stream';
        $nombre = self::nombre($m);
        $enLaPagina = $mime !== 'application/octet-stream' && ! request()->boolean('bajar');

        $respuesta = response()->file(Storage::disk(ArchivosWhatsapp::DISCO)->path($m->media_ruta), [
            'Content-Type' => $mime,
            // Con nosniff, lo que va como «application/octet-stream» el navegador nunca lo abre como una página
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $respuesta->setContentDisposition($enLaPagina ? 'inline' : 'attachment', $nombre, Str::ascii($nombre) ?: 'archivo');

        // Es de un cliente: el navegador no lo guarda
        $respuesta->setPrivate();
        $respuesta->headers->addCacheControlDirective('no-store');

        return $respuesta;
    }

    /** El nombre con el que se baja: el del documento, o «whatsapp-123.jpg». */
    private static function nombre(WhatsappMensaje $m): string
    {
        $extension = pathinfo((string) $m->media_ruta, PATHINFO_EXTENSION) ?: 'bin';
        $nombre = trim(str_replace(['/', '\\', '"', "\r", "\n"], ' ', (string) $m->media_nombre));

        return $nombre !== '' ? Str::limit($nombre, 120, '') : 'whatsapp-' . $m->id . '.' . $extension;
    }
}
