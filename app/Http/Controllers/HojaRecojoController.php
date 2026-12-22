<?php

namespace App\Http\Controllers;

use App\Support\Permisos;
use Illuminate\Http\Response;

/**
 * La hoja de recojo en blanco (22 de diciembre, a pedido de Franz), para llenarla con lapicero cuando se pasa a recoger los
 * paquetes de una vendedora: su nombre, el total que se recoge y las firmas. Una hoja carta acostada que se parte en dos
 * mitades iguales: el original queda en la oficina y la copia, con la vendedora, como constancia. Franz la eligió simple y
 * toda en blanco: no lleva datos de nadie. Cuántas se imprimen se elige en «Copias».
 */
class HojaRecojoController extends Controller
{
    /** Carta acostada, en mm. */
    public const ANCHO = 279.4;

    public const ALTO = 215.9;

    public function __invoke(): Response
    {
        abort_unless(Permisos::puede(Permisos::REGISTRAR), 403);

        return app('dompdf.wrapper')
            ->setPaper('letter', 'landscape')
            // Solo las letras que usa: más liviano para abrirlo en el celular
            ->setOption('isFontSubsettingEnabled', true)
            ->loadView('pdf.hoja-recojo', self::datos())
            ->stream('hoja-de-recojo.pdf');
    }

    /** @return array{icono: ?string, direccion: string, consultas: string} */
    public static function datos(): array
    {
        $archivo = public_path('img/pwa/icono-192.png');

        return [
            'icono' => is_file($archivo) ? $archivo : null,
            'direccion' => (string) config('encarbox.sitio.direccion'),
            'consultas' => implode(' · ', array_map(strval(...), (array) config('encarbox.sitio.telefonos', []))),
        ];
    }
}
