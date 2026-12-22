{{-- Los gastos o los retiros de «Resultado del mes», uno por uno, detrás de un toque para no alargar la pantalla --}}
@if ($lista === [])
    <p class="rm-nota">{{ $nada }}</p>
@else
    <details class="rm-detalle">
        <summary>{{ count($lista) === 1 ? 'Ver cuál' : 'Ver los ' . count($lista) }}</summary>
        <dl class="rm-lista">
            @foreach ($lista as $s)
                <div class="rm-fila rm-fila--chica"><dt>{{ $s['concepto'] }} <span>{{ $s['fecha']->format('d/m') }}{{ $s['de'] ? ' · ' . \App\Services\SalidasCaja::DE_DONDE[$s['de']] : '' }}</span></dt><dd>{{ $bs($s['monto']) }}</dd></div>
            @endforeach
        </dl>
    </details>
@endif
