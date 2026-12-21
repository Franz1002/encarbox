{{-- Una lista de Traslados: cada paquete con lo que esta persona puede hacer (App\Filament\Pages\Traslados::filas) --}}
@if ($filas !== [])
    <ul class="inv-lista">
        @foreach ($filas as $fila)
            <li class="inv-item" wire:key="traslado-{{ $fila['id'] }}">
                <div class="inv-item__texto">
                    <p class="inv-item__titulo">{{ $fila['titulo'] }}</p>
                    <p class="inv-item__detalle">{{ $fila['detalle'] }}</p>
                    @if ($fila['recibir'] || $fila['quedarse'])
                        <div class="inv-item__botones">
                            @if ($fila['recibir'])
                                <x-filament::button size="sm" wire:click="recibir({{ $fila['id'] }})">Recibir</x-filament::button>
                            @endif
                            @if ($fila['quedarse'])
                                <x-filament::button size="sm" color="gray" wire:click="mountAction('quedarse', { paquete: {{ $fila['id'] }} })">Ya no viaja</x-filament::button>
                            @endif
                        </div>
                    @endif
                </div>
            </li>
        @endforeach
    </ul>
@endif
