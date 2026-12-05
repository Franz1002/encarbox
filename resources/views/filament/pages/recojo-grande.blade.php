<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/recojo-grande.css') }}">
    @endassets

    {{-- Recojo grande (App\Filament\Pages\RecojoGrande y App\Services\RecojosGrandes): muchos paquetes de un remitente,
         por tandas, en un mismo recibo. Se pone al día sola cada 10 segundos, por si otra persona registra una tanda. --}}
    <div class="eb-recojo" wire:poll.10s>
        <p class="eb-recojo__intro">
            Para cuando un vendedor trae muchos paquetes. Anota quién los trae y cuántos son, y regístralos por tandas de
            1, 5 o 10: cada tanda imprime sus talones y avisa a sus destinatarios. Todos van en un mismo recibo, y el
            comprobante del remitente sale al terminar, con todos.
        </p>

        @forelse ($abiertos as $recojo)
            <section class="eb-recojo__tarjeta" wire:key="recojo-{{ $recojo['id'] }}">
                <header class="eb-recojo__cabeza">
                    <div>
                        <h2 class="eb-recojo__nombre">{{ $recojo['nombre'] }}</h2>
                        <p class="eb-recojo__datos">
                            {{ $recojo['telefono'] }} · desde el {{ $recojo['desde'] }}{{ $recojo['lote'] ? ' · recibo ' . $recojo['lote'] : '' }}
                        </p>
                    </div>
                    <p class="eb-recojo__cuenta">
                        <strong>{{ $recojo['van'] }}</strong> de {{ $recojo['anunciados'] }}
                        <span>{{ $recojo['bultos'] === 1 ? '1 bulto' : $recojo['bultos'] . ' bultos' }}</span>
                    </p>
                </header>

                <div class="eb-recojo__barra" role="progressbar" aria-valuenow="{{ $recojo['van'] }}" aria-valuemin="0" aria-valuemax="{{ $recojo['anunciados'] }}">
                    <span style="width: {{ $recojo['porcentaje'] }}%"></span>
                </div>

                @if ($recojo['van'] > $recojo['anunciados'])
                    <p class="eb-recojo__ojo">Ya van más de los que dijo ({{ $recojo['anunciados'] }}).</p>
                @endif

                <div class="eb-recojo__tandas">
                    <span class="eb-recojo__etiqueta">Registrar una tanda de</span>
                    @foreach ($recojo['tandas'] as $n => $url)
                        <a class="eb-recojo__tanda" href="{{ $url }}">{{ $n }}</a>
                    @endforeach
                </div>

                @if ($recojo['ultimos'] !== [])
                    <details class="eb-recojo__ultimos">
                        <summary>Los últimos registrados</summary>
                        <ul>
                            @foreach ($recojo['ultimos'] as $p)
                                <li><strong>{{ $p['codigo'] }}</strong> {{ $p['nombre'] }}{{ $p['lugar'] ? ' · ' . $p['lugar'] : '' }}</li>
                            @endforeach
                        </ul>
                    </details>
                @endif

                <footer class="eb-recojo__pie">
                    @if ($recojo['van'] > 0)
                        {{ ($this->terminarAction)(['recojo' => $recojo['id']]) }}
                    @else
                        {{ ($this->cancelarAction)(['recojo' => $recojo['id']]) }}
                    @endif
                </footer>
            </section>
        @empty
            <p class="eb-recojo__vacio">No hay recojos grandes abiertos. Toca «Nuevo recojo grande» para empezar uno.</p>
        @endforelse

        @if ($terminados->isNotEmpty())
            <section class="eb-recojo__terminados">
                <h3>Terminados hace poco</h3>
                <ul>
                    @foreach ($terminados as $t)
                        <li>{{ $t['nombre'] }} · {{ $t['van'] }} de {{ $t['anunciados'] }} · recibo {{ $t['lote'] }} · {{ $t['cuando'] }}</li>
                    @endforeach
                </ul>
            </section>
        @endif
    </div>

</x-filament-panels::page>
