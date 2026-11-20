<x-filament-widgets::widget>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/reporte-domicilios.css') }}">
    @endassets

    <x-filament::section heading="Por distancia" description="Por calle desde la oficina (estimada si todavía no se calculó), con los tramos de Zonas y precios.">
        @if ($total === 0)
            <p class="rd-vacio">Sin domicilios entregados en este período.</p>
        @else
            <div class="rd-tabla-caja">
                <table class="rd-tabla">
                    <thead>
                        <tr>
                            <th scope="col">Distancia</th>
                            <th scope="col">Entregas</th>
                            <th scope="col">Cobrado</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($filas as $fila)
                            <tr>
                                <th scope="row">
                                    {{ $fila['tramo'] }}
                                    {{-- Su parte del total: así se ve de un vistazo de dónde piden más --}}
                                    <span class="rd-barra" aria-hidden="true"><span style="width: {{ $fila['parte'] }}%"></span></span>
                                </th>
                                <td @class(['rd-cero' => $fila['entregas'] === 0])>{{ $fila['entregas'] }}</td>
                                <td @class(['rd-cero' => $fila['entregas'] === 0])>{{ \App\Services\CobroDomicilio::bs($fila['cobrado']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
