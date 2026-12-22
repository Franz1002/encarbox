<?php

namespace Tests\Feature;

use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Filament\Resources\PackageResource\Pages\EditPackage;
use App\Filament\Resources\VendedorResource\Pages\ListVendedores;
use App\Models\Acceso;
use App\Models\Bitacora;
use App\Models\Impresion;
use App\Models\Package;
use App\Models\Vendedor;
use App\Services\ComprobanteRemitente;
use App\Services\EnlaceVendedor;
use App\Services\TicketTermico;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Los vendedores (parte 5 del plan), como los aprobó Franz el 18 de noviembre: se reconocen por su celular de
 * remitente; cada uno tiene un enlace privado y fijo con sus paquetes de los últimos 30 días (número,
 * destinatario, estado y fecha, sin montos ni celulares), que el personal le envía desde el WhatsApp de la
 * oficina y que va como QR en su comprobante impreso y en el PDF.
 */
class VendedoresTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Un miércoles a media mañana
        Carbon::setTestNow('2026-11-18 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function deTiendaSol(array $datos = [], array $columnas = []): Package
    {
        return $this->paquete($datos + ['remitente_nombre' => 'Tienda Sol', 'remitente_telefono' => '70000099'], $columnas);
    }

    public function test_un_vendedor_se_reconoce_por_su_celular_y_tiene_su_enlace(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        $this->assertSame('+59170000099', $vendedor->telefono);
        $this->assertSame('Tienda Sol', $vendedor->nombre);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{20}$/', $vendedor->enlace);
        $this->assertSame('http://localhost/v/' . $vendedor->enlace, $vendedor->url());

        // El mismo celular escrito de otra forma es el mismo vendedor, con el mismo enlace y el nombre de ahora
        $otraVez = Vendedor::anotar('+591 7000 0099', 'Tienda Sol SRL');
        $this->assertTrue($otraVez->is($vendedor));
        $this->assertSame($vendedor->enlace, $otraVez->enlace);
        $this->assertSame('Tienda Sol SRL', $otraVez->fresh()->nombre);
        $this->assertSame(1, Vendedor::count());

        // Sin un celular válido no hay vendedor; sin nombre, se queda el de antes
        $this->assertNull(Vendedor::anotar('123', 'Nadie'));
        Vendedor::anotar('70000099', '   ');
        $this->assertSame('Tienda Sol SRL', $vendedor->fresh()->nombre);

        // Sus paquetes, por el celular
        $this->deTiendaSol();
        $this->paquete(['remitente_telefono' => '70000098']);
        $this->assertSame(1, $vendedor->paquetes()->count());

        // El enlace nunca va a un JSON
        $this->assertArrayNotHasKey('enlace', $vendedor->toArray());
    }

    public function test_la_migracion_anota_a_los_que_ya_dejaron_paquetes(): void
    {
        $this->deTiendaSol();
        $this->deTiendaSol(['remitente_nombre' => 'Tienda Sol SRL']);
        $this->paquete(['remitente_nombre' => 'Otra tienda', 'remitente_telefono' => '70000098']);

        Schema::dropIfExists('vendedores');
        (require database_path('migrations/2026_11_18_180000_create_vendedores_table.php'))->up();

        $this->assertSame(['+59170000098' => 'Otra tienda', '+59170000099' => 'Tienda Sol SRL'],
            Vendedor::query()->orderBy('telefono')->pluck('nombre', 'telefono')->all());
        $this->assertSame(2, Vendedor::query()->distinct()->count('enlace'));
    }

    public function test_al_registrar_un_recibo_queda_anotado_su_vendedor(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $pagina = Livewire::test(CreatePackage::class);
        // El formulario abre con un paquete vacío: se llena ese
        $primero = array_key_first($pagina->get('data.paquetes'));

        $pagina
            ->fillForm([
                'remitente_nombre' => 'Tienda Sol',
                'remitente_telefono' => '70000099',
                'paquetes' => [
                    $primero => [
                        'destinatario_nombre' => 'María Fernández',
                        'destinatario_telefono' => '70000001',
                        'descripcion' => 'Caja mediana',
                        'bultos' => 1,
                        'ubicacion' => 'A-1',
                        'costo_almacenaje' => 3,
                        'estado_recepcion' => 'buen_estado',
                    ],
                ],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame(1, Package::count());
        $vendedor = Vendedor::sole();
        $this->assertSame(['+59170000099', 'Tienda Sol'], [$vendedor->telefono, $vendedor->nombre]);
        $this->assertSame(1, $vendedor->paquetes()->count());

        // Si un administrador le corrige el remitente con "Editar", queda también el otro vendedor
        $this->actingAs($this->usuario('admin'));
        Livewire::test(EditPackage::class, ['record' => Package::sole()->getRouteKey()])
            ->fillForm(['remitente_nombre' => 'Tienda Luna', 'remitente_telefono' => '70000098'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(['+59170000098' => 'Tienda Luna', '+59170000099' => 'Tienda Sol'],
            Vendedor::query()->orderBy('telefono')->pluck('nombre', 'telefono')->all());
    }

    public function test_el_ticket_impreso_del_remitente_ya_no_lleva_el_qr_de_su_enlace(): void
    {
        // Desde el 20 de noviembre, a pedido de Franz, para ahorrar papel: el QR de su página va solo en el PDF del
        // comprobante que le llega por WhatsApp (la prueba de abajo)
        $paquete = $this->deTiendaSol();
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        TicketTermico::imprimir(collect([$paquete]), conTalones: false);

        $bytes = base64_decode(Impresion::sole()->datos);
        $this->assertStringContainsString('RECIBO', $bytes);
        $this->assertStringNotContainsString('VEA COMO VAN SUS PAQUETES', $bytes);
        // El QR de la impresora llevaría el texto tal cual: el enlace de su página
        $this->assertStringNotContainsString($vendedor->url(), $bytes);
    }

    public function test_el_pdf_del_comprobante_lleva_su_enlace(): void
    {
        $paquete = $this->deTiendaSol();

        $pdf = ComprobanteRemitente::pdf(ComprobanteRemitente::paquetes($paquete))->output();

        // El enlace para tocar desde el celular (el QR va como imagen)
        $this->assertStringContainsString(Vendedor::sole()->url(), $pdf);
    }

    public function test_la_pagina_muestra_sus_paquetes_de_30_dias_sin_montos_ni_celulares(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        $nuevo = $this->deTiendaSol(['destinatario_nombre' => 'Ana Rojas'], ['created_at' => now()->subDays(2)]);
        $olvidado = $this->deTiendaSol(['destinatario_nombre' => 'Luis Vargas'], ['created_at' => now()->subDays(8)]);
        $programado = $this->deTiendaSol(['destinatario_nombre' => 'Carla Mendoza'], [
            'domicilio' => true, 'domicilio_estado' => 'programado', 'domicilio_fecha' => '2026-11-19', 'domicilio_pagado_at' => now(), 'domicilio_monto' => 15,
        ]);
        $enCamino = $this->deTiendaSol(['destinatario_nombre' => 'Jorge Salinas'], [
            'domicilio' => true, 'domicilio_estado' => 'en_ruta', 'domicilio_pagado_at' => now(),
        ]);
        $entregado = $this->deTiendaSol(['destinatario_nombre' => 'Rosa Quispe'], [
            'domicilio' => true, 'domicilio_estado' => 'entregado', 'estado' => 'entregado', 'fecha_entrega' => '2026-11-17 10:30:00', 'created_at' => now()->subDays(3),
        ]);
        $noEstaba = $this->deTiendaSol(['destinatario_nombre' => 'Pedro Gutiérrez'], ['domicilio' => true, 'domicilio_estado' => 'no_estaba']);
        // Desde el 27 de noviembre, lo que todavía espera se ve aunque tenga más de 30 días (es cuando cumple el plazo de
        // custodia y se le avisa: App\Services\PlazoCustodia); lo ya entregado de hace más de 30 días, no
        $viejo = $this->deTiendaSol(['destinatario_nombre' => 'Paquete Viejo'], ['created_at' => now()->subDays(31), 'estado' => 'entregado', 'fecha_entrega' => now()->subDays(25)]);
        $esperaHace = $this->deTiendaSol(['destinatario_nombre' => 'Espera Hace Mucho'], ['created_at' => now()->subDays(40)]);
        $ajeno = $this->paquete(['destinatario_nombre' => 'De Otra Tienda', 'remitente_telefono' => '70000098']);

        $respuesta = $this->get('/v/' . $vendedor->enlace)
            ->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSee('Tienda Sol')
            ->assertSee([$nuevo->codigo, 'Ana Rojas', 'Esperando que lo recojan.', 'Recibido el 16 de noviembre'])
            ->assertSee([$olvidado->codigo, 'Lleva 8 días: puede recordarle a su cliente que lo recoja.'])
            ->assertSee([$programado->codigo, 'Entrega a domicilio', 'Ya está pagada, para el 19 de noviembre.'])
            ->assertSee([$enCamino->codigo, 'En camino', 'Lo está llevando nuestro repartidor.'])
            ->assertSee([$entregado->codigo, 'Entregado', 'A domicilio, el 17 de noviembre a las 10:30.'])
            ->assertSeeInOrder(['Por entregar', 'Entregados'])
            // Los más nuevos primero
            ->assertSeeInOrder([$nuevo->codigo, $olvidado->codigo])
            // Lo entregado de hace más de 30 días, o de otro vendedor: no
            ->assertDontSee([$viejo->codigo, 'Paquete Viejo', $ajeno->codigo, 'De Otra Tienda'])
            ->assertSee([$esperaHace->codigo, 'Espera Hace Mucho'])
            // Sin montos ni celulares. «Bs » y «Bs.», no «Bs» suelto: la ficha cifrada del contador de visitas (y el token
            // de los formularios) son letras al azar, y a veces traen «Bs» (la prueba fallaba una de cada diez veces)
            ->assertDontSee(['Bs ', 'Bs.', '15.00', '70000001', '70000099']);

        $this->assertStringContainsString('no-store', (string) $respuesta->headers->get('Cache-Control'));
        $html = (string) $respuesta->getContent();

        // Las cuentas de arriba: 3 en la oficina (con el que espera hace 40 días), 3 a domicilio, 1 entregado
        $this->assertSame(['oficina' => 3, 'domicilio' => 3, 'entregados' => 1, 'camino' => 0], EnlaceVendedor::resumen(EnlaceVendedor::paquetes($vendedor)));
        $this->assertMatchesRegularExpression('#<dt>en la oficina</dt>\s*<dd>3</dd>#', $html);
        $this->assertMatchesRegularExpression('#<dt>a domicilio</dt>\s*<dd>3</dd>#', $html);
        $this->assertMatchesRegularExpression('#<dt>entregado</dt>\s*<dd>1</dd>#', $html);

        // Lo entregado va solo en su grupo, abajo
        [$porEntregar, $entregados] = explode('data-grupo="entregados"', $html, 2);
        $this->assertStringNotContainsString($entregado->codigo, $porEntregar);
        $this->assertStringContainsString($noEstaba->codigo, $porEntregar);
        $this->assertStringContainsString($entregado->codigo, $entregados);
    }

    /**
     * Desde el 21 de diciembre, a pedido de Franz: pasados los 30 días, lo entregado desaparecía y la vendedora ya no
     * podía seguirlo. Abajo de «Mis paquetes», «Ver meses anteriores» carga solo lo que nos dejó ese mes, con los mismos
     * filtros (y «Devueltos»); las cuentas de arriba siguen siendo las de ahora.
     */
    public function test_ver_meses_anteriores_muestra_lo_que_dejo_ese_mes(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        $nuevo = $this->deTiendaSol(['destinatario_nombre' => 'Ana Rojas'], ['created_at' => now()->subDays(2)]);
        $entregadoSep = $this->deTiendaSol(['destinatario_nombre' => 'Rosa Quispe'], [
            'created_at' => '2026-09-10 11:00:00', 'estado' => 'entregado', 'fecha_entrega' => '2026-09-12 16:00:00',
        ]);
        $devueltoSep = $this->deTiendaSol(['destinatario_nombre' => 'Luis Vargas'], [
            'created_at' => '2026-09-20 09:00:00', 'estado' => 'devuelto', 'devuelto_at' => '2026-09-25 10:00:00',
        ]);
        $ajenoSep = $this->paquete(['destinatario_nombre' => 'De Otra Tienda', 'remitente_telefono' => '70000098'], ['created_at' => '2026-09-15 10:00:00']);

        // Los meses que ofrece: desde el de su primer paquete hasta este, los más nuevos primero
        $this->assertSame(['2026-11' => 'noviembre', '2026-10' => 'octubre', '2026-09' => 'septiembre'], EnlaceVendedor::meses($vendedor));

        // Sin elegir: lo de siempre, con el selector abajo
        $this->get('/v/' . $vendedor->enlace)
            ->assertOk()
            ->assertSee($nuevo->codigo)
            ->assertDontSee([$entregadoSep->codigo, $devueltoSep->codigo, 'Lo que nos dejó en'])
            ->assertSeeInOrder(['Ver meses anteriores', 'Noviembre', 'Octubre', 'Septiembre', 'Ver']);

        // Septiembre: lo suyo de ese mes, entregado y devuelto, con su filtro; ni lo de ahora ni lo de otra tienda
        $html = (string) $this->get('/v/' . $vendedor->enlace . '?mes=2026-09')
            ->assertOk()
            ->assertSee(['Lo que nos dejó en septiembre', 'Volver a los recientes'])
            ->assertSee([$entregadoSep->codigo, 'Rosa Quispe', $devueltoSep->codigo, 'Se lo devolvimos'])
            ->assertDontSee([$ajenoSep->codigo, 'De Otra Tienda'])
            ->getContent();
        // El de ahora no está en la lista. En «Mi mes», que es otra parte, sí (el reporte de noviembre)
        $this->assertStringNotContainsString($nuevo->codigo, \Illuminate\Support\Str::before($html, 'data-seccion="mes"'));

        $this->assertMatchesRegularExpression('#data-filtro="devuelto"[^>]*>\s*Devueltos <span class="ven-chip__numero">1</span>#', $html);
        $this->assertMatchesRegularExpression('#<option value="2026-09" selected#', $html);
        // Las cuentas de arriba son las de ahora: 1 en la oficina, ninguno entregado en los últimos 30 días
        $this->assertMatchesRegularExpression('#<dt>en la oficina</dt>\s*<dd>1</dd>#', $html);
        $this->assertMatchesRegularExpression('#<dt>entregados</dt>\s*<dd>0</dd>#', $html);

        // Un mes sin paquetes lo dice
        $respuesta = $this->get('/v/' . $vendedor->enlace . '?mes=2026-10')
            ->assertOk()
            ->assertSee(['Lo que nos dejó en octubre', 'No nos dejó paquetes ese mes.'])
            ->assertDontSee($entregadoSep->codigo);
        $this->assertStringNotContainsString($nuevo->codigo, \Illuminate\Support\Str::before((string) $respuesta->getContent(), 'data-seccion="mes"'));

        // Un mes que no se ofrece, o cualquier otra cosa, muestra lo de siempre
        foreach (['2026-08', '2026-13', 'septiembre', '2026-09-01'] as $valor) {
            $this->get('/v/' . $vendedor->enlace . '?mes=' . $valor)
                ->assertOk()
                ->assertSee($nuevo->codigo)
                ->assertDontSee([$entregadoSep->codigo, 'Lo que nos dejó en']);
        }
        $this->get('/v/' . $vendedor->enlace . '?mes[]=2026-09')
            ->assertOk()
            ->assertDontSee($entregadoSep->codigo);
    }

    /**
     * Desde el 27 de noviembre, a pedido de Franz (la página era larga, como una de publicidad): ordenada como una app, con
     * cuatro pestañas, los filtros de «Mis paquetes» y una cabecera simple, sin el menú del sitio.
     */
    public function test_la_pagina_va_en_pestanas_con_la_cabecera_simple(): void
    {
        $vendedor = Vendedor::anotar('70000099', "Tienda D'Sol");
        $this->deTiendaSol(['destinatario_nombre' => 'Ana Rojas']);
        $this->deTiendaSol(['destinatario_nombre' => 'José Pérez'], ['domicilio' => true, 'domicilio_estado' => 'programado', 'domicilio_pagado_at' => now()]);
        $entregado = $this->deTiendaSol(['destinatario_nombre' => 'Rosa Quispe'], ['estado' => 'entregado', 'fecha_entrega' => now()]);

        $html = (string) $this->get('/v/' . $vendedor->enlace)->assertOk()->getContent();

        // Las cuatro pestañas, cada una con su parte de la página, en el mismo orden
        foreach (['paquetes', 'pedidos', 'recojo', 'mes'] as $id) {
            $this->assertStringContainsString('href="#' . $id . '" id="pestana-' . $id . '"', $html);
            $this->assertMatchesRegularExpression('#id="' . $id . '" role="tabpanel"[^>]*data-seccion="' . $id . '"#', $html);
        }
        $this->assertMatchesRegularExpression('#Mis paquetes.*Pedidos.*Recojo.*Mi mes#s', $html);
        $this->assertStringContainsString('js/vendedor-pagina.js', $html);

        // En «Mis paquetes», los filtros con sus cuentas y cada paquete con su filtro y lo que encuentra el buscador
        $this->assertMatchesRegularExpression('#data-filtro="oficina"[^>]*>\s*En la oficina <span class="ven-chip__numero">1</span>#', $html);
        $this->assertMatchesRegularExpression('#data-filtro="domicilio"[^>]*>\s*A domicilio <span class="ven-chip__numero">1</span>#', $html);
        $this->assertMatchesRegularExpression('#data-filtro="entregado"[^>]*>\s*Entregados <span class="ven-chip__numero">1</span>#', $html);
        $this->assertStringContainsString('data-filtro="domicilio" data-texto="jose perez enb-', $html);
        $this->assertStringContainsString('data-filtro="entregado" data-texto="rosa quispe ' . strtolower($entregado->codigo) . '"', $html);

        // La cabecera simple: el logo y WhatsApp con su mensaje ya escrito; sin el menú del sitio ni los botones flotantes
        $this->assertStringContainsString('cabecera--privada', $html);
        $this->assertStringContainsString('cabecera__whatsapp" href="https://wa.me/' . config('encarbox.sitio.whatsapp')
            . '?text=' . rawurlencode("Hola, soy Tienda D'Sol. Consulto por mis paquetes.") . '"', $html);
        $this->assertStringNotContainsString('data-menu-boton', $html);
        $this->assertStringNotContainsString('class="redes"', $html);
        $this->assertStringContainsString('pie--simple', $html);

        // Las páginas del sitio siguen con su menú
        $this->get('/')->assertOk()->assertSee('data-menu-boton', false)->assertDontSee('cabecera--privada', false);
    }

    public function test_los_estados_en_palabras_del_vendedor(): void
    {
        $estado = fn (array $columnas, array $datos = []) => EnlaceVendedor::estado($this->deTiendaSol($datos, $columnas));

        $this->assertSame(['No encontramos al destinatario', 'Volvió a nuestra oficina.', 'aviso'],
            $estado(['domicilio' => true, 'domicilio_estado' => 'no_estaba']));
        $this->assertSame(['Coordinando la entrega a domicilio', 'Lo estamos coordinando con el destinatario.', 'oficina'],
            $estado(['domicilio' => true, 'domicilio_estado' => 'esperando_pago']));
        $this->assertSame(['Pasó el plazo de custodia', 'Escríbanos para ver qué hacer con él.', 'aviso'],
            $estado(['estado' => 'abandonado']));
        $this->assertSame(['Entregado', 'En la oficina, el 18 de noviembre a las 09:15.', 'entregado'],
            $estado(['estado' => 'entregado', 'fecha_entrega' => '2026-11-18 09:15:00']));
        $this->assertSame(['En la oficina', 'Esperando que lo recojan.', 'oficina'],
            $estado(['created_at' => now()->subDays(6)]));
        $this->assertSame('aviso', $estado(['created_at' => now()->subDays(7)])[2]);
    }

    public function test_cada_visita_va_al_registro_de_accesos_una_vez_cada_10_minutos(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        $this->get('/v/' . $vendedor->enlace)->assertOk();
        $this->get('/v/' . $vendedor->enlace)->assertOk();
        $visita = Acceso::sole();
        $this->assertSame(['vendedor', 'Enlace de Tienda Sol', false], [$visita->tipo, $visita->detalle, $visita->sospechoso]);

        Carbon::setTestNow(now()->addMinutes(11));
        $this->get('/v/' . $vendedor->enlace)->assertOk();
        $this->assertSame(2, Acceso::where('tipo', 'vendedor')->count());

        // El personal que la mira con su sesión del panel no cuenta
        $this->actingAs($this->usuario('cajero'));
        Carbon::setTestNow(now()->addMinutes(11));
        $this->get('/v/' . $vendedor->enlace)->assertOk();
        $this->get('/v/AAAAAAAAAAAAAAAAAAAA')->assertNotFound();
        $this->assertSame(2, Acceso::count());
    }

    public function test_un_enlace_que_no_existe_explica_como_pedir_el_suyo_y_se_anota(): void
    {
        Vendedor::anotar('70000099', 'Tienda Sol');

        $this->get('/v/AAAAAAAAAAAAAAAAAAAA')
            ->assertNotFound()
            ->assertSee('Este enlace no funciona')
            ->assertSee('Pedir mi enlace')
            // Al WhatsApp del sistema (69769192), que le contesta solo con su enlace (21 de diciembre)
            ->assertSee('https://wa.me/59169769192?text=' . rawurlencode(EnlaceVendedor::MENSAJE_PEDIR), false)
            ->assertDontSee('Tienda Sol');

        // Y en la página de vendedores del sitio, entre las preguntas
        $this->get('/vendedores')
            ->assertOk()
            ->assertSee(['Perdí el enlace de mi página. ¿Cómo lo recupero?', 'pedir mi enlace por WhatsApp'])
            ->assertSee('https://wa.me/59169769192?text=', false);

        $this->assertSame(['vendedor_fallido', false], [Acceso::sole()->tipo, Acceso::sole()->sospechoso]);

        // 5 seguidos desde una conexión: sospechoso, y dice por qué
        foreach (range(2, 5) as $vez) {
            $this->get('/v/' . str_repeat('B', 19) . $vez)->assertNotFound();
        }
        $quinto = Acceso::query()->latest('id')->first();
        $this->assertTrue($quinto->sospechoso);
        $this->assertSame('Van 5 enlaces que no existen, seguidos, desde esta conexión en la última hora.', $quinto->detalle);
        // Y no se mezclan con los del inicio de sesión ni con los del seguimiento
        $this->assertSame(0, Acceso::fallosRecientes('127.0.0.1'));

        // Con otra forma (no son 20 letras y números) ni se mira
        $this->get('/v/corto')->assertNotFound();
        $this->assertSame(5, Acceso::count());
    }

    public function test_la_lista_de_vendedores_y_enviarle_su_enlace(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $this->deTiendaSol();
        $this->deTiendaSol([], ['created_at' => now()->subDays(40)]);
        $this->deTiendaSol([], ['domicilio' => true, 'domicilio_estado' => 'solicitado']);
        $this->actingAs($caja = $this->usuario('cajero'));

        $mensaje = 'Hola, Tienda Sol. Le escribimos de Encarbox. En este enlace puede ver, cuando quiera, cómo van los paquetes que nos deja: '
            . $vendedor->url() . ' Puede tener su página en el celular como una app: al abrirla, toque «Instalar».'
            . ' Es solo para usted: por favor, no lo comparta. ¡Gracias por confiar en nosotros!';
        $this->assertSame($mensaje, EnlaceVendedor::mensaje($vendedor));
        $this->assertSame('https://wa.me/59170000099?text=' . rawurlencode($mensaje), EnlaceVendedor::enlaceWhatsapp($vendedor));

        $pagina = Livewire::test(ListVendedores::class);

        // En los últimos 30 días, 2 (el de hace 40 no cuenta); en la oficina, 2 (el que va a domicilio no)
        $fila = $pagina->instance()->getTableRecords()->firstWhere('id', $vendedor->id);
        $this->assertSame([2, 2], [(int) $fila->recientes, (int) $fila->en_oficina]);

        $pagina
            ->assertCanSeeTableRecords([$vendedor])
            ->assertSee(['2 paquetes', '2 en la oficina', 'Todavía no se le envió'])
            ->assertTableActionVisible('enviar_enlace', $vendedor)
            ->assertTableActionHidden('cambiar_enlace', $vendedor)
            ->mountTableAction('enviar_enlace', $vendedor)
            ->assertSee($mensaje)
            ->callMountedTableAction()
            ->assertNotified('Anotado: le enviaste su enlace a Tienda Sol');

        $vendedor->refresh();
        $this->assertTrue($vendedor->enlace_enviado_at->eq(now()));
        $this->assertSame($caja->id, (int) $vendedor->enlace_enviado_por);
        $this->assertSame('Se lo envió ' . $caja->name . ' el 18 de noviembre', EnlaceVendedor::enviado($vendedor));
    }

    public function test_solo_el_administrador_cambia_el_enlace(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        EnlaceVendedor::anotarEnvio($vendedor, $this->usuario('cajero'));
        $viejo = $vendedor->url();

        // Caja no lo ve, y llamarlo igual desde la consola del navegador no hace nada
        $this->actingAs($this->usuario('cajero'));
        Livewire::test(ListVendedores::class)
            ->assertTableActionHidden('cambiar_enlace', $vendedor)
            ->call('mountTableAction', 'cambiar_enlace', (string) $vendedor->getKey())
            ->call('callMountedTableAction');
        $this->assertSame($viejo, $vendedor->fresh()->url());

        $this->actingAs($this->usuario('admin'));
        Livewire::test(ListVendedores::class)
            ->assertTableActionVisible('cambiar_enlace', $vendedor)
            ->callTableAction('cambiar_enlace', $vendedor)
            ->assertNotified('Enlace cambiado');

        $vendedor->refresh();
        $this->assertNotSame($viejo, $vendedor->url());
        $this->assertNull($vendedor->enlace_enviado_at, 'hay que enviarle el nuevo');
        $this->get($viejo)->assertNotFound();
        $this->get($vendedor->url())->assertOk();

        $anotado = Bitacora::where('area', 'vendedores')->sole();
        $this->assertSame(['Cambió el enlace de Tienda Sol', ['Celular: 70000099']], [$anotado->descripcion, $anotado->lineas()]);
    }

    public function test_el_repartidor_no_ve_vendedores(): void
    {
        $this->actingAs($this->usuario('repartidor'));
        $this->get('/admin/vendedores')->assertForbidden();

        $this->actingAs($this->usuario('cajero'));
        $this->get('/admin/vendedores')->assertOk();
    }
}
