<x-filament-widgets::widget>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/visitas-sitio.css') }}">
    @endassets

    <x-filament::section heading="De dónde vienen" description="Por dónde llegó cada visita. «Directo»: escribieron la dirección, la tenían guardada, un QR o un enlace de una app que no lo dice.">
        @if ($total === 0)
            <p class="vs-vacio">Sin visitas en este período.</p>
        @else
            <div class="vs-tabla-caja">
                <table class="vs-tabla">
                    <thead>
                        <tr>
                            <th scope="col">Desde</th>
                            <th scope="col">Personas</th>
                            <th scope="col">Visitas</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($filas as $fila)
                            <tr>
                                <th scope="row">
                                    {{ $fila['etiqueta'] }}
                                    {{-- Llegaron con la marca de un anuncio de TikTok o de Google, o con utm_medium=anuncio en el enlace --}}
                                    @if ($fila['anuncio'] > 0)
                                        <span class="vs-nota">{{ $fila['anuncio'] === $fila['visitas'] ? 'Todas por un anuncio' : $fila['anuncio'] . ' por un anuncio' }}</span>
                                    @endif
                                    @if ($fila['origen'] === 'otro' && $otros->isNotEmpty())
                                        <span class="vs-nota">{{ $otros->map(fn (array $otro): string => $otro['sitio'] . ' (' . $otro['visitas'] . ')')->join(' · ') }}</span>
                                    @endif
                                    {{-- Su parte del total: así se ve de un vistazo de dónde llega más gente --}}
                                    <span class="vs-barra" aria-hidden="true"><span style="width: {{ round($fila['parte'] * 100, 1) }}%"></span></span>
                                </th>
                                <td>{{ $fila['personas'] }}</td>
                                <td>
                                    {{ $fila['visitas'] }}
                                    <span class="vs-parte">{{ round($fila['parte'] * 100) }}%</span>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
