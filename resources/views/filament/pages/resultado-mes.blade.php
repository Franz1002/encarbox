{{-- Reportes → «Resultado del mes» (App\Filament\Pages\ResultadoMes, con la cuenta de App\Services\ResultadoDelMes) --}}
<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
        $pierde = $r['ganancia'] < 0;
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/resultado-mes.css') }}">
    @endassets

    <div class="rm">
        <div class="rm-elegir">
            <label for="rm-mes">Mes</label>
            <x-filament::input.wrapper class="rm-elegir__campo">
                <x-filament::input.select id="rm-mes" wire:model.live="mes">
                    @foreach ($meses as $clave => $nombre)
                        <option value="{{ $clave }}">{{ $nombre }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            @if ($aqui)
                <span class="rm-aqui">{{ $aqui }}</span>
            @endif
        </div>

        @if ($r['faltan_gastos'])
            <p class="rm-aviso">{{ $r['faltan_gastos'] }}</p>
        @endif

        <section class="rm-tarjeta">
            <dl class="rm-lista">
                <div class="rm-fila rm-fila--titulo"><dt>Entró</dt><dd>{{ $bs($r['entro']['total']) }}</dd></div>
                <div class="rm-fila rm-fila--chica"><dt>Almacenaje</dt><dd>{{ $bs($r['entro']['almacenaje']) }}</dd></div>
                <div class="rm-fila rm-fila--chica"><dt>Domicilios</dt><dd>{{ $bs($r['entro']['domicilios']) }}</dd></div>
                @if (abs($r['entro']['ajustes']) > 0.004)
                    <div class="rm-fila rm-fila--chica"><dt>Ajustes de cobros</dt><dd>{{ $bs($r['entro']['ajustes']) }}</dd></div>
                @endif

                <div class="rm-fila rm-fila--titulo"><dt>Gastos</dt><dd>{{ $r['gastos_total'] > 0 ? '−' : '' }}{{ $bs($r['gastos_total']) }}</dd></div>
                @forelse ($r['gastos'] as $gasto)
                    <div class="rm-fila rm-fila--chica"><dt>{{ $gasto['categoria'] }}</dt><dd>{{ $bs($gasto['monto']) }}</dd></div>
                @empty
                    <div class="rm-fila rm-fila--chica"><dt>No se anotó ninguno.</dt><dd></dd></div>
                @endforelse
            </dl>

            <div @class(['rm-ganancia', 'rm-ganancia--menos' => $pierde])>
                <div>
                    <h2>{{ $pierde ? 'Pérdida' : 'Ganancia' }}</h2>
                    <p>{{ $pierde ? 'Se gastó más de lo que entró.' : 'Lo que entró menos los gastos.' }}</p>
                </div>
                <strong>{{ $bs($r['ganancia']) }}</strong>
            </div>
        </section>

        <section class="rm-tarjeta">
            <h2 class="rm-h2">Aparte: no cambia la ganancia</h2>
            <dl class="rm-lista">
                <div class="rm-fila"><dt>Retiros <span>Lo que se llevaron los socios o se depositó{{ $r['retiros']['al_cerrar'] > 0 ? ', con lo que se sacó al cerrar la caja' : '' }}.</span></dt><dd>{{ $bs($r['retiros']['total']) }}</dd></div>
                @if ($r['whatsapp'] !== null)
                    <div class="rm-fila"><dt>WhatsApp (Meta) <span>Lo paga un socio: no sale de la caja ni del banco.</span></dt><dd>{{ $bs($r['whatsapp']) }}</dd></div>
                @endif
            </dl>
        </section>

        @if ($sucursales !== [])
            <section class="rm-tarjeta">
                <h2 class="rm-h2">Por sucursal</h2>
                <table class="rm-tabla">
                    <thead><tr><th scope="col">Sucursal</th><th scope="col">Entró</th><th scope="col">Gastos</th><th scope="col">Ganancia</th></tr></thead>
                    <tbody>
                        @foreach ($sucursales as $s)
                            <tr><th scope="row">{{ $s['nombre'] }}</th><td>{{ $bs($s['entro']['total']) }}</td><td>{{ $bs($s['gastos_total']) }}</td><td><strong>{{ $bs($s['ganancia']) }}</strong></td></tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endif

        @if (count($anteriores) > 1)
            <section class="rm-tarjeta">
                <h2 class="rm-h2">Los últimos meses</h2>
                <table class="rm-tabla">
                    <thead><tr><th scope="col">Mes</th><th scope="col">Entró</th><th scope="col">Gastos</th><th scope="col">Ganancia</th></tr></thead>
                    <tbody>
                        @foreach ($anteriores as $m)
                            <tr @class(['rm-tabla__este' => $m['clave'] === $elegido])><th scope="row">{{ $m['nombre'] }}{{ $m['faltan_gastos'] ? ' *' : '' }}</th><td>{{ $bs($m['entro']) }}</td><td>{{ $bs($m['gastos']) }}</td><td><strong>{{ $bs($m['ganancia']) }}</strong></td></tr>
                        @endforeach
                    </tbody>
                </table>
                @if (collect($anteriores)->contains('faltan_gastos', true))
                    <p class="rm-nota">* Faltan gastos: se anotan desde el 21 de diciembre de 2026.</p>
                @endif
            </section>
        @endif

        <p class="rm-nota">
            Cuenta los gastos que se anotan en «Caja ahora» → «Anotar salida»: uno que no se anota no está aquí. Cada
            movimiento, uno por uno, y el Excel del contador, que da lo mismo, en el <a href="{{ $libro }}">Libro de caja</a>.
        </p>
    </div>
</x-filament-panels::page>
