<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn(string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    @endphp

    @assets
    <link rel="stylesheet" href="{{ $v('vendor/leaflet/leaflet.css') }}">
    <link rel="stylesheet" href="{{ $v('css/mapa-encarbox.css') }}">
    <script src="{{ $v('vendor/leaflet/leaflet.js') }}"></script>
    <script src="{{ $v('js/mapa-encarbox.js') }}"></script>
    <script>
        window.zonasDomicilio = function (cfg) {
            let mapa = null;
            let ultimo = null;

            return {
                punto: null,

                init() {
                    MapaEncarbox.crear(this.$refs.mapa, {
                        datos: cfg.datos,
                        oficina: cfg.oficina,
                        anillos: this.$wire.data.anillos,
                        fuera: this.$wire.data.fuera_de_zona,
                        alTocar: (ll) => this.probar(ll),
                    }).then((m) => {
                        mapa = m;
                        this.$wire.$watch('data', () => this.redibujar());
                        this.redibujar();
                    });
                },

                redibujar() {
                    if (!mapa) return;
                    mapa.anillos(this.$wire.data.anillos, this.$wire.data.fuera_de_zona);
                    if (ultimo) this.probar(ultimo);
                },

                probar(ll) {
                    ultimo = ll;
                    const i = mapa.info(ll);
                    const factor = parseFloat(this.$wire.data.factor_calle) || 1.3;
                    const fuera = this.$wire.data.fuera_de_zona === 'sin_cobertura' ? 'Sin cobertura' : 'A coordinar';

                    mapa.punto(ll);
                    this.punto = {
                        distancia: MapaEncarbox.km2(i.metros) + ' en línea recta',
                        calle: 'Unos ' + MapaEncarbox.km1(i.metros * factor) + ' por calle',
                        precio: i.precio === null ? fuera : MapaEncarbox.bs(i.precio),
                        anillo: i.anillo === null ? 'Fuera de los anillos' : 'Anillo ' + i.anillo,
                        cerca: i.cerca ? i.cerca.nombre : 'Sin barrio cercano',
                        tipo: i.cerca ? i.cerca.tipo + ' a ' + i.cerca.metros + ' m' : '',
                    };
                },

                destroy() {
                    if (mapa) mapa.destruir();
                    mapa = null;
                },
            };
        };
    </script>
    @endassets

    <x-filament-panels::form wire:submit="guardar">
        {{ $this->form }}

        <x-filament-panels::form.actions :actions="$this->getFormActions()" />
    </x-filament-panels::form>
</x-filament-panels::page>