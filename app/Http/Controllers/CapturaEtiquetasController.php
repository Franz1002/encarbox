<?php

namespace App\Http\Controllers;

use App\Models\Captura;
use App\Services\CapturaEtiquetas;
use App\Services\LecturaEtiquetas;
use App\Services\SesionInactiva;
use App\Support\Demo;
use App\Support\Permisos;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Registrar con la cámara del celular (App\Services\CapturaEtiquetas, 2 de diciembre): la página de la cámara que abre
 * el QR de Registrar paquete, las fotos que manda, «Deshacer», lo que pregunta la PC cada 2 segundos y la foto de cada
 * etiqueta, que se ve al lado de su paquete. Todo con la sesión del panel y para quienes registran
 * (Permisos::REGISTRAR); lo de la PC, solo para quien tiene ese registro abierto.
 */
class CapturaEtiquetasController extends Controller
{
    /** Lo que dice el celular cuando el registro de la PC ya no recibe fotos. */
    private const CERRADA = 'El registro de la PC ya terminó. Para seguir, toca «Capturar con el celular» en la PC y escanea el QR nuevo.';

    /** La pantalla de la cámara, en el celular que escaneó el QR. */
    public function celular(string $token): Response
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $conexion = CapturaEtiquetas::conexion($token);

        // En la PC se ve enseguida que el celular entró
        $conexion?->forceFill(['celular_visto_at' => now(), 'celular_por' => auth()->id()])->save();

        return response()
            ->view('capturas.celular', [
                'conexion' => $conexion,
                'token' => $token,
                'pc' => $conexion !== null ? CapturaEtiquetas::primerNombre($conexion->usuario?->name) : null,
                'lee' => LecturaEtiquetas::activa(),
                'demo' => Demo::activo(),
            ])
            ->header('Cache-Control', 'no-store');
    }

    /** Una foto desde el celular: se guarda, se lee y queda lista para la PC. Responde lo que se leyó. */
    public function subir(Request $request, string $token): JsonResponse
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $conexion = CapturaEtiquetas::conexion($token);

        if ($conexion === null) {
            return response()->json(['ok' => false, 'cerrada' => true, 'mensaje' => self::CERRADA], 410);
        }

        $request->validate([
            'foto' => ['required', 'file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:' . CapturaEtiquetas::KB_FOTO],
        ], [
            'foto.required' => 'No llegó la foto: tómala de nuevo.',
            'foto.uploaded' => 'No llegó la foto: tómala de nuevo.',
            'foto.image' => 'Eso no es una foto.',
            'foto.mimes' => 'Manda una foto (JPG o PNG).',
            'foto.max' => 'La foto pesa demasiado.',
        ]);

        // Mandar una foto es usar el sistema: esta página no tiene el guion que cuenta los toques
        SesionInactiva::marcar();

        $captura = CapturaEtiquetas::recibir($conexion, $request->file('foto'), $request->user());

        return response()->json([
            'ok' => true,
            'captura' => CapturaEtiquetas::paraElCelular($captura),
            'pc' => CapturaEtiquetas::pcMirando($conexion->refresh()),
        ]);
    }

    /** «Deshacer» en el celular: esa foto no va, o sale de la lista de la PC. */
    public function deshacer(string $token, int $captura): JsonResponse
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $conexion = CapturaEtiquetas::conexion($token);

        if ($conexion === null) {
            return response()->json(['ok' => false, 'cerrada' => true, 'mensaje' => self::CERRADA], 410);
        }

        $deshecha = CapturaEtiquetas::deshacer($conexion, $captura);

        if ($deshecha === null) {
            return response()->json(['ok' => false, 'mensaje' => 'Ya no se puede deshacer: ese paquete ya se registró.'], 409);
        }

        SesionInactiva::marcar();

        return response()->json(['ok' => true, 'captura' => CapturaEtiquetas::paraElCelular($deshecha)]);
    }

    /** Cómo va, para la PC que tiene el registro abierto: pregunta cada 2 segundos (no cuenta como uso de la sesión). */
    public function pc(string $token): JsonResponse
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $conexion = CapturaEtiquetas::deLaPc($token, auth()->user());

        return response()
            ->json($conexion !== null ? CapturaEtiquetas::paraLaPc($conexion) : ['cerrada' => true])
            ->header('Cache-Control', 'no-store');
    }

    /** La foto de una etiqueta, para verla al lado de su paquete en la PC. Sin que el navegador la guarde. */
    public function foto(int $captura): BinaryFileResponse
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $encontrada = Captura::query()->find($captura);
        $ruta = $encontrada !== null ? CapturaEtiquetas::rutaFoto($encontrada) : null;

        abort_if($ruta === null, 404);

        return response()->file($ruta, [
            'Content-Type' => str_ends_with($ruta, '.png') ? 'image/png' : 'image/jpeg',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
