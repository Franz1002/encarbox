<x-filament-panels::page>
    <div class="max-w-2xl mx-auto space-y-4">

        {{-- Buscador --}}
        <div class="eb-card">
            <p class="eb-eyebrow mb-3">Buscar paquete</p>

            <div class="relative">
                <div class="flex gap-2">
                    <input
                        type="text"
                        wire:model.live.debounce.200ms="busqueda"
                        wire:keydown.enter="buscar"
                        placeholder="ENB-XXXXXX"
                        class="fi-input eb-mono flex-1 rounded-lg border-0 ring-1 ring-white/10 bg-black/20 px-4 py-3 text-lg uppercase tracking-widest focus:ring-2 transition"
                        style="--tw-ring-color: #e8a33d;"
                        autocomplete="off"
                    >
                    <x-filament::button wire:click="buscar" size="lg" icon="heroicon-o-arrow-right">
                        Buscar
                    </x-filament::button>
                </div>

                @if ($this->sugerencias->count() > 0)
                    <div
                        x-data
                        x-transition:enter="transition ease-out duration-100"
                        x-transition:enter-start="opacity-0"
                        x-transition:enter-end="opacity-100"
                        class="absolute z-10 mt-2 w-full rounded-lg border border-white/10 bg-gray-950/95 backdrop-blur-sm shadow-xl overflow-hidden"
                    >
                        @foreach ($this->sugerencias as $sugerencia)
                            <button
                                type="button"
                                wire:click="seleccionar({{ $sugerencia->id }})"
                                class="w-full flex items-center justify-between text-left px-4 py-3 hover:bg-white/5 border-b last:border-b-0 border-white/5 transition"
                            >
                                <span class="eb-mono font-medium tracking-wider">{{ $sugerencia->codigo }}</span>
                                <span class="text-sm text-gray-400">{{ $sugerencia->destinatario_nombre }}</span>
                            </button>
                        @endforeach
                    </div>
                @endif
            </div>
        </div>

        {{-- Resultado --}}
        @if ($paquete)
            <div wire:key="paquete-{{ $paquete->id }}" class="eb-fade-in eb-card space-y-4">
                <div class="flex justify-between items-center flex-wrap gap-3">
                    <div>
                        <span class="eb-code-chip">{{ $paquete->codigo }}</span>
                        <p class="text-xs text-gray-500 mt-1.5">Registrado {{ $paquete->created_at->diffForHumans() }}</p>
                    </div>

                    @if ($paquete->estado === 'pendiente')
                        <span class="eb-pill-pending">
                            <span class="w-1.5 h-1.5 rounded-full bg-current"></span>
                            Pendiente
                        </span>
                    @else
                        <x-filament::badge :color="$paquete->estado === 'entregado' ? 'success' : 'danger'" size="lg">
                            {{ ucfirst($paquete->estado) }}
                        </x-filament::badge>
                    @endif
                </div>

                <div class="border-t border-white/10 pt-1">
                    <div class="eb-row">
                        <span class="text-gray-500">Destinatario</span>
                        <span class="font-medium text-right">{{ $paquete->destinatario_nombre }}</span>
                    </div>
                    <div class="eb-row">
                        <span class="text-gray-500">Ubicación</span>
                        <span class="font-medium text-right">{{ $paquete->ubicacion ?? '—' }}</span>
                    </div>
                    <div class="eb-row">
                        <span class="text-gray-500">Descripción</span>
                        <span class="font-medium text-right">{{ $paquete->descripcion }}</span>
                    </div>
                    <div class="eb-row">
                        <span class="text-gray-500">Costo de almacenaje</span>
                        <span class="eb-mono font-semibold text-right" style="color:#e8a33d;">Bs. {{ number_format($paquete->costo_almacenaje, 2) }}</span>
                    </div>
                </div>

                @if ($paquete->estado === 'pendiente')
                    <div class="border-t border-white/10 pt-4">
                        <p class="eb-eyebrow mb-2">Confirma el celular del destinatario para entregar</p>
                        <div class="flex gap-2">
                            <input
                                type="text"
                                wire:model="telefonoVerificacion"
                                placeholder="Celular del destinatario"
                                class="fi-input flex-1 rounded-lg border-0 ring-1 ring-white/10 bg-black/20 px-4 py-3 focus:ring-2 focus:ring-success-500 transition"
                            >
                            <x-filament::button wire:click="confirmarEntrega" color="success" size="lg" icon="heroicon-o-check-circle">
                                Confirmar entrega
                            </x-filament::button>
                        </div>
                    </div>
                @endif
            </div>
        @endif
    </div>
</x-filament-panels::page>
