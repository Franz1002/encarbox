<x-filament-panels::page>
    @php $v = fn (string $f): string => asset($f) . '?v=' . filemtime(public_path($f)); @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('vendor/leaflet/leaflet.css') }}">
        <link rel="stylesheet" href="{{ $v('css/mapa-encarbox.css') }}">
        <link rel="stylesheet" href="{{ $v('css/ubicacion.css') }}">
        <link rel="stylesheet" href="{{ $v('css/enviar-domicilio.css') }}">
    @endassets

    @if ($paquete)
        @php
            // Armado aquí y no dentro de @json: esa instrucción parte lo que recibe por las comas
            $datos = [
                'url' => $urlCotizar,
                'paquete' => $paquete->id,
                'token' => csrf_token(),
                'oficina' => $oficina,
                'guiones' => [$v('vendor/leaflet/leaflet.js'), $v('js/mapa-encarbox.js')],
            ];
        @endphp
        <script type="application/json" id="envdom-datos">@json($datos)</script>
        <script src="{{ $v('js/enviar-domicilio.js') }}" defer></script>

        <div class="envdom">
            <div class="envdom__cliente">
                <strong>{{ $paquete->destinatario_nombre }}</strong>
                <span>{{ $paquete->codigo }} · {{ $paquete->descripcion }} · {{ $paquete->destinatario_telefono }}</span>
            </div>

            <div class="envdom__mapa" wire:ignore>
                <div class="ubi-mapa"><div class="ubi-mapa__marco">
                    <div class="ubi-mapa__lienzo" data-env-mapa role="application" aria-label="Mapa para marcar dónde entregar"></div>
                    <button type="button" class="boton ubi-gps envdom__gps" data-env-gps>Usar mi ubicación</button>
                </div></div>
                <div class="envdom__enlace">
                    <input type="text" data-env-enlace inputmode="url" autocomplete="off" placeholder="Pega aquí el enlace de Google Maps que te mandó">
                    <button type="button" class="envdom__usar" data-env-pegar>Usar enlace</button>
                </div>
                <p class="envdom__ayuda" data-env-ayuda aria-live="polite">Toca el mapa donde hay que entregar, o pega el enlace de Google Maps que te mandó.</p>
            </div>

            <div class="envdom__precio" data-env-precio hidden aria-live="polite">
                <span class="envdom__precio-rotulo" data-env-rotulo>Precio sugerido</span>
                <strong class="envdom__precio-total" data-env-total>…</strong>
                <span class="envdom__precio-detalle" data-env-detalle></span>
            </div>

            {{-- La ubicación, para Livewire (la pone el mapa) --}}
            <input type="hidden" wire:model="lat" data-env-lat>
            <input type="hidden" wire:model="lng" data-env-lng>

            <label class="envdom__campo">
                <span>Referencia (opcional)</span>
                <textarea wire:model="referencia" rows="2" maxlength="200" placeholder="Ej.: casa azul, portón negro, timbre de arriba"></textarea>
            </label>

            <label class="envdom__campo envdom__monto">
                <span>Costo del domicilio (sin el almacenaje)</span>
                <span class="envdom__bs"><span class="envdom__bs-sign">Bs</span><input type="number" min="0" step="0.5" wire:model="monto" data-env-monto></span>
                <small class="envdom__mini">El sistema lo sugiere por la distancia por calle; puedes cambiarlo. El almacenaje se suma aparte, solo.</small>
            </label>

            <div class="envdom__botones">
                <button type="button" class="envdom__boton envdom__boton--primario" wire:click="mandarQr" wire:loading.attr="disabled" wire:target="mandarQr,pagarEnLaPuerta">
                    Armar y mandarle el QR
                </button>
                <button type="button" class="envdom__boton" wire:click="pagarEnLaPuerta" wire:loading.attr="disabled" wire:target="mandarQr,pagarEnLaPuerta">
                    Armar para pagar en la puerta
                </button>
            </div>
            <p class="envdom__nota2">
                <strong>QR:</strong> se lo mandamos por WhatsApp y paga por adelantado.
                <strong>En la puerta:</strong> queda listo para asignarle repartidor y cobrar al entregar, en efectivo o con QR.
                Después lo ves en el <strong>Mapa de domicilios</strong>.
            </p>
        </div>
    @endif
</x-filament-panels::page>
