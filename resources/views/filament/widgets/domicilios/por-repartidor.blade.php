<x-filament-widgets::widget>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
        $bs = fn (float $monto) => \App\Services\CobroDomicilio::bs($monto);
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/reporte-domicilios.css') }}">
    @endassets

    <x-filament::section heading="Por repartidor" description="Quién entregó, quién marcó «No estaba» y quién recogió los paquetes de un vendedor. Cobrado: el domicilio de sus entregas, sin el almacenaje.">
        @if ($filas->isEmpty())
            <p class="rd-vacio">Sin domicilios ni recojos en este período.</p>
        @else
            <div class="rd-tabla-caja">
                <table class="rd-tabla">
                    <thead>
                        <tr>
                            <th scope="col">Repartidor</th>
                            <th scope="col">Entregas</th>
                            <th scope="col">No estaba</th>
                            <th scope="col">Recojos</th>
                            <th scope="col">Cobrado</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($filas as $fila)
                            <tr>
                                <th scope="row">{{ $fila['usuario'] }}</th>
                                <td @class(['rd-cero' => $fila['entregas'] === 0])>{{ $fila['entregas'] }}</td>
                                <td @class(['rd-cero' => $fila['no_estaba'] === 0])>{{ $fila['no_estaba'] }}</td>
                                <td @class(['rd-cero' => $fila['recojos'] === 0])>{{ $fila['recojos'] }}</td>
                                <td @class(['rd-cero' => $fila['entregas'] === 0])>{{ $bs($fila['cobrado']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    @if ($filas->count() > 1)
                        <tfoot>
                            <tr>
                                <th scope="row">Total</th>
                                <td>{{ $total['entregas'] }}</td>
                                <td>{{ $total['no_estaba'] }}</td>
                                <td>{{ $total['recojos'] }}</td>
                                <td>{{ $bs($total['cobrado']) }}</td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
