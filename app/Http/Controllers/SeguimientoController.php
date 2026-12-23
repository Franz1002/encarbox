<?php

namespace App\Http\Controllers;

use App\Models\Acceso;
use App\Models\Package;
use App\Services\SeguimientoPaquete;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * El seguimiento del paquete en el sitio web (App\Services\SeguimientoPaquete), sin cuenta:
 *
 * - GET  /seguimiento                     el formulario (número de paquete y últimos 4 dígitos del celular)
 * - POST /seguimiento                     la consulta; si acierta, lleva a la página del paquete
 * - GET  /seguimiento/ENB-K3A7UV          el paquete, para quien ya acertó en esta sesión; si no, el formulario
 *                                         con el número escrito (es el enlace que va en los mensajes)
 * - GET  /seguimiento/ENB-K3A7UV/en-vivo  lo que se actualiza solo mientras va en camino (el mapa)
 *
 * Cada consulta queda en el registro de accesos. 10 consultas fallidas desde una misma conexión la frenan
 * 15 minutos: con eso, nadie encuentra paquetes probando números. Y 30 de un mismo número en un día, desde donde sea,
 * lo dejan sin consulta en la web hasta el día siguiente. Quien ya lo había abierto lo sigue viendo.
 */
class SeguimientoController extends Controller
{
    public function formulario(Request $request): Response
    {
        return $this->formularioCon(SeguimientoPaquete::codigo(self::texto($request->query('paquete'))));
    }

    public function consultar(Request $request): RedirectResponse
    {
        $codigo = SeguimientoPaquete::codigo(self::texto($request->input('codigo')));
        $digitos = (string) preg_replace('/\D+/', '', self::texto($request->input('digitos')));

        // Lo mal escrito no cuenta como intento: no revela nada y suele ser un error de dedo
        $errores = array_filter([
            'codigo' => $codigo === null ? 'Escriba el número de paquete como aparece en su mensaje: ENB- y 6 letras o números.' : null,
            'digitos' => strlen($digitos) !== 4 ? 'Escriba los últimos 4 dígitos de su celular.' : null,
        ]);

        if ($errores !== []) {
            return $this->volver($codigo ?? mb_substr(self::texto($request->input('codigo')), 0, 20), $errores);
        }

        $llave = 'seguimiento:' . $request->ip();

        if (RateLimiter::tooManyAttempts($llave, SeguimientoPaquete::INTENTOS)) {
            $minutos = max(1, (int) ceil(RateLimiter::availableIn($llave) / 60));

            // Se anota una vez por freno, no cada vez que se insiste
            if (Cache::add('seguimiento-frenado:' . $request->ip(), true, RateLimiter::availableIn($llave))) {
                Acceso::anotar('seguimiento_frenado', detalle: SeguimientoPaquete::INTENTOS . ' consultas fallidas: se frenó por '
                    . SeguimientoPaquete::MINUTOS_FRENO . ' minutos.');
            }

            return $this->volver($codigo, [
                'codigo' => "Hizo muchos intentos. Por seguridad, espere {$minutos} " . ($minutos === 1 ? 'minuto' : 'minutos') . ' y vuelva a intentar.',
            ]);
        }

        if (SeguimientoPaquete::paqueteFrenado($codigo)) {
            return $this->volver($codigo, [
                'codigo' => 'Por seguridad, hoy no se puede consultar este número de paquete aquí. Escríbanos por WhatsApp y le decimos cómo va, o vuelva a intentar mañana.',
            ]);
        }

        $paquete = SeguimientoPaquete::buscar($codigo, $digitos);

        if ($paquete === null) {
            RateLimiter::hit($llave, SeguimientoPaquete::MINUTOS_FRENO * 60);
            Acceso::anotar('seguimiento_fallido', detalle: "Paquete {$codigo}");

            // Se anota en la que lo frena, con la conexión de quien estaba probando, y no cuando después llega el dueño
            if (SeguimientoPaquete::falloDelPaquete($codigo)) {
                Acceso::anotar('seguimiento_frenado', detalle: "Paquete {$codigo}. " . SeguimientoPaquete::INTENTOS_PAQUETE
                    . ' consultas fallidas hoy, sumando todas las conexiones: no se consulta en la web hasta mañana.');
            }

            return $this->volver($codigo, [
                'codigo' => 'No encontramos un paquete con esos datos. Revise el número de paquete y los últimos 4 dígitos del celular.',
            ]);
        }

        Acceso::anotar('seguimiento', detalle: "Paquete {$paquete->codigo}");
        SeguimientoPaquete::permitir($paquete);

        return redirect()->route('seguimiento.paquete', ['codigo' => $paquete->codigo]);
    }

    public function paquete(string $codigo): Response|RedirectResponse
    {
        $normal = SeguimientoPaquete::codigo($codigo);

        if ($normal === null) {
            return redirect()->route('seguimiento');
        }

        // Una sola dirección por paquete: "enb-k3a7uv" lleva a "ENB-K3A7UV"
        if ($normal !== $codigo) {
            return redirect()->route('seguimiento.paquete', ['codigo' => $normal]);
        }

        $paquete = Package::query()->where('codigo', $normal)->first();

        // Exista o no, sin los 4 dígitos se ve lo mismo: el formulario con el número escrito
        if ($paquete === null || ! SeguimientoPaquete::puedeVer($paquete)) {
            return $this->formularioCon($normal);
        }

        $paquete->loadMissing('repartidor:id,name,celular');

        return $this->privada(response()->view('publico.seguimiento-paquete', [
            'paquete' => $paquete,
            'estado' => SeguimientoPaquete::estado($paquete),
            'vivo' => SeguimientoPaquete::enVivo($paquete),
        ]));
    }

    /** «¿Cómo le fue?»: una sola vez por paquete entregado, y solo quien lo puede ver (acertó sus datos en esta sesión). */
    public function calificar(Request $request, string $codigo): RedirectResponse
    {
        $normal = SeguimientoPaquete::codigo($codigo);
        $paquete = $normal !== null ? Package::query()->where('codigo', $normal)->first() : null;

        abort_if($paquete === null || ! SeguimientoPaquete::puedeVer($paquete), 404);

        $volver = redirect()->to(route('seguimiento.paquete', ['codigo' => $paquete->codigo]) . '#calificar');

        if (! \App\Services\Calificaciones::puedeCalificar($paquete)) {
            return $volver;
        }

        $datos = $request->validate([
            'estrellas' => ['required', 'integer', 'between:1,5'],
            'comentario' => ['nullable', 'string', 'max:500'],
        ], [
            'estrellas.required' => 'Elija de 1 a 5 estrellas.',
            'estrellas.integer' => 'Elija de 1 a 5 estrellas.',
            'estrellas.between' => 'Elija de 1 a 5 estrellas.',
            'comentario.max' => 'El comentario puede tener hasta 500 letras.',
        ]);

        \App\Services\Calificaciones::guardar($paquete, (int) $datos['estrellas'], $datos['comentario'] ?? null);

        return $volver;
    }

    public function enVivo(string $codigo): JsonResponse
    {
        $normal = SeguimientoPaquete::codigo($codigo);
        $paquete = $normal !== null ? Package::query()->where('codigo', $normal)->first() : null;

        abort_if($paquete === null || ! SeguimientoPaquete::puedeVer($paquete), 404);

        $paquete->loadMissing('repartidor:id,name,celular');

        return $this->privada(response()->json(SeguimientoPaquete::enVivo($paquete)));
    }

    /** Lo que llegó en un campo, como texto. Un campo mandado como lista (?paquete[]=…) no es un error del sistema. */
    private static function texto(mixed $valor): string
    {
        return is_scalar($valor) ? (string) $valor : '';
    }

    private function formularioCon(?string $codigo): Response
    {
        return response()->view('publico.seguimiento', ['codigo' => old('codigo', $codigo)]);
    }

    /** De vuelta al formulario, con el número escrito y lo que estuvo mal. */
    private function volver(?string $codigo, array $errores): RedirectResponse
    {
        return redirect()->route('seguimiento')->withErrors($errores)->withInput(['codigo' => $codigo]);
    }

    /** Lo de un paquete no queda guardado en el navegador ni en un buscador. */
    private function privada(Response|JsonResponse $respuesta): Response|JsonResponse
    {
        $respuesta->headers->set('Cache-Control', 'no-store, private');
        $respuesta->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $respuesta;
    }
}
