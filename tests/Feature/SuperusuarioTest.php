<?php

namespace Tests\Feature;

use App\Filament\Resources\UserResource;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** La cuenta del superusuario (Franz): solo él la cambia; la marca se pone y se quita solo desde el servidor. */
class SuperusuarioTest extends TestCase
{
    use RefreshDatabase;

    public function test_otro_administrador_no_puede_cambiar_su_cuenta(): void
    {
        $franz = $this->usuario('admin', ['superusuario' => true]);
        $this->actingAs($this->usuario('admin'));

        $this->expectException(AuthorizationException::class);
        $franz->update(['email' => 'otro@example.com']);
    }

    public function test_otro_administrador_no_puede_borrarla(): void
    {
        $franz = $this->usuario('admin', ['superusuario' => true]);
        $this->actingAs($this->usuario('admin'));

        $this->expectException(AuthorizationException::class);
        $franz->delete();
    }

    public function test_el_superusuario_si_cambia_lo_suyo(): void
    {
        $franz = $this->usuario('admin', ['superusuario' => true]);
        $this->actingAs($franz);

        $franz->update(['name' => 'Franz']);

        $this->assertSame('Franz', $franz->fresh()->name);
    }

    public function test_la_marca_no_se_cambia_desde_el_panel_ni_siquiera_el_mismo(): void
    {
        $franz = $this->usuario('admin', ['superusuario' => true]);
        $this->actingAs($franz);

        // La marca no está entre los campos que llena un formulario: solo forceFill la cambia, y el modelo la frena
        $this->expectException(AuthorizationException::class);
        $franz->forceFill(['superusuario' => false])->save();
    }

    public function test_desde_la_consola_si_se_puede_marcar(): void
    {
        // Sin nadie en la sesión, como en "php artisan usuario:superusuario"
        $otro = $this->usuario('admin');
        $otro->forceFill(['superusuario' => true])->save();

        $this->assertTrue((bool) $otro->fresh()->superusuario);
    }

    public function test_en_usuarios_los_demas_no_pueden_editarla(): void
    {
        $franz = $this->usuario('admin', ['superusuario' => true]);
        $socio = $this->usuario('admin');

        $this->actingAs($socio);
        $this->assertTrue($franz->protegidaPara($socio));
        $this->assertFalse(UserResource::canEdit($franz));
        $this->assertTrue(UserResource::canEdit($this->usuario('cajero')));

        $this->actingAs($franz);
        $this->assertFalse($franz->protegidaPara($franz));
        $this->assertTrue(UserResource::canEdit($franz));
    }
}
