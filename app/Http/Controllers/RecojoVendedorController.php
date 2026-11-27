<?php

namespace App\Http\Controllers;

use App\Models\Vendedor;
use App\Services\PedirRecojo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * «Pedir recojo» desde la página del vendedor (encarbox.org/v/…/recojo, App\Services\PedirRecojo). El enlace es la
 * llave, como en su página: sin él, nada. Son formularios comunes, sin JavaScript (el guion de la página solo pone la
 * ubicación del GPS): la página vuelve con lo que pasó, en la sección del recojo.
 */
class RecojoVendedorController extends Controller
{
    private const CAMPOS = ['fecha', 'franja', 'paquetes', 'lat', 'lng', 'enlace_mapa', 'direccion', 'nota'];

    /** Lo pide, o cambia el que pidió si todavía nadie va. */
    public function pedir(Request $request, string $enlace): RedirectResponse
    {
        $vendedor = $this->vendedor($enlace);
        [$recojo, $errores, $nuevo] = PedirRecojo::pedir($vendedor, $request->only(self::CAMPOS));

        if ($recojo === null) {
            return $this->volver($vendedor, null)->withErrors($errores, 'recojo')->withInput($request->only(self::CAMPOS));
        }

        $franja = PedirRecojo::franja($recojo->franja);

        return $this->volver($vendedor, ($nuevo ? 'Listo, pidió su recojo para el ' : 'Listo, su recojo ahora es para el ')
            . PedirRecojo::dia($recojo) . ($franja ? ', ' . $franja : '') . '. Le escribiremos por WhatsApp para confirmarlo.');
    }

    /** Lo cancela, si todavía nadie va. */
    public function cancelar(string $enlace): RedirectResponse
    {
        $vendedor = $this->vendedor($enlace);
        $error = PedirRecojo::cancelar($vendedor);

        return $error !== null
            ? $this->volver($vendedor, null)->withErrors(['general' => $error], 'recojo')
            : $this->volver($vendedor, 'Listo, canceló su recojo. Si lo necesita, puede pedirlo de nuevo cuando quiera.');
    }

    private function vendedor(string $enlace): Vendedor
    {
        return Vendedor::query()->where('enlace', $enlace)->firstOr(fn () => abort(404, 'Este enlace no funciona.'));
    }

    private function volver(Vendedor $vendedor, ?string $aviso): RedirectResponse
    {
        $respuesta = redirect()->to($vendedor->url() . '#recojo');

        return $aviso !== null ? $respuesta->with('recojo_aviso', $aviso) : $respuesta;
    }
}
