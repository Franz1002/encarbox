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
        // La vista previa de la tarifa. Al tocar un punto: su ruta por las calles desde la oficina, dibujada, y en el
        // punto "4,3 km por calle · Bs 20", con los tramos que están escritos (lo calcula el servidor:
        // ZonasDomicilio::probar). Los anillos de referencia (uno por tramo, en línea recta) son opcionales: la
        // casilla "Ver zonas de precio", apagada al abrir (lo pidió Franz el 17 de noviembre)
        window.zonasDomicilio = function (cfg) {
            let mapa = null;
            let zonas = cfg.zonas;
            let ultimo = null;      // el último punto tocado
            let recorrido = null;   // su ruta por calle, para no pedirla de nuevo al cambiar un tramo
            let pedido = 0;

            // Al abrir se ve hasta el último anillo (la cobertura), aunque los anillos estén apagados
            const anillos = zonas.anillos || [];
            const radio = anillos.length ? anillos[anillos.length - 1].hasta_km : null;

            return {
                punto: null,
                verZonas: false,

                init() {
                    MapaEncarbox.crear(this.$refs.mapa, {
                        datos: cfg.datos,
                        oficina: cfg.oficina,
                        anillos: [],
                        fuera: zonas.fuera_de_zona,
                        cobertura: zonas.cobertura_km,
                        radio: radio,
                        alTocar: (ll) => this.probar(ll),
                    }).then((m) => {
                        mapa = m;
                        this.dibujarZonas();
                        this.$watch('verZonas', () => this.dibujarZonas());
                        // Al cambiar un tramo (al salir del campo), los anillos y el precio del punto se recalculan con lo escrito
                        this.$wire.$watch('data', () => this.redibujar());
                    });
                },

                dibujarZonas() {
                    if (!mapa) return;
                    mapa.anillos(this.verZonas ? zonas.anillos : [], zonas.fuera_de_zona, zonas.cobertura_km);
                },

                async redibujar() {
                    if (!mapa) return;
                    const z = await this.$wire.vistaPrevia();
                    if (!mapa || !z) return;
                    zonas = z;
                    this.dibujarZonas();
                    if (ultimo) this.probar(ultimo, false);
                },

                // nuevo: un punto recién tocado, que pide su ruta. Sin él (cambió un tramo) solo se recalcula el precio
                async probar(ll, nuevo = true) {
                    const n = ++pedido;
                    const i = mapa.info(ll);

                    if (nuevo) {
                        ultimo = ll;
                        recorrido = null;
                        mapa.punto(ll, 'Calculando la ruta…', false);
                        this.punto = {
                            calle: 'Calculando la distancia por calle…',
                            como: '',
                            precio: '…',
                            nota: '',
                            cerca: i.cerca ? i.cerca.nombre : 'Sin barrio cercano',
                            tipo: i.cerca ? i.cerca.tipo + ' a ' + i.cerca.metros + ' m' : '',
                        };
                    }

                    let r = null;
                    try { r = await this.$wire.probar(ll.lat, ll.lng, nuevo); } catch (e) { r = null; }
                    // Si mientras tanto tocó otro punto, esta respuesta ya no sirve
                    if (n !== pedido || !mapa) return;

                    if (!r || !r.ok) {
                        const motivo = r ? 'Fuera de Cochabamba' : 'No se pudo calcular';
                        mapa.punto(ll, motivo, false);
                        this.punto.calle = motivo;
                        this.punto.como = r ? '' : 'Vuelve a tocar el punto.';
                        this.punto.precio = '—';
                        this.punto.nota = '';
                        return;
                    }

                    if (nuevo) recorrido = Array.isArray(r.recorrido) && r.recorrido.length > 1 ? r.recorrido : null;

                    const km = MapaEncarbox.km(r.km_calle);
                    const fuera = r.fuera_de_zona === 'sin_cobertura' ? 'sin cobertura' : 'a coordinar';
                    const precio = r.precio === null ? fuera : MapaEncarbox.bs(r.precio);

                    if (r.por_calle) {
                        this.punto.calle = km + ' por calle';
                        const partes = [];
                        if (r.minutos) partes.push('Unos ' + r.minutos + ' min en auto');
                        if (recorrido) partes.push(partes.length ? 'por la ruta del mapa' : 'Por la ruta del mapa');
                        this.punto.como = partes.join(', ');
                    } else {
                        // La estimación sale de la línea recta: es la que se dibuja
                        this.punto.calle = 'Unos ' + km + ' por calle (estimado)';
                        this.punto.como = (r.clave ? 'No se pudo calcular la ruta' : 'Falta la clave de openrouteservice')
                            + ': ' + MapaEncarbox.km2(i.metros) + ' en línea recta, por el factor de calle.';
                    }
                    this.punto.precio = r.precio === null ? fuera.charAt(0).toUpperCase() + fuera.slice(1) : precio;
                    this.punto.nota = r.tramo_texto || ('Más lejos que el último tramo (' + MapaEncarbox.km(zonas.cobertura_km) + ')');

                    // En el punto, lo que cuenta para el precio: los km por calle
                    mapa.punto(ll, (r.por_calle ? '' : 'Unos ') + km + ' por calle · ' + precio, recorrido || !r.por_calle);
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