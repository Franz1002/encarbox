<?php

namespace App\Http\Controllers;

use App\Models\Casillero;
use App\Support\Permisos;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

/**
 * Las etiquetas de los casilleros, para pegarlas en el mueble: un PDF en hoja carta, con el código grande ("B4") y
 * líneas para recortar, para una impresora común (el papel térmico se borra con la luz y el calor). Una por cada
 * casillero y otro lugar, en el orden del mueble. La ruta está dentro del panel: la abre administradores y caja.
 */
class EtiquetasCasillerosController extends Controller
{
    public function __invoke(): Response
    {
        abort_unless(Permisos::puede(Permisos::CASILLEROS), 403);

        $casilleros = Casillero::query()
            ->orderByRaw("CASE WHEN tipo = 'casillero' THEN 0 ELSE 1 END")
            ->orderBy('fila')
            ->orderBy('columna')
            ->orderBy('orden')
            ->orderBy('codigo')
            ->pluck('codigo')
            ->all();

        return Pdf::loadView('pdf.etiquetas-casilleros', ['codigos' => $casilleros])
            ->setPaper('letter')
            // Solo las letras que usa: con las fuentes enteras pesaba casi 900 KB, mucho para abrirlo en el celular
            ->setOption('isFontSubsettingEnabled', true)
            ->stream('etiquetas-casilleros.pdf');
    }
}
