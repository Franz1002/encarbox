{{-- Lo que tiene un casillero (la ventana que se abre al tocarlo, en App\Filament\Pages\Casilleros): cómo está, quién
     lo marcó lleno, sus paquetes con "Cambiar casillero" y "Está lleno" o "Tiene lugar". Sin celulares: para buscar
     un paquete basta el número del talón y el nombre. Ojo: en los atributos de un componente (<x-filament::button>)
     Blade no entiende @js, que quedaría escrito tal cual y rompería el clic: ahí va {{ Js::from(…) }} --}}
<div class="cs-detalle">
    @if ($casillero === null)
        <p>Ese casillero ya no está.</p>
    @else
        <p class="cs-detalle__estado">
            @if ($esCasillero)
                {{ $casillero['usados'] }} de {{ $casillero['capacidad'] }} lugares ocupados · <strong>{{ $palabra }}</strong>
            @else
                {{ count($paquetes) === 1 ? '1 paquete' : count($paquetes) . ' paquetes' }} · sin límite de lugares
            @endif
        </p>

        @if ($marcado)
            <p class="cs-detalle__marca">{{ $marcado }}</p>
        @endif

        @if (! $casillero['activo'])
            <p class="cs-detalle__marca">Está apartado («No usar»): el registro no lo ofrece.</p>
        @endif

        @if ($paquetes === [])
            <p class="cs-ayuda">Está vacío.</p>
        @else
            <ul class="cs-detalle__lista">
                @foreach ($paquetes as $p)
                    <li class="cs-detalle__paquete">
                        <span>
                            <span class="cs-talon">{{ $p['talon'] }}</span>
                            {{ $p['nombre'] }} · {{ $p['porLlegar'] ? 'por llegar de otra sucursal' : match ($p['dias']) { 0 => 'llegó hoy', 1 => '1 día', default => $p['dias'] . ' días' } }} · ocupa {{ $p['ocupa'] }}
                            @if ($p['enRuta'])
                                · <em>en ruta con {{ $p['enRuta'] }}</em>
                            @endif
                        </span>
                        @if ($puede && ! $p['porLlegar'])
                            <x-filament::link tag="button" size="sm" wire:click="replaceMountedAction('cambiarCasillero', { paquete: {{ (int) $p['id'] }} })">
                                Cambiar casillero
                            </x-filament::link>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($puede && $esCasillero)
            <div class="cs-detalle__botones">
                @if ($casillero['marcado'])
                    <x-filament::button color="gray" icon="heroicon-m-lock-open" wire:click="tieneLugar({{ \Illuminate\Support\Js::from($casillero['codigo']) }})">
                        Tiene lugar
                    </x-filament::button>
                @elseif ($casillero['activo'])
                    <x-filament::button color="gray" icon="heroicon-m-no-symbol" wire:click="marcarLleno({{ \Illuminate\Support\Js::from($casillero['codigo']) }})">
                        Está lleno
                    </x-filament::button>
                @endif
            </div>
        @endif
    @endif
</div>
