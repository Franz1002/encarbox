{{-- Comprobantes pedidos por WhatsApp que no le llegaron al remitente. Va arriba en todo el panel
     (App\Livewire\AvisoComprobantes). Se revisa solo cada minuto: Meta puede rechazar un mensaje más tarde. --}}
<div wire:poll.60s class="eb-aviso-comprobantes">
    @if ($avisos->isNotEmpty())
        <section class="eb-aviso-grande" role="alert">
            <div class="eb-aviso-grande__titulo">
                <x-filament::icon icon="heroicon-s-exclamation-triangle" class="eb-aviso-grande__icono" />
                <span>
                    {{ $avisos->count() === 1
                        ? 'Un comprobante por WhatsApp no le llegó al remitente'
                        : $avisos->count() . ' comprobantes por WhatsApp no les llegaron a sus remitentes' }}
                </span>
            </div>

            <ul class="eb-aviso-grande__lista">
                @foreach ($avisos as $aviso)
                    <li wire:key="aviso-comprobante-{{ $aviso['id'] }}" class="eb-aviso-grande__fila">
                        <div class="eb-aviso-grande__datos">
                            <strong>Recibo {{ $aviso['recibo'] }}</strong>
                            <span>{{ $aviso['remitente'] }} · {{ $aviso['telefono'] }} · {{ $aviso['cantidad'] }}</span>
                            <span class="eb-aviso-grande__motivo">{{ $aviso['motivo'] }}</span>
                            <span class="eb-aviso-grande__cuando">
                                Pedido el {{ \App\Support\Domicilio::fechaLegible($aviso['cuando']) }} a las {{ $aviso['cuando']->format('H:i') }}
                            </span>
                        </div>

                        <div class="eb-aviso-grande__botones">
                            <button type="button" class="eb-aviso-grande__boton eb-aviso-grande__boton--principal"
                                wire:click="reenviar({{ $aviso['id'] }})" wire:loading.attr="disabled">
                                Enviar otra vez
                            </button>
                            @if (\App\Filament\Resources\PackageResource::seImprimeAlRegistrar())
                                <button type="button" class="eb-aviso-grande__boton"
                                    wire:click="imprimir({{ $aviso['id'] }})" wire:loading.attr="disabled">
                                    Imprimirlo
                                </button>
                            @endif
                            <button type="button" class="eb-aviso-grande__boton"
                                wire:click="quitar({{ $aviso['id'] }})" wire:loading.attr="disabled"
                                wire:confirm="¿Quitar el aviso del recibo {{ $aviso['recibo'] }}? Hazlo si el remitente ya tiene su comprobante por otro medio.">
                                Quitar aviso
                            </button>
                        </div>
                    </li>
                @endforeach
            </ul>
        </section>
    @endif
</div>
