<?php

namespace App\Http\Controllers;

use App\Services\SolicitudesVendedor;
use App\Support\Telefono;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * «Quiero ser vendedor», en encarbox.org/vendedores (App\Services\SolicitudesVendedor). Guarda la solicitud y vuelve a
 * la misma página con el agradecimiento. La ruta deja 5 por hora desde una misma conexión, y un campo escondido que una
 * persona no ve (sitio_web) separa a los robots: si viene lleno, se agradece igual y no se guarda nada.
 */
class SolicitudVendedorController extends Controller
{
    public function guardar(Request $request): RedirectResponse
    {
        $volver = fn () => redirect()->to(route('vendedores') . '#quiero-ser-vendedor');

        if (filled($request->input('sitio_web'))) {
            return $volver()->with('solicitud_enviada', ['nombre' => '', 'telefono' => '']);
        }

        [$reglas, $mensajes] = SolicitudesVendedor::reglas();
        $validador = Validator::make($request->all(), $reglas, $mensajes);

        if ($validador->fails()) {
            return $volver()->withErrors($validador, 'solicitud')->withInput($request->except('sitio_web'));
        }

        $solicitud = SolicitudesVendedor::recibir($validador->validated(), $request->ip());

        if ($solicitud === null) {
            return $volver()
                ->withErrors(['general' => 'Ahora no podemos recibir más solicitudes por aquí. Escríbenos por WhatsApp y te atendemos.'], 'solicitud')
                ->withInput($request->except('sitio_web'));
        }

        return $volver()->with('solicitud_enviada', [
            'nombre' => strtok(trim($solicitud->nombre), ' ') ?: '',
            'telefono' => Telefono::corto($solicitud->telefono),
        ]);
    }
}
