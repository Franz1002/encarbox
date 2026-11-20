{{-- Mensajes de WhatsApp que se pidieron y no llegaron: avisos a destinatarios y comprobantes de remitentes.
     Va arriba en todo el panel (App\Livewire\AvisoComprobantes). Se revisa solo cada minuto: Meta puede
     rechazar un mensaje más tarde. --}}
<div wire:poll.60s class="eb-aviso-comprobantes">
    @if ($avisos->isNotEmpty())
        <section class="eb-aviso-grande" role="alert">
            <div class="eb-aviso-grande__titulo">
                <x-filament::icon icon="heroicon-s-exclamation-triangle" class="eb-aviso-grande__icono" />
                <span>
                    {{ $avisos->count() === 1
                        ? 'Un mensaje de WhatsApp no llegó'
                        : $avisos->count() . ' mensajes de WhatsApp no llegaron' }}
                </span>
            </div>

            <ul class="eb-aviso-grande__lista">
                @foreach ($avisos as $aviso)
                    <li wire:key="aviso-{{ $aviso['tipo'] }}-{{ $aviso['id'] }}" class="eb-aviso-grande__fila">
                        <div class="eb-aviso-grande__datos">
                            <strong>{{ $aviso['titulo'] }}</strong>
                            <span>{{ $aviso['persona'] }}</span>
                            <span class="eb-aviso-grande__motivo">{{ $aviso['motivo'] }}</span>
                            <span class="eb-aviso-grande__cuando">
                                Pedido el {{ \App\Support\Domicilio::fechaLegible($aviso['cuando']) }} a las {{ $aviso['cuando']->format('H:i') }}
                            </span>
                        </div>

                        <div class="eb-aviso-grande__botones">
                            <button type="button" class="eb-aviso-grande__boton eb-aviso-grande__boton--principal"
                                wire:click="reenviar('{{ $aviso['tipo'] }}', {{ $aviso['id'] }})" wire:loading.attr="disabled">
                                Enviar otra vez
                            </button>
                            @if ($aviso['tipo'] === 'comprobante' && \App\Filament\Resources\PackageResource::seImprimeAlRegistrar())
                                <button type="button" class="eb-aviso-grande__boton"
                                    wire:click="imprimir({{ $aviso['id'] }})" wire:loading.attr="disabled">
                                    Imprimirlo
                                </button>
                            @endif
                            <button type="button" class="eb-aviso-grande__boton"
                                wire:click="quitar('{{ $aviso['tipo'] }}', {{ $aviso['id'] }})" wire:loading.attr="disabled"
                                wire:confirm="{{ $aviso['tipo'] === 'aviso'
                                    ? '¿Quitar este aviso? Hazlo si ya le avisaste al destinatario por otro medio (una llamada, un mensaje a mano).'
                                    : '¿Quitar este aviso? Hazlo si el remitente ya tiene su comprobante por otro medio.' }}">
                                Quitar aviso
                            </button>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
