<x-filament-panels::page>
    <div class="flex gap-3 items-end mb-6">
        <div>
            <label class="text-sm font-medium block mb-1">Desde</label>
            <input type="date" wire:model="desde" class="fi-input rounded-lg border-gray-300 dark:bg-gray-800">
        </div>
        <div>
            <label class="text-sm font-medium block mb-1">Hasta</label>
            <input type="date" wire:model="hasta" class="fi-input rounded-lg border-gray-300 dark:bg-gray-800">
        </div>
        <x-filament::button wire:click="generar">
            Generar reporte
        </x-filament::button>
    </div>

    <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
        <div class="rounded-xl border border-gray-200 dark:border-gray-700 p-4">
            <p class="text-sm text-gray-500">Total paquetes</p>
            <p class="text-2xl font-bold">{{ $totalPaquetes }}</p>
        </div>
        <div class="rounded-xl border border-gray-200 dark:border-gray-700 p-4">
            <p class="text-sm text-gray-500">Recaudado</p>
            <p class="text-2xl font-bold">Bs. {{ number_format($totalRecaudado, 2) }}</p>
        </div>
        <div class="rounded-xl border border-gray-200 dark:border-gray-700 p-4">
            <p class="text-sm text-gray-500">Entregados</p>
            <p class="text-2xl font-bold text-green-600">{{ $totalEntregados }}</p>
        </div>
        <div class="rounded-xl border border-gray-200 dark:border-gray-700 p-4">
            <p class="text-sm text-gray-500">Pendientes</p>
            <p class="text-2xl font-bold text-amber-600">{{ $totalPendientes }}</p>
        </div>
    </div>
</x-filament-panels::page>