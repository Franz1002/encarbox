<?php

namespace App\Http\Controllers;

use App\Services\ProximaSucursal;
use App\Services\SolicitudesVendedor;
use App\Support\Telefono;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * encarbox.org/quillacollo (App\Services\ProximaSucursal): «muy pronto», y el formulario para que avisen a las tiendas de
 * allá cuando abra. Cuando la sucursal ya abrió, la dirección lleva a «Para vendedores»: el enlace puede haber quedado
 * en una publicación.
 */
class ProximaSucursalController extends Controller
{
    public function pagina(): View|RedirectResponse
    {
        $sucursal = ProximaSucursal::cual();

        return $sucursal === null
            ? redirect()->route('vendedores')
            : view('publico.proxima-sucursal', ['sucursal' => $sucursal]);
    }

    public function anotar(Request $request): RedirectResponse
    {
        $sucursal = ProximaSucursal::cual();

        if ($sucursal === null) {
            return redirect()->route('vendedores');
        }

        $volver = fn () => redirect()->to(route('quillacollo') . '#avisenme');

        // El campo que una persona no ve: si viene lleno es un robot. Se agradece igual y no se guarda nada
        if (filled($request->input('sitio_web'))) {
            return $volver()->with('espera_anotada', ['nombre' => '', 'telefono' => '']);
        }

        [$reglas, $mensajes] = SolicitudesVendedor::reglasDeEspera();
        $validador = Validator::make($request->all(), $reglas, $mensajes);

        if ($validador->fails()) {
            return $volver()->withErrors($validador, 'espera')->withInput($request->except('sitio_web'));
        }

        $solicitud = SolicitudesVendedor::anotarEnEspera($validador->validated(), $sucursal, $request->ip());

        if ($solicitud === null) {
            return $volver()
                ->withErrors(['general' => 'Ahora no podemos anotarte por aquí. Escríbenos por WhatsApp y te anotamos.'], 'espera')
                ->withInput($request->except('sitio_web'));
        }

        return $volver()->with('espera_anotada', [
            'nombre' => strtok(trim($solicitud->nombre), ' ') ?: '',
            'telefono' => Telefono::corto($solicitud->telefono),
        ]);
    }
}
