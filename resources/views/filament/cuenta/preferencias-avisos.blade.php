{{-- "Qué avisos quieres", en "Mi cuenta" (App\Filament\Pages\Auth\MiCuenta, App\Support\PreferenciasAvisos): por grupos,
     la campana y el celular por separado, y si la campana suena. Cada casilla se guarda al tocarla. Estilos en
     public/css/avisos-celular.css --}}
@php
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
@endphp

@assets
    <link rel="stylesheet" href="{{ $v('css/avisos-celular.css') }}">
@endassets

<div class="eb-pa">
    <p class="eb-av__que">Elige qué te llega. Lo que apagues no te avisa, pero sigue a la vista en su pantalla. Se guarda al tocarlo.</p>

    <table class="eb-pa__tabla">
        <thead>
            <tr>
                <th scope="col"><span class="sr-only">Aviso</span></th>
                <th scope="col">Campana</th>
                @if ($celular)
                    <th scope="col">Celular</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @foreach ($grupos as $clave => $grupo)
                <tr wire:key="eb-pa-{{ $clave }}">
                    <th scope="row">
                        <span class="eb-pa__nombre">{{ $grupo['nombre'] }}</span>
                        <span class="eb-pa__que">{{ $grupo['que'] }}</span>
                    </th>
                    <td>
                        <input type="checkbox" class="eb-pa__casilla" wire:model.live="preferencias.campana.{{ $clave }}"
                               aria-label="{{ $grupo['nombre'] }} en la campana">
                    </td>
                    @if ($celular)
                        <td>
                            @if ($grupo['alCelular'])
                                <input type="checkbox" class="eb-pa__casilla" wire:model.live="preferencias.celular.{{ $clave }}"
                                       aria-label="{{ $grupo['nombre'] }} en el celular">
                            @else
                                <span class="eb-pa__no" title="Este aviso no va al celular">—</span>
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
        </tbody>
    </table>

    <label class="eb-pa__sonido">
        <input type="checkbox" class="eb-pa__casilla" wire:model.live="preferencias.sonido">
        <span>Sonido en la campana <span class="eb-pa__que">(sin sonido, lo nuevo igual sale flotando)</span></span>
    </label>

    @if ($celular)
        <p class="eb-av__ayuda">El celular avisa solo si activaste los avisos en ese equipo, en «Avisos en este celular».</p>
    @endif
</div>
