<?php

namespace App\Http\Middleware;

use App\Services\Sucursales;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marca el pedido como del panel (V4, parte 4b, 21 de diciembre): ahí, y solo ahí, cada oficina ve sus paquetes
 * (App\Services\Sucursales::filtro, que usa el filtro de App\Models\Package). Va en el panel como persistente, así
 * también vale en los pedidos de Livewire de sus pantallas.
 *
 * Se apaga recién al terminar el pedido (terminate), no al volver de $next: una descarga (el Excel de la lista de
 * entregas) arma su contenido después, y tiene que seguir viendo solo lo de su sucursal.
 */
class PanelPorSucursal
{
    public function handle(Request $request, Closure $next): Response
    {
        Sucursales::enPanel(true);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        Sucursales::enPanel(false);
    }
}
