<?php

namespace Tests\Feature;

use App\Filament\Resources\SolicitudVendedorResource\Pages\ListSolicitudesVendedor;
use App\Models\SolicitudVendedor;
use App\Models\Sucursal;
use App\Models\Vendedor;
use App\Services\ProximaSucursal;
use App\Services\SolicitudesVendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * «Quillacollo, muy pronto» (22 de diciembre, a pedido de Franz): el aviso en el sitio, las tiendas que dejan su celular
 * y cómo llegan al panel; y que se apaga solo al activar la sucursal.
 */
class ProximaSucursalTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + ['nombre' => 'Rosa Quispe', 'tienda' => 'Tienda del Valle', 'telefono' => '7000 0123', 'acepto' => '1'];
    }

    private function abrir(): void
    {
        Sucursal::query()->where('nombre', 'Quillacollo')->sole()->update(['activa' => true]);
    }

    public function test_el_sitio_lo_anuncia_y_se_apaga_solo_al_abrir(): void
    {
        foreach (['/', '/vendedores'] as $ruta) {
            $this->get($ruta)->assertOk()->assertSee('Encarbox en Quillacollo')->assertSee(route('quillacollo'), false);
        }
        $this->get('/quillacollo')->assertOk()->assertSee('Muy pronto en Quillacollo')->assertSee('Quiero que me avisen');
        $this->get('/sitemap.xml')->assertSee(route('quillacollo'), false);

        $this->abrir();

        foreach (['/', '/vendedores'] as $ruta) {
            $this->get($ruta)->assertOk()->assertDontSee('Encarbox en Quillacollo')->assertDontSee(route('quillacollo'), false);
        }
        // El enlace puede haber quedado en una publicación
        $this->get('/quillacollo')->assertRedirect(route('vendedores'));
        $this->post('/quillacollo', $this->datos())->assertRedirect(route('vendedores'));
        $this->get('/sitemap.xml')->assertDontSee(route('quillacollo'), false);
        $this->assertDatabaseCount('solicitudes_vendedor', 0);
    }

    public function test_tambien_se_apaga_desde_la_configuracion(): void
    {
        config(['encarbox.sitio.proxima_sucursal' => '']);

        $this->assertNull(ProximaSucursal::cual());
        $this->get('/')->assertOk()->assertDontSee('Encarbox en Quillacollo');
    }

    public function test_una_tienda_se_anota_y_llega_a_la_campana_sin_sumar_a_las_que_faltan_revisar(): void
    {
        $caja = $this->usuario('cajero');
        $repartidor = $this->usuario('repartidor');

        $this->post('/quillacollo', $this->datos())->assertRedirect(route('quillacollo') . '#avisenme');
        $this->get('/quillacollo')->assertSee('¡Listo, Rosa!')->assertSee('70000123');

        $solicitud = SolicitudVendedor::sole();
        $this->assertSame(['en_espera', '+59170000123', 'Quillacollo'], [$solicitud->estado, $solicitud->telefono, $solicitud->sucursal->nombre]);
        $this->assertSame(0, SolicitudesVendedor::pendientes());
        $this->assertSame('Una tienda espera que abramos en Quillacollo', $caja->notifications()->sole()->data['title']);
        $this->assertSame(0, $repartidor->notifications()->count());

        // El mismo celular otra vez se pone al día, sin otro aviso
        $this->post('/quillacollo', $this->datos(['tienda' => 'Valle Moda']));
        $this->assertSame('Valle Moda', SolicitudVendedor::sole()->tienda);
        $this->assertSame(1, $caja->notifications()->count());

        // En la campana queda tres días, no meses
        $aviso = ['solicitud' => $solicitud->getKey()];
        $this->assertTrue(SolicitudesVendedor::sigueValiendo($aviso));
        Carbon::setTestNow(now()->addDays(4));
        $this->assertFalse(SolicitudesVendedor::sigueValiendo($aviso));
    }

    public function test_lo_que_falta_se_dice_y_un_robot_no_se_guarda(): void
    {
        $this->post('/quillacollo', $this->datos(['telefono' => '123', 'acepto' => null]))
            ->assertSessionHasErrorsIn('espera', ['telefono', 'acepto']);
        $this->post('/quillacollo', $this->datos(['sitio_web' => 'http://spam.example']))->assertSessionHas('espera_anotada');

        $this->assertDatabaseCount('solicitudes_vendedor', 0);
    }

    public function test_el_mensaje_cambia_el_dia_que_abre_y_se_puede_aprobar(): void
    {
        $this->post('/quillacollo', $this->datos());
        $solicitud = SolicitudVendedor::sole();
        $this->assertStringContainsString('Le avisaremos apenas abramos', SolicitudesVendedor::mensaje($solicitud));

        $admin = $this->usuario('admin');
        $this->actingAs($admin);
        Livewire::test(ListSolicitudesVendedor::class)->assertSee('Tienda del Valle')->assertSee('Espera Quillacollo')->assertSee('No se le preguntó');

        $this->abrir();
        $this->assertStringContainsString('ya abrimos en Quillacollo', SolicitudesVendedor::mensaje($solicitud->fresh()));
        Livewire::test(ListSolicitudesVendedor::class)
            ->assertSee('Avísale: ya abrió Quillacollo')
            ->callTableAction('aprobar', $solicitud);

        $this->assertSame('aprobada', $solicitud->fresh()->estado);
        $this->assertSame('Tienda del Valle', Vendedor::sole()->nombre);
    }

    public function test_al_ano_se_borran_las_que_nadie_reviso(): void
    {
        $this->post('/quillacollo', $this->datos());
        $this->post('/vendedores/solicitud', $this->datos(['telefono' => '70000124', 'que_vende' => 'Ropa']));

        Carbon::setTestNow(now()->addDays(364));
        $this->assertSame(0, SolicitudesVendedor::olvidarViejas());

        Carbon::setTestNow(now()->addDays(2));
        $this->assertSame(1, SolicitudesVendedor::olvidarViejas());
        $this->assertSame('pendiente', SolicitudVendedor::sole()->estado);
    }
}
