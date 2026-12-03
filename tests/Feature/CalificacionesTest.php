<?php

namespace Tests\Feature;

use App\Filament\Resources\CalificacionResource;
use App\Models\Calificacion;
use App\Models\Package;
use App\Services\Avisos\AvisosPanel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * «¿Cómo le fue?» (App\Services\Calificaciones): la calificación de 1 a 5 en el seguimiento de un paquete entregado,
 * una sola vez, con la reseña en Google para todos los que califican y el aviso a los administradores para 1 o 2.
 */
class CalificacionesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['encarbox.sitio.resenas_google' => 'https://g.page/r/encarbox/review']);
    }

    private function entregado(array $columnas = []): Package
    {
        return $this->paquete(['destinatario_nombre' => 'María Fernández', 'destinatario_telefono' => '+59171234567'], $columnas + [
            'estado' => 'entregado', 'fecha_entrega' => now(),
        ]);
    }

    /** Quien acertó su número y sus 4 dígitos. */
    private function entra(Package $paquete): void
    {
        $this->post('/seguimiento', ['codigo' => $paquete->codigo, 'digitos' => '4567'])->assertRedirect('/seguimiento/' . $paquete->codigo);
    }

    private function califica(Package $paquete, array $datos)
    {
        return $this->post('/seguimiento/' . $paquete->codigo . '/calificar', $datos);
    }

    public function test_con_5_estrellas_se_guarda_y_ofrece_la_resena(): void
    {
        $admin = $this->usuario('admin');
        $paquete = $this->entregado(['entregado_por' => $admin->id]);
        $this->entra($paquete);

        $this->get('/seguimiento/' . $paquete->codigo)->assertOk()->assertSee('¿Cómo le fue con su paquete?')->assertDontSee('Dejar mi reseña en Google');

        $this->califica($paquete, ['estrellas' => 5, 'comentario' => '  Muy   rápido, gracias ']) ->assertRedirect('/seguimiento/' . $paquete->codigo . '#calificar');

        $c = Calificacion::sole();
        $this->assertSame(5, $c->estrellas);
        $this->assertSame('Muy rápido, gracias', $c->comentario);
        $this->assertSame('oficina', $c->entrega);
        $this->assertSame($admin->id, $c->entregado_por);
        $this->assertSame(0, $admin->notifications()->count());

        $this->get('/seguimiento/' . $paquete->codigo)->assertOk()
            ->assertSee('¡Gracias por contarnos!')
            ->assertSee('Dejar mi reseña en Google')
            ->assertDontSee('Toque las estrellas');
    }

    public function test_con_1_estrella_avisa_a_los_administradores_y_tambien_ofrece_la_resena(): void
    {
        $admin = $this->usuario('admin');
        $caja = $this->usuario('cajero');
        $paquete = $this->entregado(['domicilio' => true]);
        $this->entra($paquete);

        $this->califica($paquete, ['estrellas' => 1, 'comentario' => 'Llegó tarde']);

        $this->assertSame('domicilio', Calificacion::sole()->entrega);
        $this->assertSame(1, $admin->notifications()->count());
        $this->assertSame(0, $caja->notifications()->count());
        $aviso = $admin->notifications()->first();
        $this->assertStringContainsString('Calificación de 1 estrella', (string) $aviso->data['title']);
        $this->assertStringContainsString('Llegó tarde', (string) $aviso->data['body']);

        // No se apaga sola: queda hasta que la ve
        AvisosPanel::apagarResueltos();
        $this->assertNull($aviso->fresh()->read_at);

        // La reseña en Google se ofrece igual: pedírsela solo a los contentos va contra las reglas de Google
        $this->get('/seguimiento/' . $paquete->codigo)->assertSee('Lo vamos a revisar para mejorar.')->assertSee('Dejar mi reseña en Google');
    }

    public function test_se_califica_una_sola_vez(): void
    {
        $paquete = $this->entregado();
        $this->entra($paquete);

        $this->califica($paquete, ['estrellas' => 4]);
        $this->califica($paquete, ['estrellas' => 1]);

        $this->assertSame(4, Calificacion::sole()->estrellas);
    }

    public function test_sin_acertar_los_datos_o_sin_entregar_no_se_califica(): void
    {
        $paquete = $this->entregado();
        $this->califica($paquete, ['estrellas' => 5])->assertNotFound();

        $esperando = $this->paquete(['destinatario_telefono' => '+59171234567']);
        $this->entra($esperando);
        $this->califica($esperando, ['estrellas' => 5])->assertRedirect();
        $this->get('/seguimiento/' . $esperando->codigo)->assertDontSee('Toque las estrellas');

        $this->assertSame(0, Calificacion::count());
    }

    public function test_las_estrellas_tienen_que_ser_de_1_a_5(): void
    {
        $paquete = $this->entregado();
        $this->entra($paquete);

        $this->califica($paquete, ['estrellas' => 9])->assertSessionHasErrors(['estrellas' => 'Elija de 1 a 5 estrellas.']);
        $this->califica($paquete, [])->assertSessionHasErrors('estrellas');
        $this->califica($paquete, ['estrellas' => 3, 'comentario' => str_repeat('a', 501)])->assertSessionHasErrors('comentario');

        $this->assertSame(0, Calificacion::count());
    }

    public function test_reportes_calificaciones_solo_para_administradores(): void
    {
        $paquete = $this->entregado();
        $this->entra($paquete);
        $this->califica($paquete, ['estrellas' => 2, 'comentario' => 'El paquete llegó golpeado']);

        $this->actingAs($this->usuario('admin'))->get(CalificacionResource::getUrl('index'))
            ->assertOk()
            ->assertSee('El paquete llegó golpeado')
            ->assertSee('Promedio: 2,0 de 5');

        $this->actingAs($this->usuario('cajero'))->get(CalificacionResource::getUrl('index'))->assertForbidden();
    }
}
