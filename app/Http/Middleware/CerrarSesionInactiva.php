<?php

namespace App\Http\Middleware;

use App\Services\SesionInactiva;
use App\Services\UbicacionEnVivo;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * El respaldo del servidor para la sesión sin uso (App\Services\SesionInactiva). Va en el panel, también
 * en los pedidos de Livewire (persistente): si pasaron 2 horas y 2 minutos sin uso y la persona no está en ruta,
 * cierra la sesión y lleva al inicio de sesión. Lo normal es que la página cierre antes, a las 2 horas.
 */
class CerrarSesionInactiva
{
    public function handle(Request $request, Closure $next): Response
    {
        $usuario = Filament::auth()->user();

        if ($usuario === null) {
            return $next($request);
        }

        $sinUso = SesionInactiva::minutosSinUso();

        // Entró solo, con un "Recordarme" de antes (su sesión ya se había cerrado): que vuelva a poner su contraseña
        if ($sinUso === null && Filament::auth()->viaRemember()) {
            return $this->cerrar($request);
        }

        if ($sinUso !== null && $sinUso >= SesionInactiva::MINUTOS_SERVIDOR) {
            // En ruta no se corta: el repartidor maneja con el celular en el bolsillo
            if (! UbicacionEnVivo::estaEnRuta((int) $usuario->getKey())) {
                return $this->cerrar($request);
            }

            SesionInactiva::marcar();
        }

        // Abrir una página es uso. Lo que se pide solo (Livewire, la ubicación, el conteo del mapa), no
        if ($sinUso === null || ($request->isMethod('GET') && ! $request->ajax() && ! $request->hasHeader('X-Livewire'))) {
            SesionInactiva::marcar();
        }

        return $next($request);
    }

    private function cerrar(Request $request): Response
    {
        SesionInactiva::cerrar($request);

        // Livewire sigue la redirección y lleva la página al inicio de sesión; los pedidos propios esperan JSON
        if ($request->hasHeader('X-Livewire') || ! $request->expectsJson()) {
            return redirect()->to(SesionInactiva::urlInicio());
        }

        return response()->json(['seguir' => false, 'inicio' => SesionInactiva::urlInicio()], 401);
    }
}
