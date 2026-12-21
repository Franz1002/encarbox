<?php

namespace App\Http\Controllers;

use App\Services\Sucursales;
use App\Support\Permisos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * El selector de sucursal de arriba (V4, parte 4b, 21 de diciembre; Franz eligió 3A y 4A): el administrador general
 * elige qué sucursal mirar, o «Todas». Se guarda en su cuenta (users.sucursal_vista_id) y vale en todas sus pantallas
 * hasta que lo cambie. Nadie más lo usa: caja y los administradores de sucursal ven siempre la suya.
 */
class SucursalVistaController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless(Permisos::esAdminGeneral(), 403);

        $elegida = (string) $request->input('sucursal', '');
        $activas = Sucursales::activas();

        abort_unless($elegida === 'todas' || array_key_exists((int) $elegida, $activas), 422);

        $request->user()->forceFill(['sucursal_vista_id' => $elegida === 'todas' ? null : (int) $elegida])->saveQuietly();
        Sucursales::olvidarFiltro();

        // Vuelve a la pantalla donde estaba, ya con la sucursal elegida
        return redirect()->back(fallback: url('/admin'));
    }
}
