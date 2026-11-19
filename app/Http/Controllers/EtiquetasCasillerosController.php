<?php

namespace App\Http\Controllers;

use App\Models\Casillero;
use App\Services\Casilleros;
use App\Support\Permisos;
use Illuminate\Http\Response;

/**
 * Las etiquetas de los casilleros, para pegarlas en el mueble: un PDF en hoja carta, con el código grande ("B4") y
 * líneas para recortar, para una impresora común (el papel térmico se borra con la luz y el calor). Una por cada
 * casillero y otro lugar, en el orden del mueble. La ruta está dentro del panel: la abren administradores y caja.
 *
 * Antes de armar el mueble salen las del mueble de fábrica (Casilleros::forma(): A a G, 13 columnas, PISO y MESA):
 * se pegan primero y se arma después, porque armar enciende el casillero automático.
 */
class EtiquetasCasillerosController extends Controller
{
    /** El ancho de la letra grande, en puntos: una etiqueta mide unos 174 (un tercio de la hoja, sin márgenes). */
    private const ANCHO = 150.0;

    public function __invoke(): Response
    {
        abort_unless(Permisos::puede(Permisos::CASILLEROS), 403);

        $codigos = Casilleros::armados()
            ? Casillero::query()
                ->orderByRaw("CASE WHEN tipo = 'casillero' THEN 0 ELSE 1 END")
                ->orderBy('fila')
                ->orderBy('columna')
                ->orderBy('orden')
                ->orderBy('codigo')
                ->pluck('codigo')
                ->all()
            : Casilleros::codigos(Casilleros::forma());

        $pdf = app('dompdf.wrapper')
            ->setPaper('letter')
            // Solo las letras que usa: con las fuentes enteras pesaba casi 900 KB, mucho para abrirlo en el celular
            ->setOption('isFontSubsettingEnabled', true);

        // El tamaño de cada código, medido: "A1" va grande y "MOSTRADORES" más chico, sin salirse ni ensanchar su columna
        $metricas = $pdf->getDomPDF()->getFontMetrics();
        $fuente = $metricas->getFont('DejaVu Sans', 'bold');
        $tamanos = [];

        foreach ($codigos as $codigo) {
            $tamano = 58;

            while ($tamano > 12 && $fuente !== null && $metricas->getTextWidth($codigo, $fuente, $tamano, 0, 1) > self::ANCHO) {
                $tamano -= 2;
            }

            $tamanos[$codigo] = $tamano;
        }

        return $pdf->loadView('pdf.etiquetas-casilleros', ['codigos' => $codigos, 'tamanos' => $tamanos])
            ->stream('etiquetas-casilleros.pdf');
    }
}
