<?php

namespace Tests\Feature;

use App\Console\Commands\DemoReiniciar;
use App\Filament\Pages\Auth\IniciarSesion;
use App\Filament\Pages\Auth\MiCuenta;
use App\Filament\Pages\SimularCliente;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\User;
use App\Models\WhatsappMensaje;
use App\Services\Avisos\AvisosCelular;
use App\Services\TicketTermico;
use App\Services\WhatsApp\CloudApi;
use App\Support\Demo;
use App\Support\EstadoDomicilio;
use App\Support\TicketEnTexto;
use Database\Seeders\DemoSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * La demo (24 de noviembre, a pedido de Franz: para capacitar y para su currículum): con DEMO=true, en una copia
 * aparte, se entra con un botón por rol, nada sale a clientes de verdad (los WhatsApp y los tickets se muestran en la
 * pantalla) y hay una pantalla para hacer de cliente. Sin DEMO, nada de eso existe.
 */
class DemoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cuentasDemo(): void
    {
        foreach (Demo::CUENTAS as $rol => $datos) {
            $this->usuario($rol, $datos);
        }
    }

    public function test_fuera_de_la_demo_no_hay_nada_de_la_demo(): void
    {
        $this->cuentasDemo();

        $this->get('/admin/login')->assertOk()->assertDontSee('Entra como')->assertDontSee('eb-demo-franja', false);
        Livewire::test(IniciarSesion::class)->call('entrarComo', 'admin')->assertStatus(404);
        $this->assertGuest();

        $this->actingAs($this->usuario('admin'));
        $this->get(SimularCliente::getUrl())->assertForbidden();
        $this->get(route('filament.admin.demo.ticket', str_repeat('a', 16)))->assertNotFound();
        $this->assertNull($this->get('/')->headers->get('X-Robots-Tag'));
    }

    public function test_demo_reiniciar_no_borra_nada_fuera_de_la_demo(): void
    {
        $this->paquete();

        $this->artisan(DemoReiniciar::class, ['--si' => true])
            ->expectsOutputToContain('No se borró nada')
            ->assertFailed();

        $this->assertSame(1, Package::query()->count());
    }

    public function test_en_la_demo_se_entra_con_el_boton_de_cada_rol(): void
    {
        config(['encarbox.demo' => true]);
        $this->cuentasDemo();

        $this->get('/admin/login')->assertOk()->assertSee('Entra como')->assertSee('Repartidor');

        Livewire::test(IniciarSesion::class)->call('entrarComo', 'cajero')->assertRedirect();
        $this->assertAuthenticatedAs(Demo::cuenta('cajero'));

        // Un rol que no existe no entra
        auth()->logout();
        Livewire::test(IniciarSesion::class)->call('entrarComo', 'inventado')->assertNotified('La demo todavía no tiene sus datos');
        $this->assertGuest();
    }

    public function test_en_la_demo_whatsapp_no_sale_a_meta_y_se_muestra(): void
    {
        config(['encarbox.demo' => true]);
        $this->actingAs($this->usuario('cajero'));

        // Http::preventStrayRequests está puesto: si saliera a Meta, la prueba fallaría
        app(CloudApi::class)->enviarTexto('+59170000001', 'Hola, su paquete está listo.');
        app(CloudApi::class)->enviarBotones('+59170000001', '¿Lo recoge?', ['RECOJO:1' => 'Sí, lo recojo']);

        $this->assertSame(2, WhatsappMensaje::query()->where('estado', 'delivered')->count());
        $this->assertStringStartsWith('wamid.demo.', (string) WhatsappMensaje::query()->value('wamid'));
        $this->assertSame('image/png', app(CloudApi::class)->descargarMedia('demo-x')['mime']);

        $this->assertSame("¿Lo recoge?\n[Botón: Sí, lo recojo]", Demo::textoDelMensaje(WhatsappMensaje::query()->latest('id')->first()->payload));
    }

    public function test_en_la_demo_el_ticket_se_muestra_como_en_el_papel(): void
    {
        config(['encarbox.demo' => true, 'encarbox.impresion' => 'directa']);
        $this->actingAs($caja = $this->usuario('cajero', ['name' => 'Diego Mamani']));
        $paquete = $this->paquete(['destinatario_nombre' => 'María Fernández', 'registrado_por' => $caja->id]);

        TicketTermico::imprimir(collect([$paquete]));

        $id = Demo::ultimoTicket();
        $this->assertNotNull($id);
        $texto = TicketEnTexto::texto(Demo::ticketGuardado($id)['bytes']);
        $this->assertStringContainsString('ENCARBOX', $texto);
        $this->assertStringContainsString('María Fernández', $texto);
        $this->assertStringContainsString($paquete->codigo, $texto);
        $this->assertStringContainsString('[talón]', $texto);

        $this->get(route('filament.admin.demo.ticket', $id))
            ->assertOk()
            ->assertSee('María Fernández')
            ->assertSee('data:image/png;base64', false)
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_el_lector_de_tickets_entiende_los_comandos_de_la_impresora(): void
    {
        $bytes = "\x1b@\x1ba\x01\x1bE\x01Almacenaje d\xa1as\n\x1bE\x00\x1d!\x11ENB-K3A7UV\n"
            . "\x1d(k\x0d\x00" . "1P0ENB-K3A7UV" . "\x1d(k\x03\x001Q0" . "\x1bd\x02\x1dVA\x03";

        $renglones = TicketEnTexto::renglones($bytes);

        $this->assertSame('centro', $renglones[0]['alinear']);
        $this->assertSame(['texto' => 'Almacenaje días', 'negrita' => true, 'grande' => false, 'chica' => false], $renglones[0]['partes'][0]);
        $this->assertTrue($renglones[1]['partes'][0]['grande']);
        $this->assertSame(['tipo' => 'qr', 'alinear' => 'centro', 'contenido' => 'ENB-K3A7UV'], $renglones[2]);
        $this->assertSame('corte', end($renglones)['tipo']);
    }

    public function test_hacer_de_cliente_pide_el_domicilio_como_por_whatsapp(): void
    {
        config(['encarbox.demo' => true]);
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete();

        $pagina = Livewire::test(SimularCliente::class)
            ->assertSee('Quiero domicilio')
            ->set('paquete', $paquete->id)
            ->call('tocar', 'DOMICILIO');
        $this->assertSame('esperando_ubicacion', $paquete->fresh()->domicilio_estado);

        $pagina->call('ubicacion');
        $this->assertSame('esperando_referencia', $paquete->fresh()->domicilio_estado);

        $pagina->set('referencia', 'Casa de rejas verdes')->call('escribirReferencia');
        $this->assertSame('solicitado', $paquete->fresh()->domicilio_estado);
        $this->assertTrue($paquete->fresh()->domicilio);

        // El sistema le respondió a cada paso, sin salir a Meta
        $this->assertGreaterThanOrEqual(3, WhatsappMensaje::query()->where('direccion', 'saliente')->where('estado', 'delivered')->count());
    }

    public function test_hacer_de_cliente_manda_el_comprobante(): void
    {
        config(['encarbox.demo' => true]);
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete([], ['domicilio' => true, 'domicilio_estado' => 'solicitado', 'domicilio_lat' => -17.38, 'domicilio_lng' => -66.15]);
        \App\Services\CobroDomicilio::cobrar($paquete, 15);

        Livewire::test(SimularCliente::class)->set('paquete', $paquete->id)->call('comprobante');

        $this->assertSame(EstadoDomicilio::POR_CONFIRMAR, EstadoDomicilio::enMapa($paquete->fresh()));
        $this->assertTrue(\App\Services\ComprobantePago::guardado($paquete->fresh()));
    }

    public function test_hacer_de_cliente_es_solo_de_quienes_atienden(): void
    {
        config(['encarbox.demo' => true]);
        $this->actingAs($this->usuario('repartidor'));

        $this->get(SimularCliente::getUrl())->assertForbidden();
    }

    public function test_las_cuentas_de_la_demo_no_se_cambian_desde_el_panel(): void
    {
        config(['encarbox.demo' => true]);
        $this->cuentasDemo();
        $caja = Demo::cuenta('cajero');
        $this->actingAs(Demo::cuenta('admin'));

        $this->assertTrue($caja->protegidaPara(Demo::cuenta('admin')));

        try {
            $caja->update(['activo' => false]);
            $this->fail('La cuenta de la demo se pudo desactivar');
        } catch (AuthorizationException) {
            $this->assertTrue($caja->fresh()->activo);
        }

        // Su propia contraseña tampoco: la usan todos los que entran con ese botón
        $this->actingAs($caja);
        Livewire::test(MiCuenta::class)->assertDontSee('Cambiar contraseña')->call('save')->assertForbidden();

        // Ni los avisos al celular: le llegarían a todos los que usan la cuenta
        $this->assertFalse(AvisosCelular::puedeRecibir($caja));
    }

    public function test_la_demo_no_va_a_los_buscadores(): void
    {
        config(['encarbox.demo' => true]);

        $this->get('/')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow')->assertSee('eb-demo-franja', false);
    }

    public function test_los_datos_de_ejemplo_traen_cada_estado_del_mapa(): void
    {
        config(['encarbox.demo' => true]);
        Carbon::setTestNow('2026-11-23 15:00:00');

        (new DemoSeeder())->run();
        Carbon::setTestNow('2026-11-23 15:00:00');

        foreach (array_keys(Demo::CUENTAS) as $rol) {
            $this->assertNotNull(Demo::cuenta($rol), "Falta la cuenta de {$rol}");
        }

        $estados = Package::query()->where('estado', 'pendiente')->where('domicilio', true)->get()
            ->map(fn (Package $p): string => EstadoDomicilio::enMapa($p))->unique()->sort()->values()->all();

        $this->assertSame(['en_ruta', 'esperando_pago', 'no_estaba', 'por_confirmar', 'programado', 'solicitado', 'vencido'], $estados);
        $this->assertGreaterThan(0, Package::query()->where('estado', 'entregado')->count());
        $this->assertGreaterThan(0, Movimiento::query()->count());
        $this->assertSame(1, \App\Services\PaquetesSinRecoger::cuantos());
        $this->assertTrue(\App\Services\Casilleros::armados());
        $this->assertTrue(\App\Services\QrCobro::existe());
        // Todos los celulares de clientes son inventados y distintos
        $this->assertSame(Package::query()->count(), Package::query()->distinct()->count('destinatario_telefono'));
    }

    public function test_los_datos_de_ejemplo_no_se_cargan_fuera_de_la_demo(): void
    {
        $this->expectException(\RuntimeException::class);

        (new DemoSeeder())->run();
    }
}
