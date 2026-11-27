<?php

namespace Database\Seeders;

use App\Models\Movimiento;
use App\Models\Package;
use App\Models\PosicionRepartidor;
use App\Models\User;
use App\Models\Vendedor;
use App\Models\WhatsappMensaje;
use App\Services\Avisos\AvisosCelular;
use App\Services\Avisos\AvisosPanel;
use App\Services\Casilleros;
use App\Services\CobroDomicilio;
use App\Services\ComprobantePago;
use App\Services\Incidencias;
use App\Services\PaquetesSinRecoger;
use App\Services\QrCobro;
use App\Services\PedidosVendedor;
use App\Services\Recojos;
use App\Services\TarifaDomicilio;
use App\Services\WhatsApp\CloudApi;
use App\Services\WhatsApp\Conversaciones;
use App\Support\Demo;
use Carbon\CarbonInterface;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Los datos inventados de la demo (App\Support\Demo), para que al entrar ya haya de todo: paquetes en la oficina (uno
 * con 7 días sin recoger), domicilios en cada estado del mapa (por cobrar, esperando el pago, con el comprobante por
 * confirmar, pagados para hoy y mañana, en camino, "no estaba", vencido), entregas de los últimos días con su caja,
 * vendedores con un recojo, incidencias, conversaciones de WhatsApp, el QR de cobro y el mueble de casilleros armado.
 *
 * Lo corre `php artisan demo:reiniciar`, que antes deja la base vacía. Nunca fuera de la demo: los celulares son
 * inventados, pero los paquetes contarían en la caja de verdad.
 *
 * Para que cada cosa quede como en el sistema, se hace con los mismos servicios (cobrar, confirmar el pago, armar los
 * casilleros…), "en" el momento en que habría pasado (Carbon::setTestNow): así las fechas, los vencimientos y la
 * bitácora salen solos.
 */
class DemoSeeder extends Seeder
{
    /** Los repartidores: el de la cuenta de la demo y otro más, para que el mapa y el reporte comparen. */
    private User $admin;

    private User $caja;

    private User $carlos;

    private User $rosa;

    private CarbonInterface $hoy;

    /**
     * Cuándo se reinicia: lo "de hoy" se cuenta hacia atrás desde aquí (hace 2 horas, hace 40 minutos), así nada queda
     * en el futuro aunque se reinicie temprano.
     */
    private CarbonInterface $ahora;

    private int $celular = 0;

    public function run(): void
    {
        if (! Demo::activo()) {
            throw new RuntimeException('Esto es solo para la demo (DEMO=true en el .env).');
        }

        $this->ahora = now()->copy();
        $this->hoy = $this->ahora->copy()->startOfDay();

        try {
            $this->cuentas();
            $this->qrDeCobro();
            Casilleros::armar(Casilleros::forma());
            $this->paquetes();
        } finally {
            Carbon::setTestNow();
        }
    }

    // ---------------------------------------------------------------------------------------------------------------

    private function cuentas(): void
    {
        foreach (Demo::CUENTAS as $rol => $datos) {
            $usuario = User::query()->create($datos + [
                // Nadie la usa: se entra con el botón del rol. Igual, una que nadie conoce
                'password' => Str::random(40),
                'activo' => true,
            ]);
            $usuario->assignRole($rol);

            if ($rol === 'admin') {
                // Así se ven también las pantallas de Seguridad (accesos y bitácora)
                $usuario->forceFill(['superusuario' => true])->saveQuietly();
            }
        }

        $this->admin = Demo::cuenta('admin');
        $this->caja = Demo::cuenta('cajero');
        $this->carlos = Demo::cuenta('repartidor');

        $this->rosa = User::query()->create([
            'name' => 'Rosa Choque',
            'email' => 'repartidora@demo.encarbox.org',
            'celular' => '+59170000104',
            'password' => Str::random(40),
            'activo' => true,
        ]);
        $this->rosa->assignRole('repartidor');
    }

    /** Un QR de cobro de ejemplo, que dice que es de la demo (así "Cobrar" puede enviarlo). */
    private function qrDeCobro(): void
    {
        $png = (new PngWriter())->write(new QrCode(data: 'DEMO ENCARBOX - QR de cobro de ejemplo, no es real', size: 600, margin: 30))->getString();
        $archivo = tempnam(sys_get_temp_dir(), 'qr-demo') . '.png';
        file_put_contents($archivo, $png);

        try {
            QrCobro::guardar(new UploadedFile($archivo, 'qr-demo.png', 'image/png', null, true), $this->hoy->copy()->addMonths(6), 'Demo');
        } finally {
            @unlink($archivo);
        }
    }

    // ---------------------------------------------------------------------------------------------------------------

    private function paquetes(): void
    {
        $tiendaSol = ['Tienda Sol', '+59170000201'];
        $modaValle = ['Moda Valle', '+59170000202'];
        $tecno = ['Tecno Cbba', '+59170000203'];
        $persona = ['Javier Arnez', '+59170000204'];

        // --- Entregados de los últimos días (con su caja) ---
        $entregas = [
            [6, 'Patricia Vega', $tiendaSol, 'Blusa', 'oficina', null],
            [5, 'Marco Antezana', $modaValle, 'Zapatos deportivos', 'domicilio', ['Pacata', -17.3718, -66.12516]],
            [4, 'Sofía Paredes', $tecno, 'Audífonos', 'oficina', null],
            [3, 'Raúl Céspedes', $tiendaSol, 'Vestido', 'domicilio', ['Cala Cala', -17.36898, -66.16373]],
            [2, 'Natalia Rivas', $persona, 'Documentos', 'oficina', null],
            [1, 'Andrés Mercado', $tecno, 'Cargador de laptop', 'domicilio', ['Sarco', -17.37881, -66.18164]],
            [1, 'Camila Soria', $modaValle, 'Chamarra', 'oficina', null],
        ];

        foreach ($entregas as [$hace, $nombre, $remitente, $que, $como, $lugar]) {
            $this->entregado($hace, $nombre, $remitente, $que, $como, $lugar);
        }

        // --- En la oficina ---
        $this->en($this->hoy->copy()->subDays(9)->setTime(10, 20), function () use ($tiendaSol): void {
            $p = $this->paquete('Carlos Mamani', $tiendaSol, 'Mochila escolar', 5, ['ubicacion' => 'A1']);
            $this->aviso($p, leido: true);
            Carbon::setTestNow($this->hoy->copy()->subDays(2)->setTime(11, 5));
            PaquetesSinRecoger::anotar($p, $this->caja);
        });

        $this->en($this->hoy->copy()->subDays(8)->setTime(16, 40), function () use ($modaValle): void {
            $this->aviso($this->paquete('Ana Choque', $modaValle, 'Pantalón jean', 3, ['ubicacion' => 'A1']), leido: true);
        });

        $this->en($this->hoy->copy()->subDays(3)->setTime(9, 15), function () use ($tecno): void {
            $p = $this->paquete('Pedro Gutiérrez', $tecno, 'Mouse inalámbrico', 3, ['ubicacion' => 'A2']);
            $this->aviso($p, leido: true);
            // Un mensaje del cliente que nadie leyó todavía, de hace un rato (se le puede responder): va a
            // Conversaciones y a la campana
            Carbon::setTestNow($this->ahora->copy()->subMinutes(40));
            $this->entra($p, 'text', 'Hola, ¿hasta qué hora atienden el sábado? Paso a recoger mi paquete.');
        });

        $this->en($this->hoy->copy()->subDay()->setTime(15, 30), function () use ($persona): void {
            $this->aviso($this->paquete('Rosa Quispe', $persona, 'Florero de vidrio', 5, ['ubicacion' => 'A3', 'fragil' => true]), leido: false);
        });

        // Un recibo de dos paquetes de hoy: el remitente pagó el almacenaje de uno al dejarlo
        $this->en($this->ahora->copy()->subHours(3), function () use ($modaValle): void {
            $uno = $this->paquete('Jorge Salinas', $modaValle, 'Polera; Gorra', 5, ['ubicacion' => 'A4', 'bultos' => 2]);
            $dos = $this->paquete('Lucía Pérez', $modaValle, 'Vestido de fiesta', 3, ['ubicacion' => 'A4', 'lote' => $uno->lote]);
            $this->pagoDelRemitente($dos, 'efectivo');
            $this->aviso($uno, leido: true);
            $this->aviso($dos, leido: false);
        });

        $this->en($this->ahora->copy()->subHours(2), function () use ($tiendaSol): void {
            $this->aviso($this->paquete('María Fernández', $tiendaSol, 'Cartera', 3, ['ubicacion' => 'A2']), leido: false);
        });

        // --- Domicilios, uno en cada estado del mapa ---
        // Pidió la entrega por WhatsApp: falta cobrarle
        $this->domicilio(2, 'Hugo Torrez', $tiendaSol, 'Licuadora', 'B1', ['Temporal', -17.35841, -66.16207, 'Al lado de la farmacia.'], function (Package $p): void {
            AvisosCelular::avisar('pedido', $p);
        });

        // Se le cobró hace un rato: espera su pago
        $this->domicilio(1, 'Silvia Rojas', $modaValle, 'Zapatos de tacón', 'B1', ['Cerro Verde', -17.41605, -66.14463, 'Casa con jardín, tocar fuerte.'], function (Package $p): void {
            Carbon::setTestNow($this->ahora->copy()->subHours(3));
            $this->cobrar($p);
        });

        // Mandó su comprobante: falta mirar el banco y confirmar
        $this->domicilio(1, 'Óscar Villarroel', $tecno, 'Teclado', 'B2', ['Hipódromo', -17.39764, -66.18364, 'A media cuadra de la cancha.'], function (Package $p): void {
            Carbon::setTestNow(now()->setTime(17, 5));
            $this->cobrar($p);
            Carbon::setTestNow(now()->addMinutes(40));
            $this->comprobante($p);
        });

        // Pagados: por entregar hoy (Carlos, el repartidor de la demo) y mañana (Rosa)
        $manana = $this->hoy->copy()->addDay();
        $manana = $manana->isSunday() ? $manana->addDay() : $manana;

        foreach ([
            ['Gabriela Zurita', 'Recoleta', -17.37558, -66.15243, 'Casa de rejas verdes.', $this->hoy, $this->carlos],
            ['Fernando Arce', 'Tupuraya', -17.37292, -66.14053, 'Frente a la tienda de barrio.', $this->hoy, $this->carlos],
            ['Daniela Camacho', 'Queru Queru', -17.37015, -66.15343, 'Edificio de 4 pisos, depto 2B.', $manana, $this->rosa],
        ] as $i => [$nombre, $barrio, $lat, $lng, $ref, $dia, $quien]) {
            $this->domicilio(1, $nombre, $i === 2 ? $modaValle : $tiendaSol, 'Encargo de ' . $barrio, 'B' . (3 + $i), [$barrio, $lat, $lng, $ref], function (Package $p) use ($dia, $quien): void {
                Carbon::setTestNow(now()->setTime(11, 0));
                $this->cobrar($p);
                Carbon::setTestNow(now()->addHour());
                $this->comprobante($p);
                Carbon::setTestNow(now()->addMinutes(20));
                CobroDomicilio::confirmarPago($p->fresh(), $dia, 'Transferencia de ejemplo');
                $p->refresh()->forceFill(['domicilio_repartidor_id' => $quien->id, 'domicilio_repartidor' => $quien->name])->save();
            });
        }

        // En camino con Carlos, que comparte su ubicación
        $this->domicilio(1, 'Elena Vargas', $tecno, 'Parlante bluetooth', 'B5', ['Aranjuez', -17.37093, -66.14706, 'Puerta de vidrio.'], function (Package $p): void {
            Carbon::setTestNow(now()->setTime(12, 0));
            $this->cobrar($p);
            Carbon::setTestNow(now()->addMinutes(30));
            $this->comprobante($p);
            CobroDomicilio::confirmarPago($p->fresh(), $this->hoy, 'Transferencia de ejemplo');
            Carbon::setTestNow($this->ahora->copy()->subMinutes(50));
            $p->refresh()->forceFill([
                'domicilio_repartidor_id' => $this->carlos->id,
                'domicilio_repartidor' => $this->carlos->name,
                'domicilio_estado' => 'en_ruta',
                'domicilio_en_ruta_at' => now(),
            ])->save();
        });

        PosicionRepartidor::query()->create(['user_id' => $this->carlos->id, 'lat' => -17.3765, 'lng' => -66.1490, 'exactitud' => 12]);

        // Ayer no estaba: volvió a la oficina
        $this->domicilio(3, 'Luis Guzmán', $persona, 'Caja de libros', 'B6', ['Sarco', -17.38, -66.179, 'Casa amarilla de dos pisos.'], function (Package $p): void {
            Carbon::setTestNow(now()->setTime(10, 0));
            $this->cobrar($p);
            $this->comprobante($p);
            CobroDomicilio::confirmarPago($p->fresh(), $this->hoy->copy()->subDay(), 'Transferencia de ejemplo');
            Carbon::setTestNow($this->hoy->copy()->subDay()->setTime(15, 20));
            $p->refresh()->forceFill([
                'domicilio_repartidor_id' => $this->carlos->id,
                'domicilio_repartidor' => $this->carlos->name,
                'domicilio_estado' => 'no_estaba',
                'domicilio_no_estaba_at' => now(),
                'domicilio_no_estaba_por' => $this->carlos->id,
            ])->save();
        });

        // Se le cobró hace más de 24 horas y no pagó
        $this->domicilio(3, 'Valeria Montaño', $modaValle, 'Perfume', 'B6', ['Valle Hermoso', -17.42581, -66.12667, 'Frente al colegio.'], function (Package $p): void {
            Carbon::setTestNow($this->hoy->copy()->subDays(2)->setTime(9, 0));
            $this->cobrar($p);
            Carbon::setTestNow($this->hoy->copy()->subDay()->setTime(9, 30));
            CobroDomicilio::vencer($p->id);
        });

        Carbon::setTestNow($this->ahora);

        $this->vendedores($tiendaSol, $tecno);
    }

    // ---------------------------------------------------------------------------------------------------------------

    /** Un paquete pendiente, registrado "ahora" por caja, con su recibo y su casillero. */
    private function paquete(string $nombre, array $remitente, string $que, float $tarifa, array $extra = []): Package
    {
        $p = Package::query()->create(array_diff_key($extra, ['lote' => 1]) + [
            'remitente_nombre' => $remitente[0],
            'remitente_telefono' => $remitente[1],
            'destinatario_nombre' => $nombre,
            'destinatario_telefono' => $this->nuevoCelular(),
            'descripcion' => $que,
            'bultos' => 1,
            'estado_recepcion' => 'buen_estado',
            'costo_almacenaje' => $tarifa,
            'estado' => 'pendiente',
            'registrado_por' => $this->caja->id,
        ]);

        $p->forceFill(['lote' => $extra['lote'] ?? 'R-' . str_pad((string) $p->id, 5, '0', STR_PAD_LEFT)])->save();
        Vendedor::anotar($remitente[1], $remitente[0]);

        return $p->fresh();
    }

    /** El aviso de WhatsApp que le llegó al destinatario al registrar (la plantilla con el PDF). */
    private function aviso(Package $p, bool $leido): void
    {
        WhatsappMensaje::query()->create([
            'package_id' => $p->id,
            'direccion' => 'saliente',
            'telefono' => ltrim((string) $p->destinatario_telefono, '+'),
            'tipo' => 'template',
            'plantilla' => (string) config('encarbox.whatsapp_plantillas.aviso_con_pdf'),
            'wamid' => 'wamid.demo.' . Str::lower(Str::random(24)),
            'estado' => $leido ? 'read' : 'delivered',
            'payload' => ['demo' => true],
        ]);
    }

    /** Un mensaje que llega del cliente (sin pasar por el webhook: solo para que esté en Conversaciones y en la campana). */
    private function entra(Package $p, string $tipo, string $texto): void
    {
        $mensaje = WhatsappMensaje::query()->create([
            'package_id' => $p->id,
            'direccion' => 'entrante',
            'telefono' => ltrim((string) $p->destinatario_telefono, '+'),
            'tipo' => $tipo,
            'contenido' => $texto,
            'wamid' => 'wamid.demo.entra.' . Str::lower(Str::random(20)),
            'estado' => 'recibido',
            'payload' => ['demo' => true],
        ]);

        AvisosPanel::mensaje($mensaje);
    }

    /** El remitente pagó el almacenaje (los primeros 7 días) al dejar el paquete, como en el registro. */
    private function pagoDelRemitente(Package $p, string $metodo): void
    {
        Movimiento::query()->create([
            'tipo' => 'registro',
            'package_id' => $p->id,
            'codigo' => $p->codigo,
            'lote' => $p->lote,
            'monto' => $p->costo_almacenaje,
            'metodo' => $metodo,
            'user_id' => $this->caja->id,
            'concepto' => 'Almacenaje (primeros 7 días): lo pagó el remitente al dejarlo',
            'calculado' => $p->costo_almacenaje,
            'modificado' => false,
        ]);

        $p->forceFill([
            'remitente_pago' => $p->costo_almacenaje,
            'remitente_pago_metodo' => $metodo,
            'almacenaje_pagado' => $p->costo_almacenaje,
        ])->save();
    }

    /**
     * Un domicilio: registrado hace $hace días, pidió la entrega por WhatsApp (el botón, su ubicación y su referencia) y
     * después pasa lo que diga $despues.
     */
    private function domicilio(int $hace, string $nombre, array $remitente, string $que, string $casillero, array $lugar, callable $despues): void
    {
        [$barrio, $lat, $lng, $referencia] = $lugar;

        $this->en($this->hoy->copy()->subDays($hace)->setTime(9, 30), function () use ($nombre, $remitente, $que, $casillero, $barrio, $lat, $lng, $referencia, $despues): void {
            $p = $this->paquete($nombre, $remitente, $que, 3, ['ubicacion' => $casillero]);
            $this->aviso($p, leido: true);

            Carbon::setTestNow(now()->addMinutes(25));
            $this->entra($p, 'button', 'Quiero domicilio');
            $this->entra($p, 'location', $lat . ',' . $lng);
            $this->entra($p, 'text', $referencia);

            $p->forceFill([
                'domicilio' => true,
                'domicilio_estado' => 'solicitado',
                'domicilio_lat' => $lat,
                'domicilio_lng' => $lng,
                'domicilio_direccion' => $barrio . '. ' . $referencia,
            ])->save();

            // Lo que escribió para pedirlo lo atendió el sistema: no queda pendiente en Conversaciones
            Conversaciones::marcarVista(ltrim((string) $p->destinatario_telefono, '+'));

            $despues($p->fresh());
        });
    }

    /** Cobrar con el precio sugerido por la distancia (estimada: la demo no pide rutas) y "enviarlo" por WhatsApp. */
    private function cobrar(Package $p): void
    {
        $precio = (float) (TarifaDomicilio::sugerir((float) $p->domicilio_lat, (float) $p->domicilio_lng)['precio'] ?? 15);
        CobroDomicilio::cobrar($p, $precio > 0 ? $precio : 15);
        CobroDomicilio::registrarEnvio($p->fresh(), 'wamid.demo.' . Str::lower(Str::random(24)));
    }

    /** El cliente mandó la foto de su comprobante (la de ejemplo de la demo). */
    private function comprobante(Package $p): void
    {
        $p = $p->fresh();
        ComprobantePago::anotar($p, 'demo-comprobante-' . Str::lower(Str::random(10)));
        ComprobantePago::bajar($p->fresh(), app(CloudApi::class));
    }

    /** Un paquete ya entregado, en la oficina o a domicilio, con lo que entró a la caja. */
    private function entregado(int $hace, string $nombre, array $remitente, string $que, string $como, ?array $lugar): void
    {
        $this->en($this->hoy->copy()->subDays($hace + 2)->setTime(10, 0), function () use ($hace, $nombre, $remitente, $que, $como, $lugar): void {
            $p = $this->paquete($nombre, $remitente, $que, 3);
            $this->aviso($p, leido: true);
            $quien = $como === 'domicilio' ? $this->carlos : $this->caja;
            $monto = 0.0;

            if ($lugar !== null) {
                [$barrio, $lat, $lng] = $lugar;
                $monto = (float) (TarifaDomicilio::sugerir($lat, $lng)['precio'] ?? 15);
                $p->forceFill([
                    'domicilio' => true,
                    'domicilio_lat' => $lat,
                    'domicilio_lng' => $lng,
                    'domicilio_direccion' => $barrio . '. Casa de ejemplo.',
                    'domicilio_monto' => $monto,
                    'domicilio_fecha' => $this->hoy->copy()->subDays($hace)->toDateString(),
                    'domicilio_pagado_at' => now(),
                    'almacenaje_pagado' => $p->costo_almacenaje,
                ])->save();

                $this->caja('registro', $p, (float) $p->costo_almacenaje, 'qr', 'Almacenaje (primeros 7 días)');
                $this->caja('domicilio', $p, $monto, 'qr', 'Entrega a domicilio (pagada por adelantado)');
            }

            Carbon::setTestNow($this->hoy->copy()->subDays($hace)->setTime(11 + $hace % 5, 15 * ($hace % 4)));

            if ($lugar === null) {
                $this->caja('registro', $p, (float) $p->costo_almacenaje, $hace % 2 ? 'efectivo' : 'qr', 'Almacenaje (primeros 7 días)');
            }

            $p->forceFill([
                'estado' => 'entregado',
                'fecha_entrega' => now(),
                'entregado_por' => $quien->id,
                'retirado_por' => $nombre,
                'dias_almacenaje' => 2,
                'domicilio_estado' => $lugar !== null ? 'entregado' : null,
                'domicilio_repartidor_id' => $lugar !== null ? $this->carlos->id : null,
                'domicilio_repartidor' => $lugar !== null ? $this->carlos->name : null,
                'entrega_lat' => $lugar !== null ? $lugar[1] + 0.0004 : null,
                'entrega_lng' => $lugar !== null ? $lugar[2] - 0.0003 : null,
                'entrega_exactitud' => $lugar !== null ? 15 : null,
            ])->save();

            if ($nombre === 'Sofía Paredes') {
                Incidencias::anotar($p, 'faltante', 'destinatario', 'La clienta dice que la caja llegó abierta y falta el cable.', [], $this->caja);
            }

            if ($nombre === 'Patricia Vega') {
                $incidencia = Incidencias::anotar($p, 'demora', 'remitente', 'Tienda Sol preguntó por qué tardaron en avisarle a su clienta.', [], $this->caja);
                Carbon::setTestNow(now()->addDay());
                Incidencias::resolver($incidencia, 'El aviso salió bien; la clienta no había visto su WhatsApp. Se le explicó a la tienda.', $this->admin);
            }
        });
    }

    private function caja(string $tipo, Package $p, float $monto, string $metodo, string $concepto): void
    {
        if ($monto <= 0) {
            return;
        }

        Movimiento::query()->create([
            'tipo' => $tipo,
            'package_id' => $p->id,
            'codigo' => $p->codigo,
            'lote' => $p->lote,
            'monto' => $monto,
            'metodo' => $metodo,
            'user_id' => $this->caja->id,
            'concepto' => $concepto,
            'calculado' => $monto,
            'modificado' => false,
        ]);
    }

    /**
     * Los vendedores: a uno ya se le envió su enlace y anotó ahí tres pedidos que todavía no trae (se traen con «Traer
     * pedidos de un vendedor» al registrar), y otro tiene un recojo para hoy, con su ubicación.
     */
    private function vendedores(array $tiendaSol, array $tecno): void
    {
        $sol = Vendedor::query()->where('telefono', $tiendaSol[1])->first();
        $sol?->forceFill(['enlace_enviado_at' => now()->subDays(2), 'enlace_enviado_por' => $this->caja->id])->save();

        if ($sol !== null) {
            foreach ([['Lorena Vargas', 'Vestido azul talla S'], ['Marcelo Gutiérrez', 'Zapatillas 42'], ['Patricia Soliz', 'Cartera negra']] as [$nombre, $queEs]) {
                PedidosVendedor::agregar($sol, ['nombre' => $nombre, 'celular' => $this->nuevoCelular(), 'que_es' => $queEs]);
            }
        }

        $tecnoCbba = Vendedor::query()->where('telefono', $tecno[1])->first();

        if ($tecnoCbba !== null) {
            Recojos::guardarUbicacion($tecnoCbba, ['lat' => -17.3852, 'lng' => -66.1571], 'Av. Heroínas casi Ayacucho, galería, tienda 14.');
            Recojos::programar($tecnoCbba, $this->hoy->toDateString(), $this->carlos->id, 'Son 3 cajas medianas. Preguntar por Don Willy.', $this->caja);
        }
    }

    /** Hace lo que pida "en" ese momento (now() devuelve esa hora mientras tanto). */
    private function en(CarbonInterface $momento, callable $hacer): void
    {
        Carbon::setTestNow($momento);
        $hacer();
        Carbon::setTestNow();
    }

    /** Celulares inventados, todos distintos: 7001 0001, 7001 0002… */
    private function nuevoCelular(): string
    {
        return '+5917001' . str_pad((string) ++$this->celular, 4, '0', STR_PAD_LEFT);
    }
}
