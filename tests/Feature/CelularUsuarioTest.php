<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\MiCuenta;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Cada cuenta, su propio celular (plan del 17 de noviembre): obligatorio en Usuarios y sin repetir. */
class CelularUsuarioTest extends TestCase
{
    use RefreshDatabase;

    private function crear(array $datos)
    {
        return Livewire::test(CreateUser::class)
            ->fillForm($datos + [
                'name' => 'Cuenta nueva',
                'email' => 'nueva@ejemplo.invalid',
                'password' => 'una-clave-larga',
                'rol' => 'repartidor',
                'activo' => true,
            ])
            ->call('create');
    }

    public function test_se_guarda_como_en_los_paquetes_y_se_muestra_con_ocho_digitos(): void
    {
        $this->actingAs($this->usuario('admin'));

        $this->crear(['celular' => '7123 4567'])->assertHasNoFormErrors();

        $nueva = User::where('email', 'nueva@ejemplo.invalid')->sole();
        $this->assertSame('+59171234567', $nueva->celular);

        Livewire::test(ListUsers::class)->assertSee('71234567');
        Livewire::test(EditUser::class, ['record' => $nueva->getRouteKey()])->assertFormSet(['celular' => '71234567']);
    }

    public function test_es_obligatorio_y_tiene_que_ser_un_numero(): void
    {
        $this->actingAs($this->usuario('admin'));

        $this->crear(['celular' => ''])->assertHasFormErrors(['celular' => 'required']);
        $this->crear(['celular' => '123'])->assertHasFormErrors(['celular']);
        $this->assertFalse(User::where('email', 'nueva@ejemplo.invalid')->exists());
    }

    public function test_no_se_repite_entre_cuentas(): void
    {
        $this->actingAs($this->usuario('admin'));
        $otra = $this->usuario('cajero', ['celular' => '+59171234567']);

        // Escrito de otra forma, es el mismo número
        $this->crear(['celular' => '+591 7123-4567'])->assertHasFormErrors(['celular']);

        // La misma cuenta lo conserva al guardar
        Livewire::test(EditUser::class, ['record' => $otra->getRouteKey()])
            ->fillForm(['name' => 'Caja con otro nombre'])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('+59171234567', $otra->fresh()->celular);
    }

    public function test_cada_persona_ve_el_suyo_en_mi_cuenta(): void
    {
        $this->actingAs($this->usuario('repartidor', ['celular' => '+59176543210']));
        Livewire::test(MiCuenta::class)->assertSee('76543210');

        $this->actingAs($this->usuario('cajero'));
        Livewire::test(MiCuenta::class)->assertSee('Falta: pídeselo a un administrador');
    }
}
