<x-filament-widgets::widget>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/visitas-sitio.css') }}">
    @endassets

    <x-filament::section heading="Páginas más vistas" description="Cuántas veces se vio cada página, también al andar dentro del sitio. El seguimiento de un paquete y la página de un vendedor son los enlaces que les mandamos.">
        @if ($filas->isEmpty())
            <p class="vs-vacio">Sin visitas en este período.</p>
        @else
            <div class="vs-tabla-caja">
                <table class="vs-tabla">
                    <thead>
                        <tr>
                            <th scope="col">Página</th>
                            <th scope="col">Personas</th>
                            <th scope="col">Vistas</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($filas as $fila)
                            <tr>
                                <th scope="row">
                                    {{ $fila['etiqueta'] }}
                                    <span class="vs-barra" aria-hidden="true"><span style="width: {{ round($fila['parte'] * 100, 1) }}%"></span></span>
                                </th>
                                <td>{{ $fila['personas'] }}</td>
                                <td>{{ $fila['vistas'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
