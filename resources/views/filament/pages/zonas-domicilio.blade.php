<x-filament-panels::page>
    @php
        // ?v= cambia cada vez que se modifica el archivo, así el navegador no usa una copia vieja
        $v = fn(string $archivo) => asset($archivo) . '?v=' . filemtime(public_path($archivo));
    @endphp

    @assets
    <link rel="stylesheet" href="{{ $v('vendor/leaflet/leaflet.css') }}">
    <link rel="stylesheet" href="{{ $v('css/mapa-encarbox.css') }}">
    <script src="{{ $v('vendor/leaflet/leaflet.js') }}"></script>
    {{-- El giro del mapa (se apaga en "Uso de mapas"). Tiene que cargar después de Leaflet y antes del mapa --}}
    @if (\App\Services\UsoMapas::giroActivo())
        <script src="{{ $v('vendor/leaflet-rotate/leaflet-rotate-src.js') }}"></script>
    @endif
    <script src="{{ $v('js/mapa-encarbox.js') }}"></script>
    <script>
        // La vista previa de la tarifa: anillos de referencia (uno por tramo) y, al tocar un punto, su distancia
        // por calle, su tramo y su precio con lo que está escrito (lo calcula el servidor: ZonasDomicilio::vistaPrevia y probar)
        window.zonasDomicilio = function (cfg) {
            let mapa = null;
            let ultimo = null;
            let pedido = 0;

            return {
                punto: null,

                init() {
                    MapaEncarbox.crear(this.$refs.mapa, {
                        datos: cfg.datos,
                        oficina: cfg.oficina,
                        anillos: cfg.zonas.anillos,
                        fuera: cfg.zonas.fuera_de_zona,
                        cobertura: cfg.zonas.cobertura_km,
                        alTocar: (ll) => this.probar(ll),
                    }).then((m) => {
                        mapa = m;
                        // Al cambiar un tramo (al salir del campo), los anillos y el punto se recalculan con lo escrito
                        this.$wire.$watch('data', () => this.redibujar());
                    });
                },

                async redibujar() {
                    if (!mapa) return;
                    const z = await this.$wire.vistaPrevia();
                    if (!mapa || !z) return;
                    mapa.anillos(z.anillos, z.fuera_de_zona, z.cobertura_km);
                    if (ultimo) this.probar(ultimo);
                },

                async probar(ll) {
                    ultimo = ll;
                    const n = ++pedido;
                    const i = mapa.info(ll);

                    mapa.punto(ll, MapaEncarbox.km2(i.metros));
                    this.punto = {
                        calle: 'Calculando la distancia por calle…',
                        recta: MapaEncarbox.km2(i.metros) + ' en línea recta',
                        precio: '…',
                        nota: '',
                        cerca: i.cerca ? i.cerca.nombre : 'Sin barrio cercano',
                        tipo: i.cerca ? i.cerca.tipo + ' a ' + i.cerca.metros + ' m' : '',
                    };

                    let r = null;
                    try { r = await this.$wire.probar(ll.lat, ll.lng); } catch (e) { r = null; }
                    // Si mientras tanto tocó otro punto, esta respuesta ya no sirve
                    if (n !== pedido || !mapa) return;

                    if (!r || !r.ok) {
                        this.punto.calle = 'Fuera de Cochabamba';
                        this.punto.precio = '—';
                        return;
                    }

                    const fuera = r.fuera_de_zona === 'sin_cobertura' ? 'Sin cobertura' : 'A coordinar';
                    const precio = r.precio === null ? fuera : MapaEncarbox.bs(r.precio);
                    this.punto.calle = r.por_calle
                        ? MapaEncarbox.km1(r.km_calle * 1000) + ' por calle' + (r.minutos ? ', unos ' + r.minutos + ' min en auto' : '')
                        : 'Unos ' + MapaEncarbox.km1(r.km_calle * 1000) + ' por calle (estimado)';
                    this.punto.precio = precio;
                    const como = r.por_calle
                        ? 'con la ruta por calle'
                        : (r.clave ? 'no se pudo calcular la ruta: es una estimación' : 'sin clave de openrouteservice: es una estimación');
                    // "Tramo de 4 a 8 km, con la ruta por calle"
                    this.punto.nota = r.tramo_texto ? r.tramo_texto + ', ' + como : como.charAt(0).toUpperCase() + como.slice(1);
                    mapa.punto(ll, precio);
                },

                destroy() {
                    pedido++;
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