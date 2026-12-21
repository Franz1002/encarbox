<?php

namespace Tests\Feature;

use App\Filament\Resources\SucursalResource\Pages\ListSucursales;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\Bitacora;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\Sucursales;
use App\Support\Permisos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * La sucursal de cada cuenta y el administrador de sucursal (V4, parte 4a, 21 de diciembre; Franz eligió 1A y 2A): en
 * Usuarios cada cuenta tiene su sucursal; «Todas» es el administrador general (solo un administrador) y caja y los
 * repartidores siempre son de una. Un administrador de una sucursal hace todo lo del día a día, pero Usuarios, cambiar
 * Sucursales y los ajustes de empresa son solo del general.
 */
class SucursalCuentasTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $cochabamba;

    private Sucursal $quillacollo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cochabamba = Sucursal::query()->where('principal', true)->sole();
        $this->quillacollo = Sucursal::query()->where('nombre', 'Quillacollo')->sole();
    }

    private function adminDe(Sucursal $sucursal): User
    {
        $admin = $this->usuario('admin', ['name' => 'Admin de ' . $sucursal->nombre]);
        $admin->forceFill(['sucursal_id' => $sucursal->getKey()])->save();

        return $admin->fresh();
    }

    public function test_las_cuentas_de_hoy_quedan_como_estaban(): void
    {
        $admin = $this->usuario('admin');
        // Como estaban antes de la migración: sin sucursal
        $caja = $this->usuario('cajero', ['sucursal_id' => null]);
        $repartidor = $this->usuario('repartidor', ['sucursal_id' => null]);

        $this->assertSame(2, Sucursales::asignarCuentas());

        // Los administradores, en «Todas» (el general); caja y el repartidor, en Cochabamba
        $this->assertNull($admin->fresh()->sucursal_id);
        $this->assertTrue(Permisos::esAdminGeneral($admin->fresh()));
        $this->assertSame($this->cochabamba->getKey(), $caja->fresh()->sucursal_id);
        $this->assertSame($this->cochabamba->getKey(), $repartidor->fresh()->sucursal_id);
        // Correrla de nuevo no cambia nada
        $this->assertSame(0, Sucursales::asignarCuentas());
    }

    public function test_el_administrador_de_una_sucursal_no_cambia_lo_de_la_empresa(): void
    {
        $general = $this->usuario('admin');
        $deQuillacollo = $this->adminDe($this->quillacollo);

        foreach ([Permisos::USUARIOS, Permisos::CAMBIAR_AJUSTES, Permisos::SUCURSALES] as $accion) {
            $this->assertTrue(Permisos::puede($accion, $general), $accion);
            $this->assertFalse(Permisos::puede($accion, $deQuillacollo), $accion);
        }

        // Lo del día a día, sí; los ajustes los mira sin cambiarlos, como caja
        foreach ([Permisos::REGISTRAR, Permisos::COBRAR, Permisos::REPARTIR, Permisos::VER_CAJA, Permisos::VER_AJUSTES, Permisos::RESOLVER_INCIDENCIAS, Permisos::ARMAR_CASILLEROS] as $accion) {
            $this->assertTrue(Permisos::puede($accion, $deQuillacollo), $accion);
        }
        $this->assertTrue(Permisos::esAdmin($deQuillacollo));
        $this->assertFalse(Permisos::esAdminGeneral($deQuillacollo));

        // Y quienesPueden dice lo mismo
        $this->assertSame([$general->getKey()], Permisos::quienesPueden(Permisos::CAMBIAR_AJUSTES)->pluck('id')->all());
        $this->assertEqualsCanonicalizing([$general->getKey(), $deQuillacollo->getKey()], Permisos::quienesPueden(Permisos::COBRAR)->pluck('id')->all());

        // Las pantallas: Usuarios no; Sucursales, solo la suya y sin cambiarla
        $this->actingAs($deQuillacollo);
        $this->get('/admin/users')->assertForbidden();
        $this->get('/admin/sucursales')->assertOk()->assertSee('Quillacollo')->assertDontSee(['Calle Colombia', 'Nueva sucursal']);

        Livewire::test(ListSucursales::class)
            ->assertCanSeeTableRecords([$this->quillacollo])
            ->assertCanNotSeeTableRecords([$this->cochabamba])
            ->assertTableActionHidden('edit', $this->quillacollo);
    }

    public function test_usuarios_pide_la_sucursal_y_todas_es_solo_para_un_administrador(): void
    {
        $this->actingAs($this->usuario('admin'));
        $datos = fn (array $cambios): array => $cambios + [
            'email' => 'nueva@ejemplo.invalid',
            'celular' => '71234567',
            'password' => 'una-clave-larga',
            'activo' => true,
        ];

        // Por defecto, la principal
        Livewire::test(CreateUser::class)->assertFormSet(['sucursal_id' => $this->cochabamba->getKey()]);

        // Caja en «Todas»: no
        Livewire::test(CreateUser::class)
            ->fillForm($datos(['name' => 'Caja sin sucursal', 'rol' => 'cajero', 'sucursal_id' => UserResource::TODAS]))
            ->call('create')
            ->assertHasFormErrors(['sucursal_id']);
        $this->assertFalse(User::query()->where('email', 'nueva@ejemplo.invalid')->exists());

        // Caja de Quillacollo: sí, y queda en la bitácora
        Livewire::test(CreateUser::class)
            ->fillForm($datos(['name' => 'Caja de Quillacollo', 'rol' => 'cajero', 'sucursal_id' => $this->quillacollo->getKey()]))
            ->call('create')
            ->assertHasNoFormErrors();
        $caja = User::query()->where('email', 'nueva@ejemplo.invalid')->sole();
        $this->assertSame($this->quillacollo->getKey(), $caja->sucursal_id);
        $this->assertContains(['campo' => 'Sucursal', 'valor' => 'Quillacollo'], Bitacora::query()->latest('id')->first()->cambios);

        // Un administrador general, en «Todas»
        Livewire::test(CreateUser::class)
            ->fillForm($datos(['name' => 'Socio', 'email' => 'socio@ejemplo.invalid', 'celular' => '71234568', 'rol' => 'admin', 'sucursal_id' => UserResource::TODAS]))
            ->call('create')
            ->assertHasNoFormErrors();
        $this->assertNull(User::query()->where('email', 'socio@ejemplo.invalid')->sole()->sucursal_id);
    }

    public function test_cambiar_la_sucursal_de_una_cuenta_queda_en_la_bitacora_y_nadie_cambia_la_suya(): void
    {
        $general = $this->usuario('admin', ['celular' => '+59171234560']);
        $caja = $this->usuario('cajero', ['name' => 'Ana', 'celular' => '+59171234569']);
        $caja->forceFill(['sucursal_id' => $this->cochabamba->getKey()])->save();
        $this->actingAs($general);

        Livewire::test(EditUser::class, ['record' => $caja->getKey()])
            ->assertFormSet(['sucursal_id' => $this->cochabamba->getKey()])
            ->fillForm(['sucursal_id' => $this->quillacollo->getKey()])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($this->quillacollo->getKey(), $caja->fresh()->sucursal_id);
        $anotada = Bitacora::query()->latest('id')->first();
        $this->assertSame('Editó la cuenta de Ana', $anotada->descripcion);
        $this->assertSame([['campo' => 'Sucursal', 'antes' => 'Cochabamba', 'despues' => 'Quillacollo']], $anotada->cambios);

        // El general ve «Todas» en la suya y no la puede cambiar
        Livewire::test(EditUser::class, ['record' => $general->getKey()])
            ->assertFormSet(['sucursal_id' => UserResource::TODAS])
            ->assertFormFieldIsDisabled('sucursal_id')
            ->fillForm(['sucursal_id' => $this->quillacollo->getKey()])
            ->call('save');
        $this->assertNull($general->fresh()->sucursal_id);

        // En la lista, la columna «Sucursal»
        $this->get('/admin/users')->assertOk()->assertSee(['Sucursal', 'Quillacollo']);
    }
}
