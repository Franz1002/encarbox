<?php

namespace Tests\Feature;

use App\Filament\Resources\SolicitudVendedorResource;
use App\Filament\Resources\SolicitudVendedorResource\Pages\ListSolicitudesVendedor;
use App\Filament\Resources\VendedorResource\Pages\ListVendedores;
use App\Models\Bitacora;
use App\Models\SolicitudVendedor;
use App\Models\Vendedor;
use App\Notifications\AvisoPanel;
use App\Services\Avisos\AvisosPanel;
use App\Services\SolicitudesVendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Quien pide ser vendedor desde el sitio y «Nuevo vendedor» en el panel (27 de noviembre, a pedido de Franz): la
 * solicitud llega a la campana, el personal la verifica y la aprueba (se crea su enlace) o la rechaza.
 */
class SolicitudesVendedorTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function datos(array $cambios = []): array
    {
        return $cambios + [
            'nombre' => 'Ana Rojas',
            'tienda' => 'Tienda Sol',
            'telefono' => '7000 0099',
            'que_vende' => 'Ropa de niños',
            'red_social' => 'facebook.com/tiendasol?ref=share',
            'zona' => 'Cala Cala',
            'acepto' => '1',
        ];
    }

    public function test_el_formulario_esta_en_la_pagina_de_vendedores(): void
    {
        $this->get('/vendedores')
            ->assertOk()
            ->assertSee('Quiero ser vendedor')
            ->assertSee('Enviar mi solicitud')
            ->assertSee(route('vendedores.solicitud'), false);
    }

    public function test_una_solicitud_llega_a_la_campana_de_quienes_registran(): void
    {
        $caja = $this->usuario('cajero');
        $repartidor = $this->usuario('repartidor');

        $this->post(route('vendedores.solicitud'), $this->datos())
            ->assertRedirect(route('vendedores') . '#quiero-ser-vendedor')
            ->assertSessionHas('solicitud_enviada', ['nombre' => 'Ana', 'telefono' => '70000099']);

        $solicitud = SolicitudVendedor::sole();
        $this->assertSame(['Ana Rojas', 'Tienda Sol', '+59170000099', 'pendiente'], [$solicitud->nombre, $solicitud->tienda, $solicitud->telefono, $solicitud->estado]);
        // Su página, sin lo que agrega la app al compartirla
        $this->assertSame('https://facebook.com/tiendasol', $solicitud->red_social);

        $aviso = $caja->unreadNotifications()->where('type', AvisoPanel::class)->sole();
        $this->assertSame('Nueva solicitud de vendedor', $aviso->data['title']);
        $this->assertSame(0, $repartidor->notifications()->count());

        // La página dice que llegó
        $this->followingRedirects()->post(route('vendedores.solicitud'), $this->datos(['telefono' => '70000088']))
            ->assertSee('¡Gracias, Ana!')
            ->assertSee('Te escribiremos al 70000088');
    }

    public function test_lo_mal_escrito_no_se_guarda(): void
    {
        $this->post(route('vendedores.solicitud'), $this->datos(['telefono' => '123', 'red_social' => 'https://otrositio.com/tienda', 'acepto' => null]))
            ->assertSessionHasErrors(['telefono', 'red_social', 'acepto'], null, 'solicitud');

        $this->assertSame(0, SolicitudVendedor::count());
    }

    public function test_un_robot_que_llena_el_campo_escondido_no_guarda_nada(): void
    {
        $this->post(route('vendedores.solicitud'), $this->datos(['sitio_web' => 'http://spam.example']))
            ->assertSessionHas('solicitud_enviada');

        $this->assertSame(0, SolicitudVendedor::count());
    }

    public function test_el_mismo_celular_dos_veces_es_una_sola_solicitud(): void
    {
        $caja = $this->usuario('cajero');

        $this->post(route('vendedores.solicitud'), $this->datos());
        $this->post(route('vendedores.solicitud'), $this->datos(['telefono' => '+591 70000099', 'que_vende' => 'Ropa y zapatos']));

        $this->assertSame('Ropa y zapatos', SolicitudVendedor::sole()->que_vende);
        $this->assertSame(1, $caja->notifications()->count());
    }

    public function test_solo_acepta_paginas_de_redes(): void
    {
        $this->assertSame('https://www.instagram.com/tiendasol', SolicitudesVendedor::redSocial('www.instagram.com/tiendasol'));
        $this->assertSame('https://vm.tiktok.com/abc', SolicitudesVendedor::redSocial('https://vm.tiktok.com/abc'));
        $this->assertNull(SolicitudesVendedor::redSocial('https://facebook.com.ejemplo.com/x'));
        $this->assertNull(SolicitudesVendedor::redSocial('https://usuario@facebook.com/x'));
        $this->assertNull(SolicitudesVendedor::redSocial('javascript:alert(1)'));
    }

    public function test_aprobar_crea_el_vendedor_con_su_enlace_y_apaga_el_aviso(): void
    {
        $caja = $this->usuario('cajero', ['name' => 'Diego']);
        $this->post(route('vendedores.solicitud'), $this->datos());
        $solicitud = SolicitudVendedor::sole();

        $this->actingAs($caja);
        Livewire::test(ListSolicitudesVendedor::class)
            ->assertSee('Tienda Sol')
            ->assertTableActionVisible('aprobar', $solicitud)
            ->callTableAction('aprobar', $solicitud)
            ->assertNotified('Solicitud aprobada');

        $vendedor = Vendedor::sole();
        $this->assertSame(['Tienda Sol', '+59170000099'], [$vendedor->nombre, $vendedor->telefono]);
        $this->assertSame(20, strlen($vendedor->enlace));
        $this->assertSame(['aprobada', $vendedor->id, $caja->id], [$solicitud->fresh()->estado, $solicitud->fresh()->vendedor_id, $solicitud->fresh()->revisada_por]);
        $this->assertSame('Aprobó la solicitud de Tienda Sol', Bitacora::query()->where('area', 'vendedores')->sole()->descripcion);

        AvisosPanel::apagarResueltos();
        $this->assertSame(0, $caja->unreadNotifications()->count());

        // Dos veces no
        $this->assertNull(SolicitudesVendedor::aprobar($solicitud->fresh(), $caja));
    }

    public function test_si_ya_era_vendedor_lo_une_sin_cambiarle_el_nombre(): void
    {
        $caja = $this->usuario('cajero');
        $ya = Vendedor::anotar('70000099', 'Sol Ropa');
        $this->post(route('vendedores.solicitud'), $this->datos());

        $vendedor = SolicitudesVendedor::aprobar(SolicitudVendedor::sole(), $caja);

        $this->assertTrue($vendedor->is($ya));
        $this->assertSame('Sol Ropa', $ya->fresh()->nombre);
        $this->assertSame(1, Vendedor::count());
    }

    public function test_rechazar_con_motivo_y_se_borra_a_los_30_dias(): void
    {
        $admin = $this->usuario('admin');
        $this->post(route('vendedores.solicitud'), $this->datos());
        $solicitud = SolicitudVendedor::sole();

        $this->actingAs($admin);
        Livewire::test(ListSolicitudesVendedor::class)
            ->callTableAction('rechazar', $solicitud, ['motivo' => 'No contestó'])
            ->assertNotified('Solicitud rechazada');

        $this->assertSame(['rechazada', 'No contestó'], [$solicitud->fresh()->estado, $solicitud->fresh()->motivo]);
        $this->assertSame(0, Vendedor::count());

        Carbon::setTestNow(now()->addDays(31));
        Livewire::test(ListSolicitudesVendedor::class);
        $this->assertSame(0, SolicitudVendedor::count());
    }

    public function test_el_repartidor_no_ve_las_solicitudes(): void
    {
        $this->actingAs($this->usuario('repartidor'));

        $this->get(SolicitudVendedorResource::getUrl())->assertForbidden();
    }

    public function test_nuevo_vendedor_desde_el_panel(): void
    {
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(ListVendedores::class)
            ->callAction('nuevo', ['nombre' => 'Tienda Luna', 'telefono' => '70000077'])
            ->assertHasNoActionErrors()
            ->assertNotified('Vendedor anotado');

        $this->assertSame(['Tienda Luna', '+59170000077'], [Vendedor::sole()->nombre, Vendedor::sole()->telefono]);
        $this->assertSame('Anotó al vendedor Tienda Luna', Bitacora::query()->where('area', 'vendedores')->sole()->descripcion);

        // El mismo celular, escrito de otra forma, no se repite
        Livewire::test(ListVendedores::class)
            ->callAction('nuevo', ['nombre' => 'Otra', 'telefono' => '+591 7000 0077'])
            ->assertHasActionErrors(['telefono']);
        $this->assertSame(1, Vendedor::count());
    }
}
