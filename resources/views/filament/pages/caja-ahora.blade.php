<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
        $bs = fn (float $monto): string => \App\Services\CajaAhora::bs($monto);
        $movimientos = fn (int $n): string => $n === 1 ? '1 movimiento' : $n . ' movimientos';
        $faltaCambio = $caja !== null && $caja['cambio'] === null;
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/caja-ahora.css') }}">
    @endassets

    {{-- «Caja ahora» (App\Filament\Pages\CajaAhora, con la cuenta de App\Services\CajaAhora): el efectivo, el QR y el
         cambio, y lo que tendría que haber en la caja. Se pone al día sola cada minuto (wire:poll: no cuenta como uso
         de la sesión). --}}
    {{-- Mirando «Todas», con más de una sucursal (V4, parte 4c): cada sucursal tiene su caja, se elige una arriba --}}
    @if ($caja === null)
        <div class="eb-caja">
            <p class="eb-caja__desde">Cada sucursal tiene su propia caja. Elige arriba, al lado del buscador, la sucursal que quieres ver.</p>
        </div>
    @else
    <div class="eb-caja" wire:poll.60s>
        @if ($sucursal)
            <p class="eb-caja__desde"><strong>Caja de {{ $sucursal }}.</strong></p>
        @endif
        <p class="eb-caja__desde">
            {{ $caja['desde'] }}
            <span class="eb-caja__hora">Actualizado a las {{ $actualizado }}.</span>
        </p>

        <div class="eb-caja__partes">
            <section class="eb-caja__parte">
                <h2 class="eb-caja__titulo">Efectivo</h2>
                <p class="eb-caja__monto">{{ $bs($caja['efectivo']) }}</p>
                <p class="eb-caja__detalle">Lo cobrado en efectivo.</p>
            </section>

            <section class="eb-caja__parte">
                <h2 class="eb-caja__titulo">QR</h2>
                <p class="eb-caja__monto">{{ $bs($caja['qr']) }}</p>
                <p class="eb-caja__detalle">Tendría que estar en la cuenta, no en la caja.</p>
            </section>

            <section @class(['eb-caja__parte', 'eb-caja__parte--falta' => $faltaCambio])>
                <h2 class="eb-caja__titulo">Cambio</h2>
                <p class="eb-caja__monto">{{ $faltaCambio ? '—' : $bs($caja['cambio']) }}</p>
                <p class="eb-caja__detalle">
                    {{ $caja['cambio_de'] }}
                    @if ($faltaCambio && $puedeAnotar)
                        <button type="button" class="eb-caja__anotar" wire:click="mountAction('anotarCambio')">Anotar el cambio</button>
                    @elseif ($faltaCambio)
                        Lo anota un administrador.
                    @endif
                </p>
            </section>
        </div>

        {{-- Los gastos y retiros en efectivo desde el último cierre (V4, parte 4c): ya están restados de lo de abajo --}}
        @if ($caja['salidas'] > 0)
            <section class="eb-caja__parte">
                <h2 class="eb-caja__titulo">Salidas</h2>
                <p class="eb-caja__monto">−{{ $bs($caja['salidas']) }}</p>
                <p class="eb-caja__detalle">Gastos y retiros en efectivo. Ya están restados.</p>
            </section>
        @endif

        <section class="eb-caja__total">
            <div class="eb-caja__total-texto">
                <h2 class="eb-caja__total-titulo">En la caja tendría que haber</h2>
                <p class="eb-caja__detalle">
                    @if ($faltaCambio)
                        Es solo el efectivo: falta sumarle el cambio.
                    @else
                        El efectivo más el cambio{{ $caja['salidas'] > 0 ? ', menos las salidas' : '' }}.
                    @endif
                </p>
            </div>
            <p class="eb-caja__total-monto">{{ $bs($caja['en_caja']) }}</p>
        </section>

        <ul class="eb-caja__lineas">
            <li>
                <strong>Total cobrado:</strong>
                {{ $bs($caja['total']) }} (efectivo más QR), en {{ $movimientos($caja['movimientos']) }}.
            </li>
            <li>
                <strong>Hoy:</strong>
                @if ($caja['hoy']['movimientos'] === 0)
                    todavía no se cobró nada.
                @else
                    {{ $bs($caja['hoy']['efectivo']) }} en efectivo y {{ $bs($caja['hoy']['qr']) }} por QR, en {{ $movimientos($caja['hoy']['movimientos']) }}.
                @endif
            </li>
        </ul>

        <p class="eb-caja__nota">
            Las devoluciones y los ajustes ya están restados. Si sacas plata de la caja o pagas un gasto, anótalo con
            «Anotar salida», arriba: así lo de aquí sigue cuadrando. Cada movimiento, uno por uno, está en el
            <a href="{{ $libro }}">Libro de caja</a>, y los cierres en <a href="{{ $cierre }}">Cierre de caja</a>.
        </p>
    </div>
    @endif
</x-filament-panels::page>
