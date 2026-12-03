<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lleva https://www.encarbox.org/… a https://encarbox.org/… (3 de diciembre de 2026).
 *
 * El hosting sirve el sitio con www. y sin www., y así Google tenía dos direcciones para la misma página
 * (Search Console: «Duplicada: Google ha elegido una versión canónica diferente a la del usuario»).
 * Las de http:// ya llevaban a la buena; faltaban las de https://www.
 *
 * Solo GET y HEAD: un formulario o un pedido de un programa (la impresora de la oficina, Meta) que llegara
 * por www. perdería lo que manda al seguir una redirección. Esos siguen igual que antes.
 * La dirección buena es la de APP_URL: si APP_URL empieza con www., o el pedido viene de otro nombre
 * (demo.encarbox.org, la laptop), no hace nada.
 */
class SinWww
{
    public function handle(Request $request, Closure $next): Response
    {
        $buena = parse_url((string) config('app.url'));
        $hostBueno = strtolower($buena['host'] ?? '');
        $host = strtolower($request->getHost());

        if ($hostBueno !== ''
            && ! str_starts_with($hostBueno, 'www.')
            && $host === 'www.' . $hostBueno
            && $request->isMethodCacheable()
        ) {
            $esquema = $buena['scheme'] ?? $request->getScheme();
            $puerto = isset($buena['port']) ? ':' . $buena['port'] : '';

            // 301: para siempre, y así Google pasa lo que tenía de la de www. a la buena
            return redirect()->away($esquema . '://' . $hostBueno . $puerto . $request->getRequestUri(), 301);
        }

        return $next($request);
    }
}
