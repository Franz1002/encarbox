<?php

namespace Tests\Feature;

use App\Filament\Resources\SucursalResource\Pages\ListSucursales;
use App\Models\Bitacora;
use App\Models\Sucursal;
use App\Services\Sucursales;
use App\Support\Horario;
use Closure;
use Filament\Forms\Components\Repeater;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Las sucursales (V4, 21 de diciembre, a pedido de Franz, con las opciones recomendadas): la dirección, la ubicación,
 * los celulares y el horario de cada oficina salen de la tabla `sucursales`. La principal (Cochabamba) se aplica a todo
 * el sistema al arrancar; el horario se carga por tramos y la frase y el ticket se arman solos; la cambia el
 * administrador, con la bitácora. Quillacollo queda creada y apagada.
 */
class SucursalesTest extends TestCase
{
    use RefreshDatabase;

    private const LUNES_A_VIERNES = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'];

    /** Deshace Repeater::fake(). */
    private ?Closure $repetidorDeVerdad = null;

    protected function setUp(): void
    {
        parent::setUp();
        // En las pruebas el sistema arranca antes de que exista la tabla: se lee recién aquí, como en el hosting
        Sucursales::olvidar();
        // Los tramos del horario con claves 0, 1, 2…: así los que manda la prueba reemplazan a los que había
        $this->repetidorDeVerdad = Repeater::fake();
    }

    protected function tearDown(): void
    {
        ($this->repetidorDeVerdad)?->__invoke();
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cochabamba(): Sucursal
    {
        return Sucursal::query()->where('principal', true)->sole();
    }

    private function formulario(Sucursal $sucursal, array $cambios = []): array
    {
        return $cambios + [
            'nombre' => $sucursal->nombre,
            'ciudad' => $sucursal->ciudad,
            'departamento' => $sucursal->departamento,
            'direccion' => $sucursal->direccion,
            'direccion_ticket' => $sucursal->direccion_ticket,
            'direccion_corta' => $sucursal->direccion_corta,
            'ubicacion' => $sucursal->lat !== null ? $sucursal->lat . ', ' . $sucursal->lng : null,
            'whatsapp' => $sucursal->whatsapp,
            'telefonos' => (array) $sucursal->telefonos,
            'horarios' => (array) $sucursal->horarios,
            'activa' => $sucursal->activa,
        ];
    }

    public function test_la_migracion_crea_cochabamba_como_estaba_y_quillacollo_apagada(): void
    {
        $cochabamba = $this->cochabamba();
        $this->assertTrue($cochabamba->activa);

        // Por fuera no cambia nada: lo que pone en el sistema es lo mismo que tenía config (salvo el ticket, más parejo)
        foreach (Sucursales::paraConfig($cochabamba) as $clave => $valor) {
            $this->assertEquals(config($clave), $valor, $clave);
        }
        $this->assertSame('Lunes a viernes de 9:00 a 19:00, sábados de 9:00 a 17:00 y domingos de 9:00 a 14:00', config('encarbox.sitio.horario'));
        $this->assertSame('Lun-Vie 9-19 · Sab 9-17 · Dom 9-14', config('encarbox.negocio.horario'));
        $this->assertSame('https://www.google.com/maps/search/?api=1&query=-17.391183,-66.157566', config('encarbox.sitio.mapa_url'));
        $this->assertSame('59162208746', config('encarbox.sitio.whatsapp'));
        $this->assertSame('62208746', config('encarbox.negocio.celular'));

        // Quillacollo: creada, apagada, sin dirección y sin domingo
        $quillacollo = Sucursal::query()->where('nombre', 'Quillacollo')->sole();
        $this->assertFalse($quillacollo->activa);
        $this->assertFalse($quillacollo->principal);
        $this->assertNull($quillacollo->direccion);
        $this->assertSame('Lun-Vie 9-19 · Sab 9-17', Sucursales::corto($quillacollo->horarios));
    }

    public function test_el_horario_se_arma_solo_desde_los_tramos(): void
    {
        $tramos = [
            ['semana' => ['Saturday'], 'abre' => '08:30', 'cierra' => '12:00'],
            ['semana' => self::LUNES_A_VIERNES, 'abre' => '09:00', 'cierra' => '19:00'],
        ];

        // En el orden de la semana, aunque se carguen al revés
        $this->assertSame('Lunes a viernes de 9:00 a 19:00 y sábados de 8:30 a 12:00', Sucursales::frase($tramos));
        $this->assertSame('Lun-Vie 9-19 · Sab 8:30-12', Sucursales::corto($tramos));
        $this->assertSame('Lunes a sábado de 9:00 a 13:00', Sucursales::frase([['semana' => [...self::LUNES_A_VIERNES, 'Saturday'], 'abre' => '09:00', 'cierra' => '13:00']]));
        $this->assertSame('Lunes, miércoles y viernes de 9:00 a 12:00', Sucursales::frase([['semana' => ['Monday', 'Wednesday', 'Friday'], 'abre' => '09:00', 'cierra' => '12:00']]));

        // Lo que está mal se dice en palabras
        $this->assertSame([], Sucursales::problemas($tramos));
        $this->assertSame(['El tramo 1 no tiene días.'], Sucursales::problemas([['semana' => [], 'abre' => '09:00', 'cierra' => '12:00']]));
        $this->assertSame(['El tramo 1 tiene que cerrar después de abrir.'], Sucursales::problemas([['semana' => ['Monday'], 'abre' => '12:00', 'cierra' => '09:00']]));
        $this->assertSame(['Los sábados tienen dos tramos que se pisan.'], Sucursales::problemas([
            ['semana' => ['Saturday'], 'abre' => '09:00', 'cierra' => '13:00'],
            ['semana' => ['Saturday'], 'abre' => '12:00', 'cierra' => '17:00'],
        ]));
        // Con un corte al mediodía sí se puede: dos tramos el mismo día que no se pisan
        $this->assertSame([], Sucursales::problemas([
            ['semana' => self::LUNES_A_VIERNES, 'abre' => '09:00', 'cierra' => '13:00'],
            ['semana' => self::LUNES_A_VIERNES, 'abre' => '15:00', 'cierra' => '19:00'],
        ]));
    }

    /**
     * Lo de Franz del 21 de diciembre: desde enero no se atiende los domingos. Se quita en Sucursales y llega solo al
     * sitio, al ticket, a los avisos al celular (Horario) y a la bitácora.
     */
    public function test_quitar_el_domingo_en_la_principal_llega_a_todo_el_sistema(): void
    {
        $this->actingAs($this->usuario('admin'));
        $cochabamba = $this->cochabamba();
        $sinDomingo = [
            ['semana' => self::LUNES_A_VIERNES, 'abre' => '09:00', 'cierra' => '19:00'],
            ['semana' => ['Saturday'], 'abre' => '09:00', 'cierra' => '17:00'],
        ];

        // Como en la pantalla: se abre «Editar» y se quita el tramo del domingo (pasar los datos a callTableAction los
        // suma a los que había, y el domingo quedaría)
        Livewire::test(ListSucursales::class)
            ->mountTableAction('edit', $cochabamba)
            ->set('mountedTableActionsData.0.horarios', $sinDomingo)
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $this->assertSame($sinDomingo, $cochabamba->fresh()->horarios);
        $this->assertSame('Lunes a viernes de 9:00 a 19:00 y sábados de 9:00 a 17:00', config('encarbox.sitio.horario'));
        $this->assertSame('Lun-Vie 9-19 · Sab 9-17', config('encarbox.negocio.horario'));
        $this->assertCount(2, config('encarbox.sitio.horarios'));
        // Un domingo a las 10:00 la oficina está cerrada; el lunes abre a las 9:00
        $this->assertFalse(Horario::abierto(Carbon::parse('2027-01-03 10:00:00')));
        $this->assertSame('2027-01-04 09:00', Horario::apertura(Carbon::parse('2027-01-03 10:00:00'))->format('Y-m-d H:i'));

        // El sitio ya no nombra el domingo
        $this->get('/')->assertOk()->assertSee('sábados de 9:00 a 17:00')->assertDontSee('domingos de 9:00 a 14:00');

        $anotada = Bitacora::query()->sole();
        $this->assertSame('Cambió la sucursal «Cochabamba»', $anotada->descripcion);
        $this->assertSame([['campo' => 'Horario', 'antes' => 'Lun-Vie 9-19 · Sab 9-17 · Dom 9-14', 'despues' => 'Lun-Vie 9-19 · Sab 9-17']], $anotada->cambios);

        // Guardar sin cambiar nada no anota nada
        Livewire::test(ListSucursales::class)
            ->callTableAction('edit', $cochabamba->fresh(), data: $this->formulario($cochabamba->fresh()))
            ->assertHasNoTableActionErrors();
        $this->assertSame(1, Bitacora::query()->count());
    }

    public function test_la_direccion_la_ubicacion_y_los_celulares_de_la_principal(): void
    {
        $this->actingAs($this->usuario('admin'));
        $cochabamba = $this->cochabamba();

        Livewire::test(ListSucursales::class)
            ->callTableAction('edit', $cochabamba, data: $this->formulario($cochabamba, [
                'direccion' => 'Av. Heroínas #100, entre Ayacucho y Junín',
                'direccion_ticket' => 'Av. Heroínas #100 (Ayacucho y Junín)',
                'direccion_corta' => 'Av. Heroínas #100',
                'ubicacion' => ' -17.3935 ,  -66.1570 ',
                'whatsapp' => '67547583',
                'telefonos' => ['67547583', '62208746'],
            ]))
            ->assertHasNoTableActionErrors();

        $this->assertSame('Av. Heroínas #100, entre Ayacucho y Junín', config('encarbox.sitio.direccion'));
        $this->assertSame('Av. Heroínas #100 (Ayacucho y Junín)', config('encarbox.negocio.direccion'));
        $this->assertSame('Av. Heroínas #100', config('encarbox.negocio.direccion_corta'));
        $this->assertEquals([-17.3935, -66.157], [config('encarbox.oficina.lat'), config('encarbox.oficina.lng')]);
        $this->assertSame('https://www.google.com/maps/search/?api=1&query=-17.3935,-66.157', config('encarbox.sitio.mapa_url'));
        $this->assertSame('59167547583', config('encarbox.sitio.whatsapp'));
        $this->assertSame(['67547583', '62208746'], config('encarbox.sitio.telefonos'));
        $this->assertSame('67547583', config('encarbox.negocio.celular'));

        // Una ubicación mal pegada, o un celular con letras, no se guarda
        Livewire::test(ListSucursales::class)
            ->callTableAction('edit', $cochabamba->fresh(), data: $this->formulario($cochabamba->fresh(), ['ubicacion' => 'Calle Colombia']))
            ->assertHasTableActionErrors(['ubicacion']);
        Livewire::test(ListSucursales::class)
            ->callTableAction('edit', $cochabamba->fresh(), data: $this->formulario($cochabamba->fresh(), ['whatsapp' => '+591 6220']))
            ->assertHasTableActionErrors(['whatsapp']);
    }

    public function test_un_horario_que_se_pisa_no_se_guarda(): void
    {
        $this->actingAs($this->usuario('admin'));
        $cochabamba = $this->cochabamba();

        Livewire::test(ListSucursales::class)
            ->callTableAction('edit', $cochabamba, data: $this->formulario($cochabamba, ['horarios' => [
                ['semana' => self::LUNES_A_VIERNES, 'abre' => '09:00', 'cierra' => '19:00'],
                ['semana' => ['Friday'], 'abre' => '18:00', 'cierra' => '20:00'],
            ]]))
            ->assertHasTableActionErrors(['horarios']);

        $this->assertSame('Lun-Vie 9-19 · Sab 9-17 · Dom 9-14', Sucursales::corto($cochabamba->fresh()->horarios));
    }

    public function test_quillacollo_se_activa_solo_con_todos_sus_datos_y_la_principal_no_se_apaga(): void
    {
        $this->actingAs($this->usuario('admin'));
        $quillacollo = Sucursal::query()->where('nombre', 'Quillacollo')->sole();

        // Sin dirección: no se activa, y se dice qué falta
        Livewire::test(ListSucursales::class)
            ->callTableAction('edit', $quillacollo, data: $this->formulario($quillacollo, ['activa' => true]))
            ->assertNotified('Todavía no se puede activar');
        $this->assertFalse($quillacollo->fresh()->activa);

        // Con todo: sí. Y la principal sigue siendo Cochabamba
        Livewire::test(ListSucursales::class)
            ->callTableAction('edit', $quillacollo, data: $this->formulario($quillacollo, [
                'direccion' => 'Calle Héroes del Chaco #10, frente a la plaza',
                'direccion_ticket' => 'Calle Héroes del Chaco #10 (plaza)',
                'direccion_corta' => 'Héroes del Chaco #10',
                'ubicacion' => '-17.3925, -66.2785',
                'whatsapp' => '70000010',
                'telefonos' => ['70000010'],
                'activa' => true,
            ]))
            ->assertHasNoTableActionErrors();
        $this->assertTrue($quillacollo->fresh()->activa);
        $this->assertSame('Calle Colombia #235, entre calles Baptista y España', config('encarbox.sitio.direccion'));

        // La principal no se apaga, aunque el pedido llegue igual
        $cochabamba = $this->cochabamba();
        Livewire::test(ListSucursales::class)
            ->callTableAction('edit', $cochabamba, data: $this->formulario($cochabamba, ['activa' => false]));
        $this->assertTrue($cochabamba->fresh()->activa);
    }

    public function test_una_sucursal_nueva_queda_en_la_bitacora(): void
    {
        $this->actingAs($this->usuario('admin'));

        Livewire::test(ListSucursales::class)
            ->callAction('create', data: [
                'nombre' => 'Sacaba',
                'ciudad' => 'Sacaba',
                'departamento' => 'Cochabamba',
                'horarios' => [['semana' => self::LUNES_A_VIERNES, 'abre' => '09:00', 'cierra' => '18:00']],
                'activa' => false,
            ])
            ->assertHasNoActionErrors();

        $sacaba = Sucursal::query()->where('nombre', 'Sacaba')->sole();
        $this->assertFalse($sacaba->activa);
        $this->assertFalse($sacaba->principal);
        $this->assertSame('Creó la sucursal «Sacaba»', Bitacora::query()->sole()->descripcion);
    }

    public function test_solo_el_administrador_ve_y_cambia_las_sucursales(): void
    {
        $this->actingAs($this->usuario('admin'))->get('/admin/sucursales')->assertOk()->assertSee(['Cochabamba', 'Quillacollo', 'No activa']);

        foreach (['cajero', 'repartidor'] as $rol) {
            $this->actingAs($this->usuario($rol))->get('/admin/sucursales')->assertForbidden();
        }

        // Y aunque el pedido llegue igual, no cambia nada
        $this->actingAs($this->usuario('cajero'));
        Livewire::test(ListSucursales::class)->assertForbidden();
    }
}
