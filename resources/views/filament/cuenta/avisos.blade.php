{{-- "Avisos en este celular", en "Mi cuenta" (App\Filament\Pages\Auth\MiCuenta), solo para quienes cobran. Lo de
     arriba lo maneja el navegador (public/js/avisos-celular.js, componente ebAvisosCuenta): si este equipo puede
     recibir avisos, si están activados, activarlos, probarlos y desactivarlos. La lista de abajo la arma el servidor:
     los equipos de esta persona con avisos, con "Quitar" para uno que ya no usa. Estilos en public/css/avisos-celular.css --}}
@php
    // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
    $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    $cuando = fn (\Carbon\CarbonInterface $fecha): string => match (true) {
        $fecha->isToday() => 'hoy a las ' . $fecha->format('H:i'),
        $fecha->isYesterday() => 'ayer a las ' . $fecha->format('H:i'),
        default => 'el ' . \App\Support\Domicilio::fechaLegible($fecha),
    };
@endphp

@assets
    <link rel="stylesheet" href="{{ $v('css/avisos-celular.css') }}">
@endassets

<div class="eb-av" x-data="ebAvisosCuenta(@js($equipo))">
    {{-- Lo dibuja el navegador: Livewire no lo toca al volver a armar la página --}}
    <div class="eb-av" wire:ignore>
        <p class="eb-av__que">
            Te avisa cuando un cliente pide la entrega a domicilio y ya se le puede cobrar, cuando manda su comprobante de
            pago, cuando un cobro lleva 23 horas sin pagar o venció, y cuando un cliente escribe al WhatsApp del sistema y
            el sistema no le responde solo.
            {{ $equipo === 'este celular' ? 'Llega aunque la app esté cerrada.' : 'Llega aunque no tengas el sistema abierto, mientras Chrome esté abierto.' }}
            Con la oficina cerrada no suena: te llega al abrir. Al tocarlo se abre el Mapa de domicilios en ese paquete, o
            Conversaciones en el chat de ese cliente.
        </p>

        <p class="eb-av__ayuda" x-show="estado === 'revisando'">Revisando {{ $equipo }}…</p>

        <div class="eb-av__bloque" x-show="estado === 'apagado'" x-cloak>
            <x-filament::button type="button" icon="heroicon-m-bell-alert" x-on:click="activar()" x-bind:disabled="trabajando" wire:loading.attr="data-cargando">
                Activar avisos en {{ $equipo }}
            </x-filament::button>
            <p class="eb-av__ayuda">El navegador te va a preguntar si permites las notificaciones: elige «Permitir».</p>
        </div>

        <div class="eb-av__bloque" x-show="estado === 'activado'" x-cloak>
            <p class="eb-av__ok">
                <x-filament::icon icon="heroicon-m-check-circle" class="eb-av__icono" />
                Los avisos están activados en {{ $equipo }}.
            </p>
            <div class="eb-av__botones">
                <x-filament::button type="button" color="gray" icon="heroicon-m-paper-airplane" x-on:click="probar()" x-bind:disabled="trabajando" wire:loading.attr="data-cargando">
                    Enviar un aviso de prueba
                </x-filament::button>
                <x-filament::button type="button" color="gray" icon="heroicon-m-bell-slash" x-on:click="desactivar()" x-bind:disabled="trabajando" wire:loading.attr="data-cargando">
                    Desactivar en {{ $equipo }}
                </x-filament::button>
            </div>
        </div>

        <div class="eb-av__problema" x-show="estado === 'bloqueado'" x-cloak>
            <p><strong>Las notificaciones de Encarbox están bloqueadas en este navegador.</strong> Para permitirlas:</p>
            <ol>
                <li>En Chrome, toca el ícono a la izquierda de la dirección (arriba) → «Permisos» o «Configuración del sitio». Con la app instalada: mantén apretado su ícono → «Información de la app».</li>
                <li>En «Notificaciones», elige «Permitir».</li>
                <li>Vuelve aquí y recarga la página.</li>
            </ol>
        </div>

        <p class="eb-av__problema" x-show="estado === 'sin_soporte'" x-cloak>
            Este navegador no puede recibir avisos. En el celular, usa Chrome (o la app de Encarbox instalada desde Chrome).
        </p>
        <p class="eb-av__problema" x-show="estado === 'sin_https'" x-cloak>
            Los avisos solo funcionan con la dirección segura: entra por https://encarbox.org/admin.
        </p>
        <p class="eb-av__problema" x-show="estado === 'iphone'" x-cloak>
            En iPhone, primero instala la app: en Safari, «Compartir» → «Agregar a pantalla de inicio». Después ábrela desde
            su ícono y vuelve aquí.
        </p>

        <p class="eb-av__mensaje" role="status" x-show="mensaje !== ''" x-cloak x-text="mensaje" x-bind:class="{ 'eb-av__mensaje--error': error }"></p>
    </div>

    @if ($equipos->isNotEmpty())
        <div class="eb-av__equipos">
            <p class="eb-av__titulo">{{ $equipos->count() === 1 ? 'Tienes los avisos en 1 equipo' : 'Tienes los avisos en ' . $equipos->count() . ' equipos' }}</p>
            <ul>
                @foreach ($equipos as $e)
                    <li class="eb-av__equipo" wire:key="equipo-avisos-{{ $e->id }}">
                        <div>
                            <span class="eb-av__nombre">
                                {{ $e->equipo ?: 'Un equipo' }}
                                <span class="eb-av__este" x-show="huella === {{ \Illuminate\Support\Js::from($e->huella) }}" x-cloak>(este)</span>
                            </span>
                            <span class="eb-av__detalle">
                                Desde el {{ \App\Support\Domicilio::fechaLegible($e->created_at) }}.
                                @if (filled($e->error))
                                    <span class="eb-av__error">El último aviso no llegó: {{ $e->error }}</span>
                                @elseif ($e->enviado_at)
                                    El último aviso llegó {{ $cuando($e->enviado_at) }}.
                                @else
                                    Todavía no recibió ninguno.
                                @endif
                            </span>
                        </div>
                        {{-- Este equipo se apaga con «Desactivar», de arriba: así se apaga también en el navegador --}}
                        <x-filament::link tag="button" size="sm" color="danger"
                            x-show="huella !== {{ \Illuminate\Support\Js::from($e->huella) }}"
                            wire:click="quitarEquipo({{ (int) $e->id }})"
                            wire:confirm="¿Quitar los avisos de ese equipo? Si lo vuelves a usar, los activas de nuevo aquí.">
                            Quitar
                        </x-filament::link>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
</div>
