<?php

namespace App\Http\Controllers;

use App\Models\Captura;
use App\Services\CapturaEtiquetas;
use App\Services\LecturaEtiquetas;
use App\Services\SesionInactiva;
use App\Support\Demo;
use App\Support\Permisos;
use App\Support\Telefono;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Registrar con la cámara del celular (App\Services\CapturaEtiquetas, 2 de diciembre): la página de la cámara que abre
 * el QR de Registrar paquete (o «Ayudar a registrar»), las fotos que manda, lo escrito a mano («Escribir»), «Deshacer»,
 * lo que preguntan la PC (cada 2 segundos) y cada celular (cada 5), y la foto de cada etiqueta, que se ve al lado de su
 * paquete. Varios celulares pueden mandar al mismo registro (Registrar entre varios). Todo con la sesión del panel y
 * para quienes registran (Permisos::REGISTRAR); lo de la PC, solo para quien tiene ese registro abierto.
 */
class CapturaEtiquetasController extends Controller
{
    /** Lo que dice el celular cuando el registro de la PC ya no recibe fotos. */
    private const CERRADA = 'El registro de la PC ya terminó. Para seguir, en la PC toca «Capturar con celulares» y aquí entra desde «Ayudar a registrar» o con el QR nuevo.';

    /** La pantalla de la cámara, en el celular que escaneó el QR o entró desde «Ayudar a registrar». */
    public function celular(Request $request, string $token): Response
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $conexion = CapturaEtiquetas::conexion($token);

        // En la PC se ve enseguida que el celular entró
        if ($conexion !== null) {
            CapturaEtiquetas::celularEntro($conexion, $request->user(), siempre: true);
        }

        return response()
            ->view('capturas.celular', [
                'conexion' => $conexion,
                'token' => $token,
                'pc' => $conexion !== null ? CapturaEtiquetas::primerNombre($conexion->usuario?->name) : null,
                'tuyo' => $conexion !== null && (int) $conexion->user_id === (int) $request->user()->getKey(),
                'lee' => LecturaEtiquetas::activa(),
                'demo' => Demo::activo(),
                'tamanos' => CapturaEtiquetas::tamanos(),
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
            'tarifa' => ['nullable', $this->reglaTamano()],
        ], [
            'foto.required' => 'No llegó la foto: tómala de nuevo.',
            'foto.uploaded' => 'No llegó la foto: tómala de nuevo.',
            'foto.image' => 'Eso no es una foto.',
            'foto.mimes' => 'Manda una foto (JPG o PNG).',
            'foto.max' => 'La foto pesa demasiado.',
        ]);

        // Mandar una foto es usar el sistema: esta página no tiene el guion que cuenta los toques
        SesionInactiva::marcar();

        $captura = CapturaEtiquetas::recibir($conexion, $request->file('foto'), $request->user(), $this->tamano($request));

        return response()->json([
            'ok' => true,
            'captura' => CapturaEtiquetas::paraElCelular($captura),
            'pc' => CapturaEtiquetas::pcMirando($conexion->refresh()),
        ]);
    }

    /**
     * «Escribir» en el celular (Registrar entre varios): un paquete escrito a mano, sin foto, con el nombre, el celular,
     * qué es (sin decirlo, «Varios») y el tamaño. Llega a la lista de la PC como uno leído.
     */
    public function escribir(Request $request, string $token): JsonResponse
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $conexion = CapturaEtiquetas::conexion($token);

        if ($conexion === null) {
            return response()->json(['ok' => false, 'cerrada' => true, 'mensaje' => self::CERRADA], 410);
        }

        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:' . CapturaEtiquetas::LARGO_NOMBRE],
            'celular' => ['required', 'string', 'max:30', function (string $campo, mixed $valor, \Closure $falla): void {
                if (Telefono::normalizar((string) $valor) === null) {
                    $falla('Ese celular no existe. Bolivia: 8 dígitos. De otro país: elige el país y escribe el número.');
                }
            }],
            'descripcion' => ['nullable', 'string', 'max:' . CapturaEtiquetas::LARGO_DESCRIPCION],
            'tarifa' => ['nullable', $this->reglaTamano()],
        ], [
            'nombre.required' => 'Escribe el nombre del destinatario.',
            'nombre.max' => 'El nombre es muy largo.',
            'celular.required' => 'Escribe el celular del destinatario.',
            'celular.max' => 'Ese celular es muy largo.',
            'descripcion.max' => 'Qué es: hasta ' . CapturaEtiquetas::LARGO_DESCRIPCION . ' letras.',
        ]);

        SesionInactiva::marcar();

        $captura = CapturaEtiquetas::recibirEscrito(
            $conexion,
            $request->user(),
            (string) $datos['nombre'],
            (string) $datos['celular'],
            $datos['descripcion'] ?? null,
            $this->tamano($request),
        );

        return response()->json([
            'ok' => true,
            'captura' => CapturaEtiquetas::paraElCelular($captura),
            'pc' => CapturaEtiquetas::pcMirando($conexion->refresh()),
        ]);
    }

    /**
     * Cómo va, para el celular (pregunta cada 5 segundos, no cuenta como uso de la sesión): de quién es el registro,
     * cuántos paquetes van y cuánto mandó cada uno, si la PC está mirando y lo suyo, para mostrarlo al recargar.
     */
    public function estado(Request $request, string $token): JsonResponse
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $conexion = CapturaEtiquetas::conexion($token);

        if ($conexion === null) {
            return response()->json(['cerrada' => true, 'mensaje' => self::CERRADA])->header('Cache-Control', 'no-store');
        }

        CapturaEtiquetas::celularEntro($conexion, $request->user());

        return response()
            ->json(CapturaEtiquetas::resumen($conexion, $request->user()))
            ->header('Cache-Control', 'no-store');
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

    /**
     * Cómo va, para la PC que tiene el registro abierto: pregunta cada 2 segundos (no cuenta como uso de la sesión) y
     * cuenta lo de su formulario, para los celulares: cuántos paquetes tiene la lista y cuántos de esos se escribieron en
     * la PC (en la dirección) y el remitente (en el encabezado X-Encarbox-Remitente, codificado: las direcciones quedan
     * en el registro de accesos del hosting, y el nombre de una persona no va ahí).
     */
    public function pc(Request $request, string $token): JsonResponse
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $conexion = CapturaEtiquetas::deLaPc($token, auth()->user());

        $dePc = $request->has('lista') ? [
            'remitente' => rawurldecode((string) $request->header('X-Encarbox-Remitente', '')),
            'lista' => is_numeric($request->query('lista')) ? (int) $request->query('lista') : null,
            'en_pc' => is_numeric($request->query('en_pc')) ? (int) $request->query('en_pc') : 0,
        ] : [];

        return response()
            ->json($conexion !== null ? CapturaEtiquetas::paraLaPc($conexion, $dePc) : ['cerrada' => true])
            ->header('Cache-Control', 'no-store');
    }

    /** El tamaño elegido en el celular tiene que ser uno de los de la lista (Bs 3, 5 o 7). */
    private function reglaTamano(): \Closure
    {
        return function (string $campo, mixed $valor, \Closure $falla): void {
            if (filled($valor) && ! CapturaEtiquetas::tamanoValido($valor)) {
                $falla('Elige uno de los tamaños.');
            }
        };
    }

    private function tamano(Request $request): ?float
    {
        $tarifa = $request->input('tarifa');

        return filled($tarifa) && CapturaEtiquetas::tamanoValido($tarifa) ? (float) $tarifa : null;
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
