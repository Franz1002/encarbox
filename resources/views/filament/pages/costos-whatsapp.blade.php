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
            <p class="wc-nota">Solo las plantillas (avisos y comprobantes). Las respuestas a lo que escribe el cliente son gratis y no figuran. Toca un día para ver su detalle, abajo.</p>

            @if ($gasto['pagadas'] + $gasto['gratis'] === 0)
                <p class="wc-vacio">Este mes todavía no se entregó ninguna plantilla.</p>
            @else
                <div class="wc-dias" role="group"
                    aria-label="Plantillas entregadas por día: {{ $gasto['pagadas'] }} pagadas y {{ $gasto['gratis'] }} gratis en el mes. Toca un día para ver su detalle.">
                    @foreach ($gasto['por_dia'] as $d)
                        @php $total = $d['pagadas'] + $d['gratis']; @endphp
                        {{-- Cada barra elige ese día para el detalle de abajo --}}
                        <button type="button" wire:click="verDia({{ $d['dia'] }})"
                            class="wc-dia {{ $hoy === $d['dia'] ? 'wc-dia--hoy' : '' }} {{ $diaMarcado === $d['dia'] ? 'wc-dia--elegido' : '' }}"
                            aria-pressed="{{ $diaMarcado === $d['dia'] ? 'true' : 'false' }}"
                            @disabled($hoy !== null && $d['dia'] > $hoy)
                            title="Día {{ $d['dia'] }}: {{ $cuantas($d['pagadas'], 'pagado', 'pagados') }} ({{ $usd($d['usd'], 3) }}) y {{ $d['gratis'] }} gratis"
                            aria-label="Día {{ $d['dia'] }}: {{ $cuantas($d['pagadas'], 'pagado', 'pagados') }} y {{ $d['gratis'] }} gratis">
                            <div class="wc-dia__barra">
                                @if ($total > 0)
                                    <span class="wc-dia__numero">{{ $total }}</span>
                                @endif
                                <span class="wc-dia__gratis" style="height: {{ round($d['gratis'] * 100 / $tope, 1) }}%"></span>
                                <span class="wc-dia__pagadas" style="height: {{ round($d['pagadas'] * 100 / $tope, 1) }}%"></span>
                            </div>
                            <span class="wc-dia__dia">{{ $d['dia'] === 1 || $d['dia'] % 5 === 0 || $hoy === $d['dia'] || $diaMarcado === $d['dia'] ? $d['dia'] : '' }}</span>
                        </button>
                    @endforeach
                </div>
                <p class="wc-leyenda">
                    <span><i class="wc-leyenda__pagadas"></i> Pagados</span>
                    <span><i class="wc-leyenda__gratis"></i> Gratis</span>
                </p>
            @endif
        </section>


        {{-- El detalle de un día (28 de noviembre, a pedido de Franz): qué se pagó, por recibo, lo gratis y lo que no llegó.
             Las cuentas están en CostosWhatsapp::delDia --}}
        @php
            $d = $detalle;
            $fechaDia = ucfirst($d['dia']->locale('es')->isoFormat('dddd D [de] MMMM'));
        @endphp
        <section class="wc-bloque wc-dia-detalle" aria-labelledby="wc-dia-titulo">
            <div class="wc-dia-nav">
                <button type="button" class="wc-dia-nav__boton" wire:click="moverDia(-1)" aria-label="Día anterior">
                    <x-filament::icon icon="heroicon-m-chevron-left" class="wc-dia-nav__icono" />
                </button>
                <div class="wc-dia-nav__fecha">
                    <h2 id="wc-dia-titulo" class="wc-titulo">{{ $d['hoy'] ? 'Hoy, ' . mb_strtolower($fechaDia) : $fechaDia }}</h2>
                    @if ($d['hoy'])
                        <span>hasta las {{ now()->format('H:i') }}</span>
                    @endif
                </div>
                <button type="button" class="wc-dia-nav__boton" wire:click="moverDia(1)" aria-label="Día siguiente" @disabled($d['hoy'])>
                    <x-filament::icon icon="heroicon-m-chevron-right" class="wc-dia-nav__icono" />
                </button>
            </div>

            <p class="wc-dia-total">{{ $usd($d['usd'], $d['usd'] > 0 && $d['usd'] < 1 ? 3 : 2) }}</p>
            <p class="wc-dia-total__bs">unos {{ $bs($d['bs']) }}, con el dólar a {{ $bs($tipoDeCambio) }}</p>
            <p class="wc-chips">
                <span class="wc-chip wc-chip--pagado">{{ $cuantas($d['pagadas'], 'pagado', 'pagados') }}</span>
                <span class="wc-chip wc-chip--gratis">{{ $cuantas($d['gratis'], 'gratis', 'gratis') }}</span>
                @if ($d['en_camino'] > 0)
                    <span class="wc-chip">{{ $cuantas($d['en_camino'], 'en camino', 'en camino') }}</span>
                @endif
                @if ($d['fallidas'] > 0)
                    <span class="wc-chip wc-chip--fallo">{{ $d['fallidas'] === 1 ? '1 no llegó' : $d['fallidas'] . ' no llegaron' }}</span>
                @endif
            </p>
            @if ($d['en_camino'] > 0)
                <p class="wc-nota wc-nota--centro">Lo que está en camino todavía no se entregó: se cobra recién al entregarse.</p>
            @endif

            @if ($d['pagadas'] + $d['gratis'] + $d['en_camino'] + $d['fallidas'] === 0)
                <p class="wc-vacio wc-nota--centro">Ese día no salió ni llegó ningún mensaje.</p>
            @else
                <div class="wc-dia-partes">
                    {{-- Qué se pagó --}}
                    <div>
                        <h3 class="wc-subtitulo">Qué se pagó</h3>
                        @if ($d['por_tipo'] === [])
                            <p class="wc-vacio">Nada: ese día no se pagó ningún mensaje.</p>
                        @else
                            <table class="wc-tabla">
                                @foreach ($d['por_tipo'] as $t)
                                    <tr>
                                        <td>{{ $t['nombre'] }}<small>{{ $t['detalle'] }}</small></td>
                                        <td class="wc-tabla__n">{{ $t['cantidad'] }}</td>
                                        <td class="wc-tabla__n">{{ $usd($t['usd'], 3) }}<small>{{ $bs($t['bs']) }}</small></td>
                                    </tr>
                                @endforeach
                                @if (count($d['por_tipo']) > 1)
                                    <tr class="wc-tabla__total">
                                        <td>Total</td>
                                        <td class="wc-tabla__n">{{ $d['pagadas'] }}</td>
                                        <td class="wc-tabla__n">{{ $usd($d['usd'], 3) }}<small>{{ $bs($d['bs']) }}</small></td>
                                    </tr>
                                @endif
                            </table>
                            <p class="wc-nota">Cada plantilla entregada cuesta {{ $usd((float) config('encarbox.whatsapp_tarifas.utility'), 3) }}. Lo que no llegó no se cobra.</p>
                        @endif
                    </div>

                    {{-- Por recibo --}}
                    @if ($d['por_recibo'] !== [])
                        <div>
                            <h3 class="wc-subtitulo">Por recibo</h3>
                            <table class="wc-tabla">
                                @foreach ($d['por_recibo'] as $r)
                                    @php
                                        $partes = array_filter([
                                            $r['paquetes'] > 0 ? $cuantas($r['paquetes'], 'paquete', 'paquetes') : null,
                                            $r['avisos_pagados'] > 0 ? $cuantas($r['avisos_pagados'], 'aviso pagado', 'avisos pagados') : null,
                                            $r['avisos_gratis'] > 0 ? $cuantas($r['avisos_gratis'], 'aviso gratis', 'avisos gratis') : null,
                                            match ($r['comprobante']) { 'pagado' => 'comprobante', 'gratis' => 'comprobante gratis', default => null },
                                            $r['en_camino'] > 0 ? $r['en_camino'] . ' en camino' : null,
                                            $r['fallidos'] > 0 ? ($r['fallidos'] === 1 ? '1 no llegó' : $r['fallidos'] . ' no llegaron') : null,
                                        ]);
                                    @endphp
                                    <tr>
                                        <td><strong>{{ $r['lote'] ? $r['lote'] . ($r['remitente'] ? ' · ' . $r['remitente'] : '') : 'Sin recibo' }}</strong><small>{{ implode(' · ', $partes) }}</small></td>
                                        <td class="wc-tabla__n">{{ $bs($r['bs']) }}<small>{{ $usd($r['usd'], 3) }}</small></td>
                                    </tr>
                                @endforeach
                            </table>
                            <p class="wc-nota">Un aviso que se envía otra vez, o un comprobante que se manda después, cuenta en el día en que salió.</p>
                        </div>
                    @endif

                    {{-- Gratis --}}
                    @if ($d['gratis_detalle'] !== [])
                        <div>
                            <h3 class="wc-subtitulo">Gratis (no se cobran)</h3>
                            <ul class="wc-lista">
                                @foreach ($d['gratis_detalle'] as $g)
                                    <li><strong class="wc-lista__gratis">{{ $g['cantidad'] }}</strong><span>{{ $g['que'] }}<small>{{ $g['porque'] }}</small></span></li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    {{-- Lo que no llegó --}}
                    @if ($d['fallidos'] !== [])
                        <div>
                            <h3 class="wc-subtitulo">No llegó (no se cobra)</h3>
                            <ul class="wc-lista">
                                @foreach ($d['fallidos'] as $f)
                                    <li>
                                        <strong class="wc-lista__fallo">1</strong>
                                        <span>
                                            {{ $f['que'] }}{{ $f['lote'] ? ' de ' . $f['lote'] : '' }}{{ $f['codigo'] ? ' · ' . $f['codigo'] : '' }}
                                            <small>{{ $f['motivo'] }}</small>
                                            @if ($url = $verPaquete($f['codigo']))
                                                <a class="wc-enlace" href="{{ $url }}">Ver el paquete</a>
                                            @endif
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            @endif

            {{-- Lo que dice Meta de ese día (por la hora universal) --}}
            @if ($m = $d['meta'])
                <div class="wc-meta {{ $m['pagadas'] === $m['sistema'] ? 'wc-meta--igual' : '' }}">
                    <x-filament::icon :icon="$m['pagadas'] === $m['sistema'] ? 'heroicon-m-check-circle' : 'heroicon-m-clock'" class="wc-meta__icono" />
                    <p>
                        <strong>Según Meta:</strong>
                        {{ $cuantas($m['pagadas'], 'pagado', 'pagados') }} ({{ $usd($m['usd'], 3) }})
                        entre el {{ $m['desde']->locale('es')->isoFormat('dddd D [a las] HH:mm') }} y el {{ $m['hasta']->locale('es')->isoFormat('dddd D [a las] HH:mm') }}:
                        Meta cuenta los días por la hora universal.
                        @if ($m['pagadas'] === $m['sistema'])
                            Coincide con la cuenta del sistema.
                        @elseif ($m['pagadas'] < $m['sistema'])
                            El sistema contó {{ $m['sistema'] }} en ese lapso: Meta tarda unas horas en ponerse al día.
                        @else
                            El sistema contó {{ $m['sistema'] }} en ese lapso: vale la factura de Meta.
                        @endif
                    </p>
                </div>
            @elseif ($activo)
                <p class="wc-nota">Meta no respondió: lo de arriba es la cuenta del sistema. «Actualizar» le vuelve a preguntar.</p>
            @endif

            <p class="wc-nota wc-nota--centro">Meta no cobra nada más por la API: ni pago mensual ni por número. Lo cobra a la tarjeta de la cuenta.</p>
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
                @php($enMarketing = collect($plantillas)->where('primera', true)->where('categoria', 'MARKETING'))
                @if ($enMarketing->isNotEmpty())
                    <p class="wc-nota"><strong>Meta pasó a Marketing: {{ $enMarketing->pluck('nombre')->implode(', ') }}. Cada envío sale unas seis veces más caro.</strong></p>
                @endif
                @foreach ([['Las que salen ahora', true], ['De respaldo, por si una falla o Meta la pausa', false]] as [$titulo, $primeras])
                    @continue(($grupo = collect($plantillas)->where('primera', $primeras))->isEmpty())
                    <h3 class="wc-plantillas__grupo">{{ $titulo }}</h3>
                    <ul class="wc-plantillas">
                        @foreach ($grupo as $p)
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
                @endforeach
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
