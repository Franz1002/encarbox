<?php

namespace App\Http\Controllers;

use App\Services\ProximaSucursal;
use App\Support\Demo;
use Illuminate\Http\Response;

/**
 * Lo que leen los buscadores (27 de noviembre, a pedido de Franz: «aparecer en Google»): el robots.txt, que les dice qué
 * no mirar, y el mapa del sitio, con las páginas que sí. Los arma el sistema (antes, robots.txt era un archivo fijo de
 * public/ que lo dejaba todo abierto): así el mapa lleva la dirección de verdad (encarbox.org o la de la laptop) y la
 * demo queda cerrada entera.
 */
class BuscadoresController extends Controller
{
    /**
     * Las páginas del sitio que van a Google: nombre de la ruta => su vista (de ella sale la fecha del último cambio).
     * El seguimiento de un paquete y la página de un vendedor no: son privados.
     */
    public const PAGINAS = [
        'inicio' => 'inicio',
        'servicios' => 'servicios',
        'vendedores' => 'vendedores',
        // Solo mientras esté por abrir (ProximaSucursal)
        'quillacollo' => 'proxima-sucursal',
        'como-funciona' => 'como-funciona',
        'tarifas' => 'tarifas',
        'como-llegar' => 'como-llegar',
        'seguimiento' => 'seguimiento',
        'terminos' => 'terminos',
        'privacidad' => 'privacidad',
    ];

    /**
     * Lo que no tiene que mirar: el panel, lo que usa el sistema por dentro, la página privada de cada vendedor (/v/…)
     * y la de cada paquete (/seguimiento/ENB-…: el formulario, /seguimiento, sí va).
     */
    public const PRIVADO = ['/admin', '/api/', '/webhook/', '/livewire/', '/v/', '/seguimiento/', '/ubicacion/', '/celular/', '/ticket/', '/mostrador', '/simulador'];

    public function robots(): Response
    {
        // La demo, cerrada entera: es para capacitar, con datos inventados (también lleva noindex en cada página)
        $lineas = Demo::activo()
            ? ['User-agent: *', 'Disallow: /']
            : ['User-agent: *', ...array_map(fn (string $ruta): string => 'Disallow: ' . $ruta, self::PRIVADO), '', 'Sitemap: ' . route('sitemap')];

        return response(implode("\n", $lineas) . "\n", 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    public function sitemap(): Response
    {
        abort_if(Demo::activo(), 404);

        $layout = $this->cambio('layout');
        $urls = '';

        foreach (self::PAGINAS as $ruta => $vista) {
            // Ya abrió: esa dirección lleva a «Para vendedores», y Google no quiere direcciones que llevan a otra
            if ($ruta === 'quillacollo' && ProximaSucursal::cual() === null) {
                continue;
            }

            // La página cambia también cuando cambia lo de todas (el título, el menú, el pie)
            $fecha = max($this->cambio($vista), $layout);
            $urls .= '  <url><loc>' . e(route($ruta)) . '</loc>'
                . ($fecha > 0 ? '<lastmod>' . date('Y-m-d', $fecha) . '</lastmod>' : '')
                . "</url>\n";
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
            . $urls
            . '</urlset>' . "\n";

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }

    /** Cuándo cambió la vista de una página (en el hosting, cuando la trajo la última actualización que la tocó). */
    private function cambio(string $vista): int
    {
        $archivo = resource_path("views/publico/{$vista}.blade.php");

        return is_file($archivo) ? (int) filemtime($archivo) : 0;
    }
}
