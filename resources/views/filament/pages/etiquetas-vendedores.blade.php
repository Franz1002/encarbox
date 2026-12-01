<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn (string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    @endphp

    @assets
        <link rel="stylesheet" href="{{ $v('css/etiquetas-vendedores.css') }}">
    @endassets

    {{-- Los mismos estilos y la misma etiqueta que el PDF: así se ve igual que en el papel --}}
    @include('pdf.parciales.etiqueta-vendedor-estilo')

    <div class="eb-etv">
        <x-filament::section>
            <x-slot name="heading">La etiqueta</x-slot>
            <x-slot name="description">
                Para regalarles a los vendedores: la llenan con lapicero, la pegan en su paquete y solo pasamos a
                recogerlo. Mide 6 × 3 cm (aquí, más grande).
            </x-slot>

            <div class="eb-etv-muestra">
                <div class="eb-etv-escala">
                    @include('pdf.parciales.etiqueta-vendedor', ['icono' => asset('img/pwa/icono-192.png')])
                </div>
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Imprimir</x-slot>
            <x-slot name="description">
                Elige el tamaño de la hoja adhesiva. Se abre la hoja en otra pestaña: imprímela desde ahí.
            </x-slot>

            <div class="eb-etv-papeles">
                @foreach ($papeles as $papel)
                    <x-filament::button tag="a" :href="$papel['url']" target="_blank" icon="heroicon-o-printer" size="lg">
                        Hoja {{ $papel['nombre'] }}
                    </x-filament::button>
                    <p class="eb-etv-detalle">{{ $papel['cuantas'] }} etiquetas · {{ $papel['medida'] }}</p>
                @endforeach
            </div>
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Cómo imprimirlas</x-slot>

            <ol class="eb-etv-pasos">
                <li>
                    La primera vez, imprime una en papel común: con una regla, cada etiqueta tiene que medir 6 × 3 cm.
                </li>
                <li>Pon en la impresora la hoja adhesiva para impresora de tinta (mate o brillante).</li>
                <li>
                    En la ventana de imprimir, el mismo tamaño de papel. El oficio (21,6 × 33 cm) puede salir como
                    «8.5 x 13»: «Legal» es más largo.
                </li>
                <li>
                    En «Escala», «Predeterminada», «Tamaño real» o 100 % (nunca «Ajustar»), y en «Copias», cuántas
                    hojas.
                </li>
                <li>Si la hoja es brillante, déjala secar unos minutos antes de tocarla.</li>
                <li>Recorta por las líneas punteadas.</li>
            </ol>
        </x-filament::section>
    </div>
</x-filament-panels::page>
