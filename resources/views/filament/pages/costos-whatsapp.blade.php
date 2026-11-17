<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));

        $usd = fn (float $monto, int $decimales = 2): string => 'USD ' . number_format($monto, $decimales, ',', '.');
        $bs = fn (float $monto): string => 'Bs ' . number_format($monto, 2, ',', '.');
        $cuantas = fn (int $n, string $una, string $varias): string => $n === 1 ? "1 {$una}" : number_format($n, 0, ',', '.') . " {$varias}";

        // La barra más alta del mes marca la escala del gráfico
        $tope = max(1, collect($gasto['por_dia'])->max(fn ($d) => $d['pagadas'] + $d['gratis']));
        $hoy = $esteMes ? now()->day : null;

        $calidades = ['GREEN' => ['Buena', 'bien'], 'YELLOW' => ['Regular', 'ojo'], 'RED' => ['Mala', 'mal']];
        $estados = ['APPROVED' => 'Aprobada', 'PENDING' => 'En revisión', 'REJECTED' => 'Rechazada', 'PAUSED' => 'En pausa', 'DISABLED' => 'Desactivada'];
        $categorias = ['UTILITY' => 'Utilidad', 'MARKETING' => 'Marketing', 'AUTHENTICATION' => 'Autenticación'];
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/whatsapp-panel.css') }}">
    @endassets

    <div class="wc">
        {{-- Qué mes se mira --}}
        <div class="wc-meses" role="tablist" aria-label="Mes">
            @foreach (['actual', 'anterior'] as $cual)
                <button type="button" role="tab" wire:click="verMes('{{ $cual }}')"
                    class="wc-mes {{ $mes === $cual ? 'wc-mes--elegido' : '' }}" aria-selected="{{ $mes === $cual ? 'true' : 'false' }}">
                    {{ $nombres[$cual] }}
                </button>
            @endforeach

            <button type="button" class="wc-actualizar" wire:click="actualizar" wire:loading.attr="disabled" wire:target="actualizar">
                <x-filament::icon icon="heroicon-m-arrow-path" class="wc-actualizar__icono" wire:loading.class="wc-girando" wire:target="actualizar" />
                Actualizar
            </button>
        </div>

        {{-- Lo que se debe --}}
        <section class="wc-deuda">
            <p class="wc-deuda__frase">
                {{ $esteMes ? 'En ' . mb_strtolower($nombres['actual']) . ' llevan gastado en WhatsApp' : 'En ' . mb_strtolower($nombres['anterior']) . ' gastaron en WhatsApp' }}
            </p>
            <p class="wc-deuda__monto">{{ $usd($gasto['usd']) }}</p>
            <p class="wc-deuda__bs">
                unos {{ $bs($gasto['bs']) }}, con el dólar a {{ $bs($tipoDeCambio) }}
            </p>
            <p class="wc-deuda__detalle">
                {{ $cuantas($gasto['pagadas'], 'mensaje pagado', 'mensajes pagados') }} y
                {{ $cuantas($gasto['gratis'], 'gratis', 'gratis') }}.
                @if ($gasto['en_camino'] > 0)
                    {{ $cuantas($gasto['en_camino'], 'todavía no se entregó', 'todavía no se entregaron') }}: se cobran recién al entregarse.
                @endif
                Meta lo cobra a la tarjeta cargada en la cuenta.
            </p>
            <p class="wc-deuda__fuente">
                @if ($gasto['de_meta'])
                    Cifra de Meta{{ $consulta ? ', consultada a las ' . $consulta->format('H:i') : '' }}. Meta avisa que es aproximada: la exacta es la de su factura.
                @else
                    Calculado por el sistema con lo que Meta avisa de cada mensaje y la tarifa de {{ $usd((float) config('encarbox.whatsapp_tarifas.utility'), 3) }} por plantilla.
                    La cifra de Meta tarda unas horas en ponerse al día.
                @endif
                <a href="{{ $facturacion }}" target="_blank" rel="noopener">Ver la facturación en Meta</a>
            </p>
        </section>

        {{-- Día por día --}}
        <section class="wc-bloque">
            <h2 class="wc-titulo">Mensajes por día</h2>
            <p class="wc-nota">Solo las plantillas (avisos y comprobantes). Las respuestas a lo que escribe el cliente son gratis y no figuran.</p>

            @if ($gasto['pagadas'] + $gasto['gratis'] === 0)
                <p class="wc-vacio">Este mes todavía no se entregó ninguna plantilla.</p>
            @else
                <div class="wc-dias" role="img"
                    aria-label="Plantillas entregadas por día: {{ $gasto['pagadas'] }} pagadas y {{ $gasto['gratis'] }} gratis en el mes.">
                    @foreach ($gasto['por_dia'] as $d)
                        @php $total = $d['pagadas'] + $d['gratis']; @endphp
                        <div class="wc-dia {{ $hoy === $d['dia'] ? 'wc-dia--hoy' : '' }}"
                            title="Día {{ $d['dia'] }}: {{ $cuantas($d['pagadas'], 'pagado', 'pagados') }} ({{ $usd($d['usd'], 3) }}) y {{ $d['gratis'] }} gratis">
                            <div class="wc-dia__barra">
                                @if ($total > 0)
                                    <span class="wc-dia__numero">{{ $total }}</span>
                                @endif
                                <span class="wc-dia__gratis" style="height: {{ round($d['gratis'] * 100 / $tope, 1) }}%"></span>
                                <span class="wc-dia__pagadas" style="height: {{ round($d['pagadas'] * 100 / $tope, 1) }}%"></span>
                            </div>
                            <span class="wc-dia__dia">{{ $d['dia'] === 1 || $d['dia'] % 5 === 0 || $hoy === $d['dia'] ? $d['dia'] : '' }}</span>
                        </div>
                    @endforeach
                </div>
                <p class="wc-leyenda">
                    <span><i class="wc-leyenda__pagadas"></i> Pagados</span>
                    <span><i class="wc-leyenda__gratis"></i> Gratis</span>
                </p>
            @endif
        </section>

        <div class="wc-dos">
            {{-- El límite diario --}}
            <section class="wc-bloque">
                <h2 class="wc-titulo">Límite diario</h2>
                @if ($limite['sin_limite'])
                    <p class="wc-limite__frase"><strong>Sin límite.</strong> En las últimas 24 horas le escribieron primero a {{ $cuantas($limite['usadas'], 'persona', 'personas') }}.</p>
                @else
                    <p class="wc-limite__frase">
                        <strong>{{ $limite['usadas'] }} de {{ number_format($limite['limite'], 0, ',', '.') }}</strong>
                        personas en las últimas 24 horas
                    </p>
                    <div class="wc-medidor {{ $limite['porcentaje'] >= 80 ? 'wc-medidor--alto' : '' }}" role="progressbar"
                        aria-valuemin="0" aria-valuemax="{{ $limite['limite'] }}" aria-valuenow="{{ $limite['usadas'] }}">
                        <span style="width: {{ max($limite['usadas'] > 0 ? 2 : 0, $limite['porcentaje']) }}%"></span>
                    </div>
                    <p class="wc-nota">
                        Es a cuántas personas distintas puede escribirles primero la empresa en un día. No es un cupo de mensajes ni tiene costo.
                        Quedan {{ number_format(max(0, $limite['limite'] - $limite['usadas']), 0, ',', '.') }}.
                        @if ($limite['porcentaje'] >= 80)
                            <strong>Están cerca del tope: lo que pase del límite no se entrega hasta el día siguiente.</strong>
                        @endif
                        @if (! $limite['de_meta'])
                            Meta no respondió: se muestra el límite de una cuenta sin verificar.
                        @elseif ($limite['limite'] <= 250)
                            Para subir a 2.000 hay que verificar el negocio en Meta.
                        @endif
                    </p>
                @endif
            </section>

            {{-- El número --}}
            <section class="wc-bloque">
                <h2 class="wc-titulo">El número</h2>
                @if ($numero)
                    <dl class="wc-datos">
                        <div><dt>Número</dt><dd>{{ $numero['numero'] ?? '—' }}</dd></div>
                        <div><dt>Nombre que ve el cliente</dt><dd>{{ $numero['nombre'] ?? '—' }}</dd></div>
                        <div>
                            <dt>Conexión</dt>
                            <dd><span class="wc-estado wc-estado--{{ $numero['conectado'] ? 'bien' : 'mal' }}">{{ $numero['conectado'] ? 'Conectado' : 'Desconectado' }}</span></dd>
                        </div>
                        <div>
                            <dt>Calidad según Meta</dt>
                            <dd>
                                @if (isset($calidades[$numero['calidad']]))
                                    <span class="wc-estado wc-estado--{{ $calidades[$numero['calidad']][1] }}">{{ $calidades[$numero['calidad']][0] }}</span>
                                @else
                                    Sin calificar todavía
                                @endif
                            </dd>
                        </div>
                    </dl>
                @else
                    <p class="wc-vacio">{{ $activo ? 'Meta no respondió ahora. Prueba con "Actualizar" en un momento.' : 'El envío por WhatsApp está apagado en este sistema.' }}</p>
                @endif
            </section>
        </div>

        {{-- Las plantillas --}}
        <section class="wc-bloque">
            <h2 class="wc-titulo">Plantillas</h2>
            <p class="wc-nota">Tienen que estar aprobadas y en la categoría Utilidad. Si Meta pasa una a Marketing, cada envío cuesta unas seis veces más.</p>
            @if ($plantillas)
                <ul class="wc-plantillas">
                    @foreach ($plantillas as $p)
                        <li class="wc-plantilla">
                            <div>
                                <strong>{{ $p['para'] }}</strong>
                                <span class="wc-plantilla__nombre">{{ $p['nombre'] }}</span>
                            </div>
                            <div class="wc-plantilla__estado">
                                @if ($p['estado'] === null)
                                    <span class="wc-estado wc-estado--mal">No está en la cuenta</span>
                                @else
                                    <span class="wc-estado wc-estado--{{ $p['estado'] === 'APPROVED' ? 'bien' : ($p['estado'] === 'PENDING' ? 'ojo' : 'mal') }}">{{ $estados[$p['estado']] ?? $p['estado'] }}</span>
                                    <span class="wc-estado wc-estado--{{ $p['categoria'] === 'UTILITY' ? 'bien' : 'mal' }}">{{ $categorias[$p['categoria']] ?? $p['categoria'] }}</span>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="wc-vacio">{{ $activo ? 'Meta no respondió ahora. Prueba con "Actualizar" en un momento.' : 'El envío por WhatsApp está apagado en este sistema.' }}</p>
            @endif
        </section>

        <div class="wc-dos">
            {{-- Lo que no llegó --}}
            <section class="wc-bloque">
                <h2 class="wc-titulo">Mensajes que no llegaron</h2>
                <p class="wc-nota">De los últimos 7 días. Los que fallan no se cobran.</p>
                @if ($fallidos->isEmpty())
                    <p class="wc-vacio">Ninguno. Todo lo que se envió llegó.</p>
                @else
                    <ul class="wc-fallidos">
                        @foreach ($fallidos as $f)
                            <li><strong>{{ $f['cantidad'] }}</strong> <span>{{ $f['motivo'] }}</span></li>
                        @endforeach
                    </ul>
                @endif
            </section>

            {{-- El dólar --}}
            <section class="wc-bloque">
                <h2 class="wc-titulo">Tipo de cambio</h2>
                @if ($puedeCambiar)
                <p class="wc-nota">Meta cobra en dólares. Pon aquí a cuánto les sale el dólar con la tarjeta, para ver el gasto en bolivianos.</p>
                <form wire:submit="guardarCambio" class="wc-cambio">
                    <label for="wc-cambio">Bolivianos por 1 dólar</label>
                    <div class="wc-cambio__fila">
                        <x-filament::input.wrapper prefix="Bs" :valid="! $errors->has('cambio')">
                            <x-filament::input id="wc-cambio" type="text" inputmode="decimal" wire:model="cambio" />
                        </x-filament::input.wrapper>
                        <x-filament::button type="submit" color="gray">Guardar</x-filament::button>
                    </div>
                    @error('cambio') <p class="wc-cambio__error">{{ $message }}</p> @enderror
                </form>
                @else
                    {{-- Caja lo ve; lo cambia un administrador --}}
                    <p class="wc-nota">Meta cobra en dólares. El gasto en bolivianos se calcula con Bs {{ $cambio }} por dólar, el valor que puso un administrador.</p>
                @endif
            </section>
        </div>
    </div>
</x-filament-panels::page>
