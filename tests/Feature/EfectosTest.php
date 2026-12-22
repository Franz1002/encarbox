<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Models\Package;
use App\Support\Exito;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Los efectos (3 de diciembre, a pedido de Franz): el check verde de «salió bien» al entregar y registrar
 * (App\Support\Exito con public/js/efectos.js), los números que suben en los tableros, los toques en el celular y,
 * en el seguimiento del cliente, el recorrido que se llena y el festejo de un paquete entregado.
 * El movimiento en sí se mira en el navegador: aquí, que cada parte llegue a la página.
 */
class EfectosTest extends TestCase
{
    use RefreshDatabase;

    public function test_al_entregar_sale_el_check_en_la_misma_pantalla(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $paquete = $this->paquete();

        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->set('telefonoVerificacion', '70000001')
            ->set('cobroConfirmado', true)
            ->call('confirmarEntrega')
            ->assertDispatched('eb-exito', texto: 'Entregado');

        $this->assertSame('entregado', $paquete->fresh()->estado);
        // La pantalla se queda: nada queda anotado para la próxima página
        $this->assertNull(session(Exito::SESION));
    }

    public function test_al_registrar_lo_muestra_la_lista_que_se_abre(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $this->registrar()->call('create')->assertHasNoFormErrors()->assertNotDispatched('eb-exito');

        $this->assertSame(1, Package::count());
        $this->assertSame('Registrado', session(Exito::SESION));

        // La lista de Paquetes lo deja anotado para efectos.js, que llega después (defer)
        $this->get('/admin/packages')
            ->assertOk()
            ->assertSee('window.EncarboxExitoPendiente = ', false)
            ->assertSee('js/efectos.js', false)
            ->assertSee('css/efectos.css', false);

        // Una sola vez: la página siguiente ya no lo trae
        $this->get('/admin/packages')->assertOk()->assertDontSee('window.EncarboxExitoPendiente', false);
    }

    public function test_con_otro_recibo_la_pantalla_se_queda_y_lo_muestra_ahi(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $this->registrar()->call('create', true)->assertHasNoFormErrors()->assertDispatched('eb-exito', texto: 'Registrado');

        $this->assertNull(session(Exito::SESION));
    }

    public function test_el_texto_del_check_va_como_texto_y_no_como_html(): void
    {
        $this->actingAs($this->usuario('cajero'));
        session()->flash(Exito::SESION, '</script><b>x</b>');

        $html = (string) $this->get('/admin/packages')->getContent();

        $this->assertStringNotContainsString('</script><b>x</b>', $html);
    }

    public function test_sin_sesion_no_hay_check(): void
    {
        session()->flash(Exito::SESION, 'Registrado');

        $this->get('/admin/login')->assertOk()->assertDontSee('window.EncarboxExitoPendiente', false);
    }

    public function test_el_seguimiento_de_un_entregado_trae_el_festejo_y_el_recorrido_numerado(): void
    {
        $entregado = $this->paquete(['destinatario_telefono' => '+59171234567'], ['estado' => 'entregado', 'fecha_entrega' => now()]);
        $this->post('/seguimiento', ['codigo' => $entregado->codigo, 'digitos' => '4567']);

        $this->get('/seguimiento/' . $entregado->codigo)->assertOk()
            ->assertSee('data-seg-festejo="' . $entregado->codigo . '"', false)
            ->assertSee('style="--i: 0"', false)
            ->assertSee('style="--i: 1"', false);
    }

    public function test_el_seguimiento_de_uno_en_la_oficina_no_festeja(): void
    {
        $esperando = $this->paquete(['destinatario_telefono' => '+59171234568']);
        $this->post('/seguimiento', ['codigo' => $esperando->codigo, 'digitos' => '4568']);

        $this->get('/seguimiento/' . $esperando->codigo)->assertOk()
            ->assertDontSee('data-seg-festejo', false)
            ->assertSee('style="--i: 0"', false);
    }

    public function test_los_efectos_respetan_reducir_el_movimiento(): void
    {
        // Quien tiene activado «reducir movimiento» en su celular ve todo igual, pero quieto
        $css = (string) file_get_contents(public_path('css/efectos.css'));
        $js = (string) file_get_contents(public_path('js/efectos.js'));
        $seguimiento = (string) file_get_contents(public_path('css/seguimiento.css'));
        $festejo = (string) file_get_contents(public_path('js/seguimiento.js'));

        $this->assertStringContainsString('prefers-reduced-motion: no-preference', $css);
        $this->assertStringContainsString('.eb-exito--quieto', $css);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $js);
        $this->assertMatchesRegularExpression('/prefers-reduced-motion: reduce\)\s*\{[^@]*\.seg-ruta__punto/s', $seguimiento);
        $this->assertStringContainsString('prefers-reduced-motion: reduce', $festejo);
    }

    /**
     * El menú de los tres puntos está adentro de la tarjeta con «position: fixed»: si la tarjeta se hunde (transform) al
     * tocarlo, se corre bajo el dedo y el toque cae en el paquete de abajo (pasó del 3 al 22 de diciembre).
     */
    public function test_la_tarjeta_no_se_hunde_al_tocar_sus_acciones(): void
    {
        $css = (string) file_get_contents(public_path('css/efectos.css'));

        preg_match_all('/^\s*(\.fi-ta-record\.eb-tarjeta:active[^{]*)\{\s*transform/m', $css, $reglas);
        $this->assertSame(['.fi-ta-record.eb-tarjeta:active:not(:has(.fi-ta-actions:active))'], array_map('trim', $reglas[1]));
    }

    /** El registro con un paquete, listo para «Registrar». */
    private function registrar()
    {
        $pagina = Livewire::test(CreatePackage::class);
        $clave = array_key_first($pagina->get('data.paquetes'));

        return $pagina->fillForm([
            'remitente_nombre' => 'Tienda Sol',
            'remitente_telefono' => '70000099',
            'paquetes' => [$clave => [
                'destinatario_nombre' => 'María Fernández',
                'destinatario_telefono' => '70000001',
                'descripcion' => 'Caja',
                'bultos' => 1,
                'costo_almacenaje' => 3,
                'estado_recepcion' => 'buen_estado',
                'ubicacion' => 'B4',
            ]],
        ]);
    }
}
