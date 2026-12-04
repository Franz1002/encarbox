<?php

namespace App\Http\Controllers;

use App\Models\Package;
use App\Models\WhatsappMensaje;
use App\Services\MarcarUbicacion;
use App\Services\Recojos;
use App\Services\UsoMapas;
use App\Support\Demo;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * La página donde el cliente marca en el mapa dónde recibir su paquete (App\Services\MarcarUbicacion), con el enlace
 * firmado que le llega por WhatsApp con «Marcar en el mapa»:
 *
 * - GET  /ubicacion/ENB-K3A7UV?expires=…&signature=…  el mapa, su GPS, el pin y la referencia
 * - POST la misma dirección                            lo guarda
 *
 * Sin la firma, o vencida, no muestra nada del paquete. No muestra datos del cliente: solo el número de paquete y, si
 * ya lo había marcado, su punto y su referencia (que escribió él).
 */
class UbicacionClienteController extends Controller
{
    public function mostrar(Request $request, string $codigo): Response
    {
        $paquete = $this->paquete($request, $codigo);

        if ($paquete === null) {
            return $this->vista('vencido', null, 403);
        }

        return $this->vista(MarcarUbicacion::sePuede($paquete) ? 'marcar' : 'cerrado', $paquete);
    }

    public function guardar(Request $request, string $codigo): RedirectResponse|Response
    {
        $paquete = $this->paquete($request, $codigo);

        if ($paquete === null) {
            return $this->vista('vencido', null, 403);
        }

        $lat = filter_var($request->input('lat'), FILTER_VALIDATE_FLOAT);
        $lng = filter_var($request->input('lng'), FILTER_VALIDATE_FLOAT);
        $referencia = trim((string) $request->input('referencia'));

        $errores = array_filter([
            'lugar' => $lat === false || $lng === false
                ? 'Marque en el mapa dónde quiere recibir su paquete.'
                : (! Recojos::enCochabamba((float) $lat, (float) $lng) ? 'Ese lugar queda fuera de Cochabamba: mueva el punto hasta su casa.' : null),
            'referencia' => mb_strlen($referencia) < 3
                ? 'Escriba una referencia del lugar (por ejemplo: casa de dos pisos, portón negro).'
                : null,
        ]);

        // Vuelve a la misma dirección, con la firma: así el formulario sigue sirviendo
        $volver = redirect()->to($request->getRequestUri());

        if ($errores !== []) {
            return $volver->withErrors($errores)->withInput();
        }

        // En la demo nada sale a Meta: lo que le llegaría por WhatsApp se muestra en la misma página, porque el
        // cliente no tiene la pantalla del panel donde la demo lo enseña (App\Support\Demo)
        $ultimoAntes = Demo::activo() ? (int) WhatsappMensaje::max('id') : 0;

        $resultado = MarcarUbicacion::guardar($paquete, (float) $lat, (float) $lng, $referencia);
        $whatsapp = MarcarUbicacion::confirmar($paquete->refresh(), $resultado);

        $volver = $volver->with('ubicacion_resultado', $resultado)->with('ubicacion_whatsapp', $whatsapp);

        if (Demo::activo()) {
            $volver->with('ubicacion_demo', WhatsappMensaje::query()
                ->where('id', '>', $ultimoAntes)
                ->where('direccion', 'saliente')
                ->orderBy('id')
                ->get(['payload'])
                ->map(fn (WhatsappMensaje $m): string => Demo::textoDelMensaje((array) $m->payload))
                ->all());
        }

        return $volver;
    }

    /** El paquete, solo con la firma buena y sin vencer. */
    private function paquete(Request $request, string $codigo): ?Package
    {
        if (! $request->hasValidRelativeSignature()) {
            return null;
        }

        return Package::query()->where('codigo', mb_strtoupper($codigo))->first();
    }

    private function vista(string $modo, ?Package $paquete, int $estado = 200): Response
    {
        // El mapa de Mapbox, más fácil de leer que el propio, si está en uso (con la clave, el interruptor de
        // «Uso de mapas» y sin pasar el corte del mes). Es una carga por cada vez que se abre: se cuenta aquí, al
        // dibujar la página, y no con un aviso desde el navegador, que una página pública no debe poder sumar
        $mapbox = $modo === 'marcar' ? UsoMapas::paraElCliente() : null;

        if ($mapbox !== null) {
            UsoMapas::sumar(UsoMapas::MAPBOX);
        }

        return response()->view('publico.ubicacion', [
            'mapbox' => $mapbox,
            'modo' => $modo,
            'paquete' => $paquete,
            'referencia' => $paquete ? MarcarUbicacion::referencia($paquete) : '',
            'punto' => $paquete && $paquete->domicilio_lat !== null && $paquete->domicilio_lng !== null
                ? ['lat' => (float) $paquete->domicilio_lat, 'lng' => (float) $paquete->domicilio_lng]
                : null,
        ], $estado)->withHeaders([
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
