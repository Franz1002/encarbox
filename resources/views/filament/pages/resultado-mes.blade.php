{{-- Reportes → «Resultado del mes» (App\Filament\Pages\ResultadoMes, con la cuenta de App\Services\ResultadoDelMes) --}}
<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
        $menos = $r['queda'] < 0;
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
            </dl>
            @include('filament.pages.partes.lista-salidas', ['lista' => $r['gastos'], 'nada' => 'No se anotó ningún gasto.'])

            <div @class(['rm-queda', 'rm-queda--menos' => $menos])>
                <div>
                    <h2>Queda</h2>
                    <p>{{ $menos ? 'Se gastó más de lo que entró.' : 'Lo que entró menos los gastos de la caja o del QR.' }}</p>
                </div>
                <strong>{{ $bs($r['queda']) }}</strong>
            </div>
        </section>

        <section class="rm-tarjeta">
            <h2 class="rm-h2">Aparte (no está restado)</h2>
            <dl class="rm-lista">
                <div class="rm-fila"><dt>Retiros <span>Lo que se llevaron los socios o se depositó.</span></dt><dd>{{ $bs($r['retiros_total']) }}</dd></div>
            </dl>
            @include('filament.pages.partes.lista-salidas', ['lista' => $r['retiros'], 'nada' => 'No se anotó ningún retiro.'])
            @if ($r['whatsapp'] !== null)
                <dl class="rm-lista rm-lista--otra">
                    <div class="rm-fila"><dt>WhatsApp (Meta) <span>Lo paga un socio: no sale de la caja ni del QR.</span></dt><dd>{{ $bs($r['whatsapp']) }}</dd></div>
                </dl>
            @endif
        </section>

        @if ($sucursales !== [])
            <section class="rm-tarjeta">
                <h2 class="rm-h2">Por sucursal</h2>
                <table class="rm-tabla">
                    <thead><tr><th scope="col">Sucursal</th><th scope="col">Entró</th><th scope="col">Gastos</th><th scope="col">Queda</th></tr></thead>
                    <tbody>
                        @foreach ($sucursales as $s)
                            <tr><th scope="row">{{ $s['nombre'] }}</th><td>{{ $bs($s['entro']['total']) }}</td><td>{{ $bs($s['gastos_total']) }}</td><td><strong>{{ $bs($s['queda']) }}</strong></td></tr>
                        @endforeach
                    </tbody>
                </table>
            </section>
        @endif

        @if (count($anteriores) > 1)
            <section class="rm-tarjeta">
                <h2 class="rm-h2">Los últimos meses</h2>
                <table class="rm-tabla">
                    <thead><tr><th scope="col">Mes</th><th scope="col">Entró</th><th scope="col">Gastos</th><th scope="col">Queda</th></tr></thead>
                    <tbody>
                        @foreach ($anteriores as $m)
                            <tr @class(['rm-tabla__este' => $m['clave'] === $elegido])><th scope="row">{{ $m['nombre'] }}{{ $m['faltan_gastos'] ? ' *' : '' }}</th><td>{{ $bs($m['entro']) }}</td><td>{{ $bs($m['gastos']) }}</td><td><strong>{{ $bs($m['queda']) }}</strong></td></tr>
                        @endforeach
                    </tbody>
                </table>
                @if (collect($anteriores)->contains('faltan_gastos', true))
                    <p class="rm-nota">* Los gastos y retiros se anotan desde el 21 de diciembre de 2026.</p>
                @endif
            </section>
        @endif

        <p class="rm-nota">
            No es la ganancia del negocio: los sueldos y otros pagos que no salen de la caja ni del QR los lleva el
            contador. Los gastos y retiros se anotan en «Caja ahora» → «Anotar salida». Cada movimiento, uno por uno, está
            en el <a href="{{ $libro }}">Libro de caja</a>.
        </p>
    </div>
</x-filament-panels::page>
