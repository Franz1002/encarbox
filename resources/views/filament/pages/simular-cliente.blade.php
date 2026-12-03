{{-- La demo: hacer de cliente (App\Filament\Pages\SimularCliente). Lo que se toca aquí llega como llegaría de WhatsApp --}}
<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">1. Elige el paquete</x-slot>
        <x-slot name="description">Haces de su destinatario: lo que toques aquí le llega al sistema como si lo hiciera desde su WhatsApp.</x-slot>

        @if ($paquetes->isEmpty())
            <p class="eb-sc-nota">No hay paquetes esperando. Registra uno en Paquetes → Registrar: el aviso de WhatsApp le llega a su destinatario (en la demo, se muestra en la pantalla).</p>
        @else
            <label class="eb-sc-etiqueta" for="eb-sc-paquete">Paquete</label>
            <select id="eb-sc-paquete" class="eb-sc-select" wire:model.live="paquete">
                @foreach ($paquetes as $id => $texto)
                    <option value="{{ $id }}">{{ $texto }}</option>
                @endforeach
            </select>

            @if ($elegido)
                <div class="eb-sc-estado">
                    <p><strong>{{ $elegido['nombre'] }}</strong> · celular {{ $elegido['celular'] }} · {{ $elegido['estado'] }}</p>
                    <p class="eb-sc-siguiente">Lo que sigue: {{ $elegido['siguiente'] }}</p>
                    <a class="eb-sc-enlace" href="{{ \App\Filament\Pages\Conversaciones::getUrl(['tel' => $elegido['telefono']]) }}">Ver su conversación</a>
                </div>
            @endif
        @endif
    </x-filament::section>

    @if ($elegido)
        <x-filament::section>
            <x-slot name="heading">2. Los botones del aviso</x-slot>
            <x-slot name="description">El aviso del paquete le llega con estos botones.</x-slot>
            <div class="eb-sc-botones">
                <x-filament::button wire:click="tocar('DOMICILIO')" icon="heroicon-o-truck">Quiero domicilio</x-filament::button>
                <x-filament::button wire:click="tocar('OFICINA')" color="gray" icon="heroicon-o-building-storefront">Retiro en oficina</x-filament::button>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">3. Pedir la entrega a domicilio</x-slot>
            <x-slot name="description">Después de «Quiero domicilio», el sistema le pide su ubicación y una referencia. Si ya se le llevó otro paquete, antes le pregunta si es en la misma dirección.</x-slot>
            <div class="eb-sc-botones">
                <x-filament::button wire:click="tocar('MISMA')" color="gray">Sí, ahí mismo</x-filament::button>
                <x-filament::button wire:click="tocar('OTRA')" color="gray">Otra dirección</x-filament::button>
                <x-filament::button wire:click="ubicacion" color="gray" icon="heroicon-o-map-pin">Mandar su ubicación</x-filament::button>
            </div>
            <label class="eb-sc-etiqueta" for="eb-sc-referencia">Su referencia</label>
            <div class="eb-sc-fila">
                <input id="eb-sc-referencia" class="eb-sc-input" type="text" maxlength="300" wire:model="referencia">
                <x-filament::button wire:click="escribirReferencia" color="gray">Enviar</x-filament::button>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">4. Pagar</x-slot>
            <x-slot name="description">Cuando el personal le envía el cobro (en el Mapa de domicilios), el cliente responde con la foto de su comprobante.</x-slot>
            <div class="eb-sc-botones">
                <x-filament::button wire:click="comprobante" color="gray" icon="heroicon-o-photo">Mandar el comprobante</x-filament::button>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">5. Si ya pagó y prefiere recogerlo</x-slot>
            <x-slot name="description">Con el domicilio pagado, «Retiro en oficina» le pregunta si de verdad lo recoge. Estas son sus respuestas.</x-slot>
            <div class="eb-sc-botones">
                <x-filament::button wire:click="tocar('RECOJO')" color="gray">Sí, lo recojo</x-filament::button>
                <x-filament::button wire:click="tocar('LLEVAR')" color="gray">No, tráiganmelo</x-filament::button>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">6. Escribir un mensaje</x-slot>
            <x-slot name="description">Llega a Conversaciones y a la campana, y el sistema le contesta solo una vez por día.</x-slot>
            <div class="eb-sc-fila">
                <input class="eb-sc-input" type="text" maxlength="500" wire:model="mensaje" aria-label="Mensaje del cliente">
                <x-filament::button wire:click="escribirMensaje" color="gray">Enviar</x-filament::button>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
