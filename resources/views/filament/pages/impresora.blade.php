{{-- "Impresora" (App\Filament\Pages\Impresora): cómo está la impresora térmica de la oficina y sus tickets. Se actualiza
     sola cada 10 segundos (eso no cuenta como uso de la sesión). Colores del panel (--eb-… y los tonos de Filament); el
     estado se dice también en palabras. Estilos en public/css/impresora.css --}}
<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
        $cuando = fn ($momento) => $momento ? \App\Services\ColaImpresion::cuando($momento) : '';
        $nombre = fn ($usuario) => $usuario?->name ? \App\Filament\Pages\Casilleros::nombreCorto((string) $usuario->name) : null;
        $duracion = fn (int $segundos) => \App\Services\ColaImpresion::duracion($segundos);
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/impresora.css') }}">
    @endassets

    <div class="im" wire:poll.10s>
        <section class="im-estado im-estado--{{ $color }}" aria-live="polite">
            <x-filament::icon icon="heroicon-o-printer" class="im-estado__icono" />
            <div class="im-estado__textos">
                <p class="im-estado__titulo">
                    <span class="im-punto" aria-hidden="true"></span>
                    {{ $estado['texto'] }}
                </p>
                <p class="im-estado__detalle">{{ $estado['detalle'] }}</p>
                @if ($laPc['pc'])
                    <p class="im-estado__pc">PC «{{ $laPc['pc'] }}»@if ($laPc['impresora'] && ! $laPc['prueba']) · impresora «{{ $laPc['impresora'] }}»@endif</p>
                @endif
                {{-- La lista para trabajar sin internet (App\Services\Contingencia), que esa PC guarda cada 5 minutos --}}
                <p class="im-estado__pc">
                    @if ($listaSinInternet)
                        Lista para trabajar sin internet: la guardó la PC de la oficina {{ $listaSinInternet->isToday() ? 'hoy' : 'el ' . \App\Support\Domicilio::fechaLegible($listaSinInternet) }} a las {{ $listaSinInternet->format('H:i') }}.
                    @else
                        La PC de la oficina todavía no guardó la lista para trabajar sin internet: cierra su ventana y ábrela de nuevo.
                    @endif
                </p>

                @if ($laPc['prueba'])
                    <p class="im-alerta">
                        La PC «{{ $laPc['pc'] }}» está en modo de prueba: guarda los tickets en un archivo y no los imprime. En
                        su .env, IMPRESORA_TICKETS tiene que ser el nombre de la impresora compartida.
                    </p>
                @endif
                @if ($laPc['otra'])
                    <p class="im-alerta">
                        Dos PC están atendiendo la impresora: «{{ $laPc['pc'] }}» y «{{ $laPc['otra'] }}». Cierra la ventana en la PC
                        que no tiene la térmica y corre ahí «quitar-impresora-al-encender.bat».
                    </p>
                @endif
                @if ($windows)
                    {{-- La PC pregunta bien, pero Windows dice que la impresora no anda (lo mira la ventana de la oficina) --}}
                    <p class="im-alerta">
                        <strong>{{ $windows['titulo'] }}</strong> (desde {{ preg_replace('/^a /', '', $cuando($windows['desde'])) }}). {{ $windows['texto'] }}
                    </p>
                @endif
                @if ($laPc['claveMala'] && ! $conectada)
                    <p class="im-alerta">
                        {{ $laPc['claveMala']['pc'] ? 'La PC «' . $laPc['claveMala']['pc'] . '»' : 'Una PC que nunca se conectó con la clave del sistema' }} pregunta con una clave que no es la del sistema
                        (a las {{ $laPc['claveMala']['en']?->format('H:i') }}): en su .env, IMPRESION_TOKEN tiene que ser la misma
                        que en el hosting.
                    </p>
                @endif

                @if ($estado['estado'] === 'desconectada' && $estado['abierta'] && ! $caida)
                    <p class="im-estado__ayuda">
                        Puede ser un corte corto: si pasa de {{ \App\Services\Avisos\AvisosImpresora::MINUTOS_PARA_AVISAR }} minutos, la campana avisa.
                    </p>
                @elseif ($estado['estado'] !== 'conectada' && $estado['abierta'])
                    <p class="im-estado__ayuda">
                        Lo que pidas imprimir espera y sale solo cuando vuelva. En la oficina, revisa que la PC esté encendida y
                        con internet, y que la ventana «Impresora de Encarbox» esté abierta (puede estar minimizada, abajo en la
                        barra de tareas; su última línea dice qué pasa). Si no está, ábrela con doble clic en «impresora-encarbox.bat».
                        Si está abierta y esto sigue así: si su título empieza con «Seleccionar», aprieta Esc en ella; si no,
                        ciérrala con la X y ábrela de nuevo. Y si la PC se suspende sola, deja de responder: «instalar-impresora-al-encender.bat» lo evita
                        (con la PC enchufada), o a mano, en Windows, Configuración → Sistema → Energía, «Suspender» en «Nunca».
                    </p>
                @elseif (! $estado['abierta'] && $estado['estado'] !== 'conectada')
                    <p class="im-estado__ayuda">La oficina está cerrada: que esté apagada es lo normal. Lo que se pida imprimir espera y sale al abrir.</p>
                @endif
            </div>
        </section>

        <section class="im-bloque">
            <h2 class="im-bloque__titulo">Cortes de hoy</h2>
            @if ($cortes === [])
                <p class="im-vacio">Ninguno.</p>
            @else
                <ul class="im-cortes">
                    @foreach ($cortes as $corte)
                        <li>
                            @if ($corte['hasta'])
                                De {{ $corte['desde']->format('H:i') }} a {{ $corte['hasta']->format('H:i') }}
                            @else
                                Desde las {{ $corte['desde']->format('H:i') }}, <strong>sigue sin responder</strong>
                            @endif
                            <span class="im-gris">· {{ $duracion($corte['segundos']) }}@if ($corte['causa']) · {{ $corte['causa'] }}@endif</span>
                        </li>
                    @endforeach
                </ul>
            @endif
            <p class="im-nota">
                @if ($diasAnteriores === [])
                    Ninguno en los {{ \App\Services\ColaImpresion::DIAS_DE_CORTES - 1 }} días anteriores.
                @else
                    Días anteriores:
                    @foreach ($diasAnteriores as $dia)
                        {{ $dia['dia']->isYesterday() ? 'ayer' : $dia['dia']->locale('es')->isoFormat('dddd D') }}, {{ $dia['cuantos'] }} {{ $dia['cuantos'] === 1 ? 'corte' : 'cortes' }}
                        (el más largo, {{ $duracion($dia['segundos']) }}){{ $loop->last ? '.' : ' ·' }}
                    @endforeach
                @endif
                Es un corte cuando la PC de la oficina pasa más de {{ \App\Services\ColaImpresion::SEGUNDOS_SIN_NOTICIAS }} segundos sin responder, con la oficina abierta.
            </p>
        </section>

        @if ($noSalieron->isNotEmpty())
            <section class="im-bloque im-bloque--problema">
                <h2 class="im-bloque__titulo">No salieron <span class="im-cuenta">{{ $noSalieron->count() }}</span></h2>
                <ul class="im-tickets">
                    @foreach ($noSalieron as $t)
                        <li class="im-ticket" wire:key="im-no-{{ $t->id }}">
                            <div class="im-ticket__datos">
                                <p class="im-ticket__que">{{ $t->descripcion }}</p>
                                <p class="im-ticket__meta">
                                    Pedido {{ $cuando($t->created_at) }}@if ($nombre($t->usuario)) por {{ $nombre($t->usuario) }}@endif
                                    @if ($t->otra_vez_at)
                                        · otra vez {{ $cuando($t->otra_vez_at) }}@if ($nombre($t->otraVezPor)) por {{ $nombre($t->otraVezPor) }}@endif
                                    @endif
                                </p>
                                <p class="im-ticket__estado im-ticket__estado--{{ $t->estado === \App\Models\Impresion::FALLIDA ? 'rojo' : 'ambar' }}">
                                    @if ($t->estado === \App\Models\Impresion::FALLIDA)
                                        Windows no lo aceptó {{ $t->intentos }} {{ $t->intentos === 1 ? 'vez' : 'veces' }}.@if ($t->error) {{ rtrim($t->error, '.') }}.@endif
                                    @else
                                        Venció: esperó más de {{ $t->sin_vencer ? $diasTalones . ' días' : $horasDeEspera . ' horas' }} sin salir.
                                    @endif
                                </p>
                            </div>
                            <div class="im-ticket__acciones">
                                {{-- Con el estado que se ve: si otra persona lo cambió mientras tanto, no se hace (en un componente de
                                     Blade, @js no se entiende: Js::from) --}}
                                <x-filament::button size="sm" icon="heroicon-m-arrow-path" wire:click="mountAction('otraVez', { impresion: {{ (int) $t->id }}, estado: {{ \Illuminate\Support\Js::from($t->estado) }} })">
                                    Volver a imprimir
                                </x-filament::button>
                                <x-filament::button size="sm" color="gray" wire:click="mountAction('quitar', { impresion: {{ (int) $t->id }}, estado: {{ \Illuminate\Support\Js::from($t->estado) }} })">
                                    Quitar
                                </x-filament::button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <section class="im-bloque">
            <h2 class="im-bloque__titulo">En espera @if ($enEspera->isNotEmpty())<span class="im-cuenta im-cuenta--gris">{{ $enEspera->count() }}</span>@endif</h2>
            @if ($enEspera->isEmpty())
                <p class="im-vacio">Nada: todo lo pedido ya se envió a la impresora.</p>
            @else
                <ul class="im-tickets">
                    @foreach ($enEspera as $t)
                        <li class="im-ticket" wire:key="im-espera-{{ $t->id }}">
                            <div class="im-ticket__datos">
                                <p class="im-ticket__que">{{ $t->descripcion }}</p>
                                <p class="im-ticket__meta">
                                    Pedido {{ $cuando($t->created_at) }}@if ($nombre($t->usuario)) por {{ $nombre($t->usuario) }}@endif
                                    @if ($t->otra_vez_at)
                                        · otra vez {{ $cuando($t->otra_vez_at) }}@if ($nombre($t->otraVezPor)) por {{ $nombre($t->otraVezPor) }}@endif
                                    @endif
                                    · espera hasta {{ $t->sin_vencer ? $diasTalones . ' días' : $horasDeEspera . ' horas' }}
                                </p>
                                @if ($t->intentos > 0)
                                    <p class="im-ticket__estado im-ticket__estado--ambar">
                                        Windows no lo aceptó {{ $t->intentos }} {{ $t->intentos === 1 ? 'vez' : 'veces' }}: lo vuelve a intentar.@if ($t->error) {{ rtrim($t->error, '.') }}.@endif
                                    </p>
                                @endif
                            </div>
                            <div class="im-ticket__acciones">
                                <x-filament::button size="sm" color="gray" wire:click="mountAction('quitar', { impresion: {{ (int) $t->id }}, estado: {{ \Illuminate\Support\Js::from($t->estado) }} })">
                                    Quitar
                                </x-filament::button>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="im-bloque">
            <h2 class="im-bloque__titulo">Enviados a la impresora hoy @if ($enviados->isNotEmpty())<span class="im-cuenta im-cuenta--gris">{{ $enviados->count() }}</span>@endif</h2>
            @if ($enviados->isEmpty())
                <p class="im-vacio">Todavía ninguno.</p>
            @else
                <ul class="im-tickets im-tickets--compacta">
                    @foreach ($enviados as $t)
                        <li class="im-ticket" wire:key="im-enviado-{{ $t->id }}">
                            <div class="im-ticket__datos">
                                <p class="im-ticket__que">{{ $t->descripcion }}</p>
                                <p class="im-ticket__meta">
                                    Se envió a las {{ $t->impresa_at?->format('H:i') }}@if ($nombre($t->usuario)) · lo pidió {{ $nombre($t->usuario) }}@endif
                                </p>
                                @if ($t->quitada_por)
                                    <p class="im-ticket__estado im-ticket__estado--ambar">Salió igual: ya estaba saliendo cuando {{ $nombre($t->quitadaPor) ?? 'alguien' }} lo quitó.</p>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
            {{-- La PC copia el ticket a la impresora de Windows: sin papel o con la tapa abierta, Windows lo acepta igual y lo
                 guarda hasta que se arregla. Pedirlo otra vez lo sacaría dos veces --}}
            <p class="im-nota">
                «Enviado» quiere decir que Windows lo recibió. ¿No salió? Revisa el papel, la tapa y que la impresora esté
                encendida: Windows lo guarda y sale solo cuando la arreglas. No lo pidas otra vez ni canceles los documentos en
                Windows hasta ver que no sale.
            </p>
        </section>

        @if ($quitados->isNotEmpty())
            <section class="im-bloque">
                <h2 class="im-bloque__titulo">Quitados hoy <span class="im-cuenta im-cuenta--gris">{{ $quitados->count() }}</span></h2>
                <ul class="im-tickets im-tickets--compacta">
                    @foreach ($quitados as $t)
                        <li class="im-ticket" wire:key="im-quitado-{{ $t->id }}">
                            <div class="im-ticket__datos">
                                <p class="im-ticket__que">{{ $t->descripcion }}</p>
                                <p class="im-ticket__meta">
                                    @if ($nombre($t->quitadaPor)) Lo quitó {{ $nombre($t->quitadaPor) }} @else Se quitó @endif
                                    a las {{ $t->updated_at?->format('H:i') }}
                                </p>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endif

        <p class="im-nota">Los tickets se borran a los 2 días: llevan datos de clientes. Para imprimir otra vez un recibo o un talón que ya salió, usa «Reimprimir» en Paquetes.</p>
    </div>
</x-filament-panels::page>
