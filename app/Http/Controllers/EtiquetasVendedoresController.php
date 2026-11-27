<?php

namespace App\Http\Controllers;

use App\Support\Permisos;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Las etiquetas en blanco para regalarles a los vendedores (27 de noviembre, a pedido de Franz): las llenan con
 * lapicero (para quién es, su celular y qué es), las pegan en sus paquetes en su casa y la oficina solo pasa a
 * recogerlos. Un PDF de una hoja adhesiva entera, carta, oficio o A4 (?papel=), con etiquetas de 60 × 30 mm, para la
 * impresora de tinta de la oficina, que se recorta por las líneas. No lleva datos de nadie.
 *
 * Una sola hoja, porque todas son iguales: cuántas se imprimen se elige en «Copias», en la ventana de imprimir. Y le
 * pide al visor que la imprima en tamaño real (PrintScaling None): achicada para entrar en la hoja, cada etiqueta
 * saldría más chica que 6 × 3 cm. Lo abren quienes ven Vendedores (App\Filament\Pages\EtiquetasVendedores).
 */
class EtiquetasVendedoresController extends Controller
{
    /**
     * Las hojas que compran en la oficina (Franz, 27 de noviembre: oficio o A4; carta por si acaso), en ese orden, en
     * mm, y cuántas filas de 30 mm entran dejando al menos 3 mm en cada borde, que la impresora no imprime. Siempre 3
     * columnas de 60 mm. Oficio es el de Bolivia, 8,5 × 13 pulgadas (dompdf no lo trae: va en puntos).
     */
    public const PAPELES = [
        'oficio' => ['nombre' => 'Oficio', 'ancho' => 215.9, 'alto' => 330.2, 'filas' => 10, 'dompdf' => [0, 0, 612, 936]],
        'a4' => ['nombre' => 'A4', 'ancho' => 210, 'alto' => 297, 'filas' => 9, 'dompdf' => 'a4'],
        'carta' => ['nombre' => 'Carta', 'ancho' => 215.9, 'alto' => 279.4, 'filas' => 9, 'dompdf' => 'letter'],
    ];

    public const COLUMNAS = 3;

    public function __invoke(Request $request): Response
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        $clave = (string) $request->query('papel', array_key_first(self::PAPELES));
        abort_unless(array_key_exists($clave, self::PAPELES), 404);
        $papel = self::PAPELES[$clave];

        // El cubo desde el archivo (dompdf lo lee de la carpeta del sistema): uno solo para toda la hoja
        $archivo = public_path('img/pwa/icono-192.png');

        $pdf = app('dompdf.wrapper')
            ->setPaper($papel['dompdf'])
            // Solo las letras que usa: más liviano para abrirlo en el celular
            ->setOption('isFontSubsettingEnabled', true)
            ->loadView('pdf.etiquetas-vendedores', [
                'papel' => $papel,
                'icono' => is_file($archivo) ? $archivo : null,
            ]);

        $pdf->render();
        $pdf->getDomPDF()->getCanvas()->get_cpdf()->setPreferences('PrintScaling', 'None');

        return $pdf->stream("etiquetas-vendedores-{$clave}.pdf");
    }

    /** Cuántas etiquetas salen en una hoja de ese papel. */
    public static function cuantas(string $clave): int
    {
        return self::PAPELES[$clave]['filas'] * self::COLUMNAS;
    }
}
