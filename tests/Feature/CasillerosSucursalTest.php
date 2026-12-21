<?php

namespace Tests\Feature;

use App\Filament\Pages\Casilleros as PantallaCasilleros;
use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Models\Casillero;
use App\Models\Inventario;
use App\Models\Package;
use App\Models\Sucursal;
use App\Services\Casilleros;
use App\Services\Sucursales;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Los casilleros y el inventario de cada sucursal (V4, parte 4d, 21 de diciembre; Franz eligió 1A, 2A, 3A y 4A, y
 * pidió que Quillacollo funcione desde ya en automático con el mismo mueble que Cochabamba, porque allá están haciendo
 * las mismas etiquetas). Cada oficina tiene su mueble, sus ajustes y su inventario; los códigos se pueden repetir.
 */
class CasillerosSucursalTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $cochabamba;

    private Sucursal $quillacollo;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 10:00:00');
        config(['encarbox.impresion' => 'cola', 'encarbox.imprimir_al_registrar' => false]);
        $this->cochabamba = Sucursal::query()->where('principal', true)->sole();
        $this->quillacollo = Sucursal::query()->where('nombre', 'Quillacollo')->sole();

        // El mueble de Cochabamba, armado como en el hosting
        $this->actingAs($this->usuario('admin', ['name' => 'Franz']));
        Sucursales::conOficina($this->cochabamba->getKey(), fn () => Casilleros::armar(['filas' => 'A B', 'columnas' => 3, 'otros' => 'PISO']));
    }

    protected function tearDown(): void
    {
        Sucursales::enPanel(false);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function en(Sucursal $sucursal, callable $hacer): mixed
    {
        return Sucursales::conOficina($sucursal->getKey(), $hacer);
    }

    public function test_quillacollo_recibe_el_mismo_mueble_que_cochabamba_funcionando_en_automatico(): void
    {
        $this->assertSame(7, Sucursales::copiarMueble($this->quillacollo->getKey()));
        // Una segunda vez no copia nada: ya tiene el suyo
        $this->assertSame(0, Sucursales::copiarMueble($this->quillacollo->getKey()));

        $codigos = fn (Sucursal $s) => $this->en($s, fn () => Casillero::query()->orderBy('codigo')->pluck('codigo')->all());
        $this->assertSame(['A1', 'A2', 'A3', 'B1', 'B2', 'B3', 'PISO'], $codigos($this->quillacollo));
        // Los mismos códigos en las dos (4A)
        $this->assertSame($codigos($this->cochabamba), $codigos($this->quillacollo));

        // Con sus ajustes y el automático encendido
        $this->assertTrue($this->en($this->quillacollo, fn () => Casilleros::activos()));
        $this->assertSame(
            $this->en($this->cochabamba, fn () => Casilleros::config()),
            $this->en($this->quillacollo, fn () => Casilleros::config()),
        );

        // Una sucursal nueva también nace con el mueble
        $sacaba = Sucursal::query()->create(['nombre' => 'Sacaba', 'ciudad' => 'Sacaba', 'departamento' => 'Cochabamba', 'horarios' => []]);
        $this->assertSame(7, $this->en($sacaba, fn () => Casillero::query()->count()));
    }

    public function test_cada_oficina_cambia_su_mueble_y_cuenta_sus_paquetes(): void
    {
        Sucursales::copiarMueble($this->quillacollo->getKey());

        // Quillacollo cambia sus lugares por casillero: Cochabamba sigue igual
        $this->en($this->quillacollo, fn () => Casilleros::guardarConfig(['lugares' => 3]));
        $this->assertSame(3, $this->en($this->quillacollo, fn () => Casilleros::config()['lugares']));
        $this->assertSame(5, $this->en($this->cochabamba, fn () => Casilleros::config()['lugares']));

        // Un paquete de Quillacollo en A1 ocupa el A1 de Quillacollo, no el de Cochabamba
        $this->paquete(['ubicacion' => 'A1', 'costo_almacenaje' => 3], ['sucursal_id' => $this->quillacollo->getKey()]);
        $usados = fn (Sucursal $s) => collect($this->en($s, fn () => Casilleros::estado()['casilleros']))->firstWhere('codigo', 'A1')['usados'];
        $this->assertSame(1, $usados($this->quillacollo));
        $this->assertSame(0, $usados($this->cochabamba));

        // Cada uno marca «Está lleno» en el suyo
        $this->en($this->quillacollo, fn () => Casilleros::marcarLleno('A1'));
        $this->assertNotNull($this->en($this->quillacollo, fn () => Casillero::query()->where('codigo', 'A1')->value('llena_at')));
        $this->assertNull($this->en($this->cochabamba, fn () => Casillero::query()->where('codigo', 'A1')->value('llena_at')));
    }

    public function test_caja_de_quillacollo_registra_en_los_casilleros_de_quillacollo(): void
    {
        Sucursales::copiarMueble($this->quillacollo->getKey());
        // A1 de Cochabamba lleno: no le importa a Quillacollo
        $this->en($this->cochabamba, fn () => Casilleros::marcarLleno('A1'));

        $this->actingAs($this->usuario('cajero', ['sucursal_id' => $this->quillacollo->getKey()]));
        Sucursales::enPanel(true);

        $pagina = Livewire::test(CreatePackage::class);
        $pagina->fillForm([
            'remitente_nombre' => 'Tienda Sol',
            'remitente_telefono' => '70000099',
            'paquetes' => [array_key_first($pagina->get('data.paquetes')) => [
                'destinatario_nombre' => 'María Fernández',
                'destinatario_telefono' => '70000001',
                'descripcion' => 'Caja',
                'bultos' => 1,
                'costo_almacenaje' => 3,
                'estado_recepcion' => 'buen_estado',
                'ubicacion' => Casilleros::AUTOMATICO,
            ]],
        ])->call('create')->assertHasNoFormErrors();

        $paquete = Package::query()->latest('id')->sole();
        $this->assertSame($this->quillacollo->getKey(), $paquete->sucursal_id);
        $this->assertSame('A1', $paquete->ubicacion);
    }

    public function test_el_inventario_es_de_cada_sucursal(): void
    {
        $general = auth()->user();
        $deCochabamba = $this->en($this->cochabamba, fn () => Inventario::query()->create(['alcance' => 'todo', 'hecho_por' => $general->getKey()]));

        $this->assertSame([$deCochabamba->getKey()], $this->en($this->cochabamba, fn () => Inventario::query()->pluck('id')->all()));
        $this->assertSame([], $this->en($this->quillacollo, fn () => Inventario::query()->pluck('id')->all()));
    }

    public function test_mirando_todas_con_varias_sucursales_se_elige_una(): void
    {
        $this->quillacollo->forceFill(['activa' => true])->save();
        Sucursales::olvidarFiltro();
        Sucursales::enPanel(true);

        $this->assertNull(Sucursales::deLaOficina());
        Livewire::test(PantallaCasilleros::class)->assertSee('Cada sucursal tiene su propio mueble');

        // Y no se arma ni se cuenta nada sin saber de qué oficina es
        $this->expectException(\RuntimeException::class);
        Casillero::query()->create(['codigo' => 'Z9', 'tipo' => Casillero::CASILLERO, 'fila' => 'Z', 'columna' => 9]);
    }
}
