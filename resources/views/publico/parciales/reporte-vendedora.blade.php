{{--
    «Mi mes», en la página de una vendedora: el reporte de un mes (App\Services\ReporteVendedora, 22 de diciembre, a pedido
    de Franz, 1A y 2A). $reporte null: nunca nos dejó un paquete. Los nombres de sus clientes van y los celulares no: para
    escribirles, el nombre abre el detalle del paquete, con «Recordarle a mi cliente» (public/js/vendedor-paquete.js).
--}}
@use('App\Services\CobroDomicilio')
@use('App\Services\ReporteVendedora')
@use('App\Services\ResumenDelMes')

<section class="seccion ven-rep ven-panel" id="mes" role="tabpanel" aria-labelledby="pestana-mes" data-seccion="mes">
    <div class="contenedor">
        <h2 class="ven-subtitulo">Mi mes</h2>

        @if ($reporte === null)
            <p class="ven-rep__vacio">Cuando nos deje paquetes, aquí verá su reporte: cuántos dejó, cuántos se entregaron y cuánto tardan sus clientes en recogerlos.</p>
        @else
            @php
                $r = $reporte;
                $clave = $r['mes']->format('Y-m');
                $masDejados = max(1, collect($r['semanas'])->max('dejados'));
                $paquetes = fn (int $n): string => $n === 1 ? '1 paquete' : "{$n} paquetes";
                $detalle = fn ($p): string => route('vendedor.paquete', [$vendedor->enlace, $p->codigo]);
            @endphp

            <div class="ven-rep__elegir">
                <form method="get" action="{{ route('vendedor', $vendedor->enlace) }}#mes">
                    <label class="ven-anteriores__etiqueta" for="ven-rep-mes">Reporte de</label>
                    <div class="ven-anteriores__fila">
                        <select id="ven-rep-mes" name="reporte" class="ven-anteriores__select">
                            @foreach ($mesesAnteriores as $valor => $nombre)
                                <option value="{{ $valor }}" @selected($valor === $clave)>{{ \Illuminate\Support\Str::ucfirst($nombre) }}</option>
                            @endforeach
                        </select>
                        <button type="submit" class="ven-anteriores__boton">Ver</button>
                    </div>
                </form>
                @if ($r['dejados'] > 0)
                    <div class="ven-rep__bajar">
                        @foreach (['pdf' => 'PDF', 'xlsx' => 'Excel'] as $tipo => $nombre)
                            <a href="{{ route('vendedor.reporte', [$vendedor->enlace, $clave, $tipo]) }}" download aria-label="Descargar el reporte en {{ $nombre }}">↓ {{ $nombre }}</a>
                        @endforeach
                    </div>
                @endif
            </div>

            @if ($r['dejados'] === 0)
                <p class="ven-rep__vacio">{{ $r['actual'] ? 'Todavía no nos dejó paquetes este mes.' : 'No nos dejó paquetes ese mes.' }}</p>
            @else
                <div class="ven-rep__fila">
                    <article class="ven-rep__caja">
                        <h3>{{ ResumenDelMes::etiqueta($r['mes']) }}</h3>
                        <p class="ven-rep__grande"><strong>{{ $r['dejados'] }}</strong> {{ $r['dejados'] === 1 ? 'paquete que nos dejó' : 'paquetes que nos dejó' }}</p>
                        @if ($r['comparacion'])
                            <p class="ven-rep__nota">{{ $r['comparacion'] }}</p>
                        @endif
                        <span class="ven-rep__barra" aria-hidden="true"><i style="width: {{ $r['porcentaje'] }}%"></i></span>
                        <p class="ven-rep__nota">{{ $r['entregados'] === 1 ? '1 ya se entregó' : $r['entregados'] . ' ya se entregaron' }} ({{ $r['porcentaje'] }}%)</p>

                        <dl class="ven-rep__datos">
                            @if ($r['en_oficina'] > 0)<div><dt>Recogidos en la oficina</dt><dd>{{ $r['en_oficina'] }}</dd></div>@endif
                            @if ($r['a_domicilio'] > 0)<div><dt>Entregados a domicilio</dt><dd>{{ $r['a_domicilio'] }}</dd></div>@endif
                            @if ($r['por_entregar'] > 0)<div><dt>Por entregar</dt><dd>{{ $r['por_entregar'] }}</dd></div>@endif
                            @if ($r['vencidos'] > 0)<div><dt>Pasaron el plazo de custodia</dt><dd>{{ $r['vencidos'] }}</dd></div>@endif
                            @if ($r['devueltos'] > 0)<div><dt>Se los devolvimos</dt><dd>{{ $r['devueltos'] }}</dd></div>@endif
                            @if ($r['enviados'] > 0)<div><dt>Enviados a otro lugar</dt><dd>{{ $r['enviados'] }}</dd></div>@endif
                            @if ($r['dias'] !== null)<div><dt>Sus clientes los recogen, en promedio</dt><dd>{{ $r['dias'] < 0.5 ? '' : 'en ' }}{{ ReporteVendedora::enDias($r['dias']) }}</dd></div>@endif
                            @if ($r['pagado'] > 0)<div><dt>Almacenaje que pagó al dejarlos ({{ $paquetes($r['pagados']) }})</dt><dd>{{ CobroDomicilio::bs($r['pagado']) }}</dd></div>@endif
                        </dl>
                    </article>

                    <article class="ven-rep__caja">
                        <h3>Semana por semana</h3>
                        <ul class="ven-rep__semanas">
                            @foreach ($r['semanas'] as $semana)
                                <li class="ven-rep__semana">
                                    <span>{{ $semana['texto'] }}</span>
                                    @if ($semana['dejados'] > 0)
                                        <span><strong>{{ $semana['entregados'] }}</strong> de {{ $semana['dejados'] }}</span>
                                        <span class="ven-rep__barra" aria-hidden="true" style="width: {{ round($semana['dejados'] * 100 / $masDejados) }}%"><i style="width: {{ round($semana['entregados'] * 100 / $semana['dejados']) }}%"></i></span>
                                    @else
                                        <span class="ven-rep__nota">Nada</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        <p class="ven-rep__leyenda"><span>Entregados</span><span>Todavía no</span></p>
                    </article>

                    @if ($r['por_atender'] !== [])
                        <article class="ven-rep__caja">
                            <h3>Esperan a su cliente</h3>
                            <ul class="ven-rep__lista">
                                @foreach (array_slice($r['por_atender'], 0, ReporteVendedora::ESPERAN) as $espera)
                                    <li>
                                        <span class="ven-rep__quien">
                                            <a href="{{ $detalle($espera['paquete']) }}" data-abrir-paquete>{{ $espera['paquete']->destinatario_nombre }}</a>
                                            <small>{{ $espera['texto'] }}@if (filled($espera['paquete']->descripcion)) · {{ $espera['paquete']->descripcion }}@endif</small>
                                        </span>
                                        @if ($espera['recordar'])
                                            <a class="ven-rep__recordar" href="{{ $detalle($espera['paquete']) }}" data-abrir-paquete aria-label="Recordarle a {{ $espera['paquete']->destinatario_nombre }}">Recordarle</a>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                            @if (count($r['por_atender']) > ReporteVendedora::ESPERAN)
                                <p class="ven-rep__nota">Y {{ count($r['por_atender']) - ReporteVendedora::ESPERAN }} más: están en la lista de abajo.</p>
                            @endif
                        </article>
                    @endif

                    @if ($r['clientes'] !== [])
                        <article class="ven-rep__caja">
                            <h3>Sus mejores clientes</h3>
                            <ul class="ven-rep__lista">
                                @foreach ($r['clientes'] as $cliente)
                                    <li><span class="ven-rep__quien">{{ $cliente['nombre'] }}</span><strong>{{ $paquetes($cliente['paquetes']) }}</strong></li>
                                @endforeach
                            </ul>
                        </article>
                    @endif
                </div>

                <details class="ven-rep__caja ven-rep__todos">
                    <summary>Todos los paquetes del mes ({{ $r['dejados'] }})</summary>
                    <ul class="ven-rep__lista">
                        @foreach ($r['paquetes'] as $p)
                            <li>
                                <span class="ven-rep__quien">
                                    <a href="{{ $detalle($p) }}" data-abrir-paquete>{{ $p->destinatario_nombre }}</a>
                                    <small>{{ $p->codigo }}@if (filled($p->descripcion)) · {{ $p->descripcion }}@endif · {{ ReporteVendedora::comoVa($p) }}</small>
                                </span>
                                <span class="ven-rep__cuando">{{ $p->created_at->format('d/m') }}</span>
                            </li>
                        @endforeach
                    </ul>
                </details>
            @endif
        @endif
    </div>
</section>
