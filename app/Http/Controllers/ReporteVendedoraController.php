<?php

namespace App\Http\Controllers;

use App\Exports\ReporteVendedoraExport;
use App\Models\Acceso;
use App\Models\Vendedor;
use App\Services\EnlaceVendedor;
use App\Services\ReporteVendedora;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

/**
 * El reporte de un mes de una vendedora, para descargar desde «Mi mes»: /v/…/reporte/2026-12.pdf y .xlsx
 * (App\Services\ReporteVendedora). Como toda su página, el enlace es la llave.
 */
class ReporteVendedoraController extends Controller
{
    public function descargar(string $enlace, string $mes, string $tipo): Response
    {
        $vendedor = Vendedor::query()->where('enlace', $enlace)->first();

        if ($vendedor === null) {
            if (! auth()->check()) {
                Acceso::anotar('vendedor_fallido');
            }

            abort(404);
        }

        // Solo los meses que puede elegir en su página
        $elegido = EnlaceVendedor::mesElegido($vendedor, $mes) ?? abort(404);
        $reporte = ReporteVendedora::de($vendedor, $elegido);
        $archivo = ReporteVendedora::archivo($vendedor, $elegido) . '.' . $tipo;

        $respuesta = $tipo === 'pdf'
            ? app('dompdf.wrapper')->setPaper('letter')
                // Solo las letras que usa: sin esto pesa casi 1 MB, y se baja con los datos del celular
                ->setOption('isFontSubsettingEnabled', true)
                ->loadView('pdf.reporte-vendedora', ['vendedor' => $vendedor, 'r' => $reporte])->download($archivo)
            : Excel::download(new ReporteVendedoraExport($vendedor, $reporte), $archivo);

        $respuesta->headers->set('Cache-Control', 'no-store, private');
        $respuesta->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $respuesta;
    }
}
