<x-filament-panels::page>
    <div class="space-y-4">

        {{-- Arqueo del día --}}
        <div class="eb-card eb-card-accent flex items-center justify-between flex-wrap gap-4">
            <div>
                <p class="text-sm font-medium">Arqueo del día de hoy</p>
                <p class="eb-mono text-xs text-gray-500 mt-1">{{ now()->format('d / m / Y') }}</p>
            </div>
            <div class="flex gap-2">
                <x-filament::button wire:click="arqueoDeHoy" icon="heroicon-o-document-arrow-down">
                    Descargar PDF
                </x-filament::button>
                <x-filament::button wire:click="arqueoDeHoyExcel" color="gray" icon="heroicon-o-table-cells">
                    Descargar Excel
                </x-filament::button>
            </div>
        </div>

        {{-- Reporte por rango --}}
        <div class="eb-card space-y-5">
            <p class="text-sm font-medium">Reporte por rango de fechas</p>

            <div class="flex flex-wrap gap-3 items-end">
                <div>
                    <label class="eb-eyebrow block mb-1.5">Desde</label>
                    <input type="date" wire:model="desde" class="fi-input eb-mono rounded-lg border-0 ring-1 ring-white/10 bg-black/20 px-3 py-2 text-sm focus:ring-2 focus:ring-primary-500 transition">
                </div>
                <div>
                    <label class="eb-eyebrow block mb-1.5">Hasta</label>
                    <input type="date" wire:model="hasta" class="fi-input eb-mono rounded-lg border-0 ring-1 ring-white/10 bg-black/20 px-3 py-2 text-sm focus:ring-2 focus:ring-primary-500 transition">
                </div>
                <x-filament::button wire:click="generar" color="gray" icon="heroicon-o-arrow-path">
                    Ver resumen
                </x-filament::button>
            </div>

            {{-- Ledger de resumen --}}
            <div class="eb-ledger eb-fade-in border-t border-white/10 pt-4" wire:key="resumen-{{ $totalPaquetes }}-{{ $totalRecaudado }}">
                <div>
                    <p class="eb-eyebrow mb-1.5">Total paquetes</p>
                    <p class="eb-ledger-value">{{ $totalPaquetes }}</p>
                </div>
                <div>
                    <p class="eb-eyebrow mb-1.5">Recaudado</p>
                    <p class="eb-ledger-value" style="color:#e8a33d;">Bs {{ number_format($totalRecaudado, 2) }}</p>
                </div>
                <div>
                    <p class="eb-eyebrow mb-1.5">Entregados</p>
                    <p class="eb-ledger-value" style="color:#7fae87;">{{ $totalEntregados }}</p>
                </div>
                <div>
                    <p class="eb-eyebrow mb-1.5">Pendientes</p>
                    <p class="eb-ledger-value">{{ $totalPendientes }}</p>
                </div>
            </div>

            <div class="flex gap-2 pt-1 border-t border-white/10 pt-4">
                <x-filament::button wire:click="descargarRangoPdf" icon="heroicon-o-document-arrow-down">
                    Descargar PDF
                </x-filament::button>
                <x-filament::button wire:click="descargarRangoExcel" color="gray" icon="heroicon-o-table-cells">
                    Descargar Excel
                </x-filament::button>
            </div>
        </div>
    </div>
</x-filament-panels::page>
