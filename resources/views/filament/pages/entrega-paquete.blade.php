<x-filament-panels::page>
    <div class="max-w-xl">
        <div class="flex gap-2 mb-6">
            <input
                type="text"
                wire:model="busqueda"
                wire:keydown.enter="buscar"
                placeholder="Código (ENB-XXXXXX) o número de celular"
                class="fi-input flex-1 rounded-lg border-gray-300 dark:bg-gray-800"
            >
            <x-filament::button wire:click="buscar">
                Buscar
            </x-filament::button>
        </div>

        @if ($paquete)
            <div class="rounded-xl border border-gray-200 dark:border-gray-700 p-6 space-y-3">
                <div class="flex justify-between items-center">
                    <span class="text-2xl font-bold">{{ $paquete->codigo }}</span>
                    <x-filament::badge :color="$paquete->estado === 'entregado' ? 'success' : 'warning'">
                        {{ ucfirst($paquete->estado) }}
                    </x-filament::badge>
                </div>

                <div class="text-sm space-y-1">
                    <p><span class="text-gray-500">Destinatario:</span> {{ $paquete->destinatario_nombre }}</p>
                    <p><span class="text-gray-500">Descripción:</span> {{ $paquete->descripcion }}</p>
                    <p><span class="text-gray-500">Ubicación:</span> {{ $paquete->ubicacion ?? '—' }}</p>
                    <p><span class="text-gray-500">Costo almacenaje:</span> Bs. {{ number_format($paquete->costo_almacenaje, 2) }}</p>
                </div>

                @if ($paquete->estado === 'pendiente')
                    <div class="border-t pt-4 mt-4 dark:border-gray-700">
                        <label class="text-sm font-medium block mb-2">
                            Confirma el celular del destinatario para entregar:
                        </label>
                        <div class="flex gap-2">
                            <input
                                type="text"
                                wire:model="telefonoVerificacion"
                                placeholder="Celular del destinatario"
                                class="fi-input flex-1 rounded-lg border-gray-300 dark:bg-gray-800"
                            >
                            <x-filament::button wire:click="confirmarEntrega" color="success">
                                Confirmar entrega
                            </x-filament::button>
                        </div>
                    </div>
                @endif
            </div>
        @endif
    </div>
</x-filament-panels::page>