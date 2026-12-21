<?php

namespace App\Http\Controllers;

use App\Models\Package;
use App\Models\WhatsappMensaje;
use App\Services\CotizarDomicilio;
use App\Services\MarcarUbicacion;
use App\Support\DireccionAnterior;
use Illuminate\Http\JsonResponse;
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
 * Desde el 21 de diciembre, como Yango (App\Services\CotizarDomicilio): al mover el punto, la página pide el precio a
 * la misma dirección (accion=precio, responde JSON) y lo muestra con la ruta; «Confirmar» cobra solo y le manda el QR
 * por WhatsApp, y «Mejor lo recojo en la oficina» (accion=oficina) cancela el domicilio.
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

    public function guardar(Request $request, string $codigo): RedirectResponse|Response|JsonResponse
    {
        $paquete = $this->paquete($request, $codigo);
        $accion = (string) $request->input('accion');

        if ($paquete === null) {
            return $accion === 'precio' ? response()->json(['zona' => 'vencido'], 403) : $this->vista('vencido', null, 403);
        }

        // Vuelve a la misma dirección, con la firma: así el formulario sigue sirviendo
        $volver = redirect()->to($request->getRequestUri());

        // El precio de un lugar, mientras mueve el punto (no guarda nada)
        if ($accion === 'precio') {
            return $this->precio($request, $paquete);
        }

        // «Mejor lo recojo en la oficina»: no pide el lugar ni la referencia
        if ($accion === 'oficina') {
            return $volver->with('ubicacion_resultado', CotizarDomicilio::recogerEnOficina($paquete) ? 'oficina' : 'no_se_puede');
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

        if ($errores !== []) {
            return $volver->withErrors($errores)->withInput();
        }

        // En la demo nada sale a Meta: lo que le llegaría por WhatsApp se muestra en la misma página, porque el
        // cliente no tiene la pantalla del panel donde la demo lo enseña (App\Support\Demo)
        $ultimoAntes = Demo::activo() ? (int) WhatsappMensaje::max('id') : 0;

        // Cobra con el precio del sistema y le manda el QR (CotizarDomicilio). Solo si no hubo cobro (lo coordina el
        // personal), se le confirma el lugar por WhatsApp como antes
        $resultado = CotizarDomicilio::confirmar($paquete, (float) $lat, (float) $lng, $referencia);
        $whatsapp = $resultado === 'coordinar' ? MarcarUbicacion::confirmar($paquete->refresh(), 'pedido') : in_array($resultado, ['cobro_enviado'], true);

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

    /** El precio del lugar que marcó, con la ruta para dibujarla (JSON). Solo mientras se puede marcar. */
    private function precio(Request $request, Package $paquete): JsonResponse
    {
        $lat = filter_var($request->input('lat'), FILTER_VALIDATE_FLOAT);
        $lng = filter_var($request->input('lng'), FILTER_VALIDATE_FLOAT);

        if ($lat === false || $lng === false || ! MarcarUbicacion::sePuede($paquete)) {
            return response()->json(['zona' => 'cerrado'], 422);
        }

        return response()->json(CotizarDomicilio::cotizar($paquete, (float) $lat, (float) $lng))
            ->header('Cache-Control', 'no-store, private');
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

        $punto = $paquete && $paquete->domicilio_lat !== null && $paquete->domicilio_lng !== null
            ? ['lat' => (float) $paquete->domicilio_lat, 'lng' => (float) $paquete->domicilio_lng]
            : null;
        $referencia = $paquete ? MarcarUbicacion::referencia($paquete) : '';

        // Quien ya recibió un domicilio: el mapa abre en ese lugar, con su referencia (antes se le preguntaba «¿Es ahí
        // mismo?» por WhatsApp). Si es ahí, solo confirma
        if ($modo === 'marcar' && $punto === null && ($anterior = DireccionAnterior::de($paquete)) !== null) {
            $punto = ['lat' => (float) $anterior['lat'], 'lng' => (float) $anterior['lng']];
            $referencia = $referencia !== '' ? $referencia : (string) $anterior['referencia'];
        }

        return response()->view('publico.ubicacion', [
            'mapbox' => $mapbox,
            'modo' => $modo,
            'paquete' => $paquete,
            'referencia' => $referencia,
            'punto' => $punto,
        ], $estado)->withHeaders([
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }
}
