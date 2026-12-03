<?php

namespace Tests\Feature;

use App\Filament\Resources\ErrorSistemaResource;
use App\Filament\Resources\ErrorSistemaResource\Pages\ListErroresSistema;
use App\Models\ErrorSistema;
use App\Models\User;
use App\Notifications\AvisoPanel;
use App\Services\Avisos\AvisosPanel;
use App\Services\ErroresSistema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

/**
 * Los errores del sistema para el superusuario (App\Services\ErroresSistema): agrupados por tipo, sin datos de
 * clientes, con su aviso en la campana y Seguridad → Errores.
 */
class ErroresSistemaTest extends TestCase
{
    use RefreshDatabase;

    private function superusuario(): User
    {
        $usuario = $this->usuario('admin');
        $usuario->forceFill(['superusuario' => true])->saveQuietly();

        return $usuario->refresh();
    }

    /** Un error lanzado siempre desde el mismo lugar del código. */
    private function error(string $mensaje): RuntimeException
    {
        return new RuntimeException($mensaje);
    }

    public function test_un_error_reportado_se_anota_y_avisa_al_superusuario(): void
    {
        $super = $this->superusuario();
        $otroAdmin = $this->usuario('admin');

        report($this->error('No se pudo leer la etiqueta'));

        $error = ErrorSistema::sole();
        $this->assertSame(RuntimeException::class, $error->clase);
        $this->assertSame('No se pudo leer la etiqueta', $error->mensaje);
        $this->assertSame(1, $error->veces);
        $this->assertSame('tests/Feature/ErroresSistemaTest.php', $error->archivo === null ? null : str_replace('\\', '/', (string) $error->archivo));

        // La campana: solo el superusuario
        $this->assertSame(1, $super->notifications()->count());
        $this->assertSame(0, $otroAdmin->notifications()->count());
        $this->assertStringContainsString('No se pudo leer la etiqueta', (string) $super->notifications()->first()->data['body']);
    }

    public function test_el_mismo_error_suma_veces_sin_otro_aviso(): void
    {
        $super = $this->superusuario();

        foreach ([1, 2, 3] as $i) {
            report($this->error("Falló la vuelta {$i}"));
        }

        $error = ErrorSistema::sole();
        $this->assertSame(3, $error->veces);
        $this->assertSame('Falló la vuelta 3', $error->mensaje);
        $this->assertSame(1, $super->notifications()->count());
    }

    public function test_el_mensaje_va_sin_datos_de_clientes(): void
    {
        $limpio = ErroresSistema::limpiar('SQLSTATE[23000]: Duplicate entry \'+59170012345\' for key (Connection: mysql, SQL: insert into packages (telefono) values (+59170012345))');
        $this->assertStringNotContainsString('70012345', $limpio);
        $this->assertStringNotContainsString('insert into', $limpio);
        $this->assertStringContainsString('Duplicate entry', $limpio);

        $this->assertSame('No llegó a [correo] ni al [número]', ErroresSistema::limpiar('No llegó a ana.rojas@gmail.com ni al 700 12 345'));
    }

    public function test_resuelto_se_apaga_su_aviso_y_si_vuelve_es_uno_nuevo(): void
    {
        $super = $this->superusuario();
        report($this->error('Se cayó algo'));
        $error = ErrorSistema::sole();

        $this->actingAs($super);
        Livewire::test(ListErroresSistema::class)
            ->assertCanSeeTableRecords([$error])
            ->callTableAction('resolver', $error)
            ->assertNotified('Listo: quedó como resuelto.');

        $this->assertNotNull($error->fresh()->resuelto_at);
        // Sale de la lista de los que faltan (el filtro de siempre) y queda en «Resueltos»
        Livewire::test(ListErroresSistema::class)->assertCanNotSeeTableRecords([$error]);
        Livewire::test(ListErroresSistema::class)->filterTable('resueltos', false)->assertCanSeeTableRecords([$error]);
        $this->assertSame($super->id, $error->fresh()->resuelto_por);

        // El aviso de la campana se apaga solo
        AvisosPanel::apagarResueltos();
        $this->assertNotNull(DatabaseNotification::query()->where('type', AvisoPanel::class)->value('read_at'));

        // Vuelve a pasar: otro, sin resolver, y otro aviso
        report($this->error('Se cayó algo'));
        $this->assertSame(2, ErrorSistema::count());
        $this->assertSame(1, ErrorSistema::whereNull('resuelto_at')->count());
        $this->assertSame(2, $super->notifications()->count());
    }

    public function test_solo_el_superusuario_ve_los_errores(): void
    {
        $this->superusuario();
        report($this->error('Algo'));

        $this->actingAs($this->usuario('admin'))->get(ErrorSistemaResource::getUrl('index'))->assertForbidden();
        $this->actingAs($this->usuario('cajero'))->get(ErrorSistemaResource::getUrl('index'))->assertForbidden();
    }

    public function test_el_superusuario_ve_la_pantalla_con_el_numero_del_menu(): void
    {
        $super = $this->superusuario();
        report($this->error('Algo falló'));

        $this->actingAs($super)->get(ErrorSistemaResource::getUrl('index'))
            ->assertOk()
            ->assertSee('Errores del sistema')
            ->assertSee('Algo falló');
        $this->assertSame('1', ErrorSistemaResource::getNavigationBadge());
    }

    public function test_si_no_puede_anotar_no_frena_nada(): void
    {
        \Illuminate\Support\Facades\Schema::drop('errores_sistema');

        report($this->error('Sin tabla'));

        $this->assertTrue(true);
    }
}
