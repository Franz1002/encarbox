<div
    wire:ignore
    x-data="zonasDomicilio(@js([
        'datos' => asset('mapa/cochabamba.json'),
        'oficina' => config('encarbox.oficina'),
        'zonas' => \App\Services\TarifaDomicilio::paraMapa(),
    ]))"
>
    {{-- Los anillos van en línea recta: son solo una referencia y se ven si se piden --}}
    <label class="mb-3 inline-flex cursor-pointer select-none items-center gap-2 text-sm text-gray-950 dark:text-white">
        <x-filament::input.checkbox x-model="verZonas" />
        <span>Ver zonas de precio</span>
    </label>

    <div x-ref="mapa" class="mapa-encarbox"></div>

    <div class="mt-3 text-sm">
        <p x-show="! punto" class="text-gray-500 dark:text-gray-400">
            Toca cualquier punto del mapa para probar.
        </p>

        <dl x-show="punto" x-cloak class="grid gap-4 sm:grid-cols-3">
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Distancia</dt>
                <dd class="font-semibold text-gray-950 dark:text-white" x-text="punto?.calle"></dd>
                <dd class="text-gray-500 dark:text-gray-400" x-text="punto?.como"></dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Precio del domicilio</dt>
                <dd class="font-semibold text-gray-950 dark:text-white" x-text="punto?.precio"></dd>
                <dd class="text-gray-500 dark:text-gray-400" x-text="punto?.nota"></dd>
            </div>
            <div>
                <dt class="text-gray-500 dark:text-gray-400">Cerca de</dt>
                <dd class="font-semibold text-gray-950 dark:text-white" x-text="punto?.cerca"></dd>
                <dd class="text-gray-500 dark:text-gray-400" x-text="punto?.tipo"></dd>
            </div>
        </dl>
    </div>
</div>
