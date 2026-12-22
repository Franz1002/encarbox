<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Filament\Resources\PackageResource\Pages\EditPackage;
use App\Filament\Resources\PackageResource\Pages\PaquetesEnOficina;
use App\Filament\Resources\PackageResource\Pages\PaquetesEntregados;
use App\Jobs\EnviarAvisoWhatsapp;
use App\Models\Bitacora;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\User;
use App\Models\Vendedor;
use App\Services\Casilleros;
use App\Services\EnvioAOtroLugar;
use App\Services\PaquetesSinRecoger;
use App\Services\ReporteVendedora;
use App\Services\ResumenDelMes;
use App\Services\ResumenNegocio;
use App\Services\SeguimientoPaquete;
use App\Support\VistaPaquetes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * «Enviado a otro lugar» (22 de diciembre, a pedido de Franz, 1A y 2A): un paquete que se despacha por flota queda
 * registrado, sin avisarle a nadie; recién llegado, sin costo, y si ya esperaba, con el almacenaje que se elija.
 */
class EnvioAOtroLugarTest extends TestCase
{
    use RefreshDatabase;

    private User $caja;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-23 11:00:00');
        Queue::fake();
        config(['encarbox.impresion' => 'cola', 'encarbox.imprimir_al_registrar' => false, 'encarbox.whatsapp_api_enabled' => true]);
        $this->actingAs($this->usuario('admin'));
        Casilleros::armar(['filas' => 'A B', 'columnas' => 3, 'otros' => 'PISO']);
        $this->caja = $this->usuario('cajero', ['name' => 'Ana Rojas']);
        $this->actingAs($this->caja);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function deTiendaSol(array $datos = [], array $columnas = []): Package
    {
        return $this->paquete($datos + [
            'remitente_nombre' => 'Tienda Sol', 'remitente_telefono' => '+59170000099', 'destinatario_nombre' => 'María Fernández', 'ubicacion' => 'B2',
        ], $columnas + ['created_at' => '2026-12-20 10:00:00']);
    }

    private function registrar(array $paquetes, array $datos = []): Testable
    {
        $lista = [];

        foreach ($paquetes as $nombre => $mas) {
            $lista['uuid-' . count($lista)] = $mas + [
                'destinatario_nombre' => $nombre, 'destinatario_telefono' => '7000001' . count($lista), 'descripcion' => 'Caja', 'bultos' => 1,
                'costo_almacenaje' => 3, 'estado_recepcion' => 'buen_estado', 'fragil' => false, 'contiene_valores' => false, 'ubicacion' => Casilleros::AUTOMATICO,
            ];
        }

        return Livewire::test(CreatePackage::class)->set('data.paquetes', $lista)
            ->fillForm($datos + ['remitente_nombre' => 'Tienda Sol', 'remitente_telefono' => '70000099'])->call('create');
    }

    private const A_ORURO = ['se_envia' => true, 'enviado_a' => 'oruro', 'enviado_con' => 'Flota  Azul', 'enviado_guia' => 'G-123', 'enviado_el' => '2026-12-23'];

    public function test_al_registrar_uno_que_se_envia_y_otro_que_se_queda(): void
    {
        $this->registrar(['Luis Vargas' => self::A_ORURO, 'María Fernández' => []])->assertHasNoFormErrors();

        [$luis, $maria] = [Package::query()->where('destinatario_nombre', 'Luis Vargas')->sole(), Package::query()->where('destinatario_nombre', 'María Fernández')->sole()];
        $this->assertSame(['enviado', 'Oruro', 'Flota Azul', 'G-123', '2026-12-23', null, 0.0],
            [$luis->estado, $luis->enviado_a, $luis->enviado_con, $luis->enviado_guia, $luis->enviado_el->toDateString(), $luis->ubicacion, (float) $luis->costo_almacenaje]);
        // El otro, como siempre: con el primer casillero, que el enviado no ocupó
        $this->assertSame(['pendiente', 'A1', $luis->lote], [$maria->estado, $maria->ubicacion, $maria->lote]);

        // Solo se le avisa a María
        Queue::assertPushed(EnviarAvisoWhatsapp::class, 1);
        $this->assertNull($luis->aviso_pedido_at);
        $this->assertNotNull($maria->aviso_pedido_at);
        $this->assertSame(0, Movimiento::query()->count());
        $this->assertSame('Envió a Oruro el paquete ' . $luis->codigo, Bitacora::query()->where('area', 'paquetes')->sole()->descripcion);
    }

    public function test_al_registrar_no_cobra_aunque_se_hubiera_marcado_y_pide_a_donde(): void
    {
        // Marcó que pagaba y después que se envía: esa casilla ya no se ve
        $this->registrar(['Luis Vargas' => ['pago_remitente' => true] + self::A_ORURO])->assertHasNoFormErrors();
        $this->assertSame(0, Movimiento::query()->count());
        $this->assertSame(0.0, (float) Package::query()->sole()->remitente_pago);

        $this->registrar(['Rosa Quispe' => ['enviado_a' => '  '] + self::A_ORURO])->assertHasErrors(['data.paquetes.uuid-0.enviado_a']);
        $this->registrar(['Rosa Quispe' => ['enviado_el' => '2026-12-24'] + self::A_ORURO])->assertHasErrors(['data.paquetes.uuid-0.enviado_el']);
        $this->assertSame(1, Package::query()->count());
    }

    public function test_uno_que_salio_hace_dias_se_registra_con_su_fecha(): void
    {
        $this->registrar(['Señora Ejemplo' => ['enviado_a' => 'Quillacollo', 'enviado_el' => '2026-12-18', 'enviado_con' => null, 'enviado_guia' => null] + self::A_ORURO])->assertHasNoFormErrors();

        $p = Package::query()->sole();
        $this->assertSame('Se envió a Quillacollo el 18 de diciembre.', EnvioAOtroLugar::resumen($p));
        $this->assertSame(0, $p->diasAlmacenaje());
    }

    public function test_uno_que_ya_esperaba_propone_lo_que_debe_y_entra_a_la_caja(): void
    {
        $paquete = $this->deTiendaSol();

        Livewire::test(PaquetesEnOficina::class)
            ->assertTableActionVisible('enviar_otro_lugar', $paquete)
            ->mountTableAction('enviar_otro_lugar', $paquete)
            ->assertTableActionDataSet(['sin_cobro' => false, 'cobro' => 3.0, 'el' => '2026-12-23'])
            ->setTableActionData(['a' => 'Santa Cruz', 'con' => 'Encomienda Bolívar', 'metodo' => 'qr'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified($paquete->codigo . ': Enviado a Santa Cruz');

        $paquete->refresh();
        $this->assertSame(['enviado', 3.0, 'qr', 3], [$paquete->estado, (float) $paquete->enviado_cobro, $paquete->enviado_metodo, (int) $paquete->dias_almacenaje]);
        $caja = Movimiento::query()->sole();
        $this->assertSame(['registro', 3.0, 'qr', 'Almacenaje de un paquete enviado a Santa Cruz (3 días)', false],
            [$caja->tipo, (float) $caja->monto, $caja->metodo, $caja->concepto, (bool) $caja->modificado]);
        Queue::assertNothingPushed();
    }

    public function test_se_puede_dejar_sin_cobro_y_el_que_llego_hoy_viene_sin_cobro(): void
    {
        $viejo = $this->deTiendaSol();
        Livewire::test(PaquetesEnOficina::class)->mountTableAction('enviar_otro_lugar', $viejo)
            ->setTableActionData(['a' => 'Oruro', 'sin_cobro' => true])->callMountedTableAction()->assertHasNoTableActionErrors();
        $this->assertSame(0, Movimiento::query()->count());
        $this->assertStringContainsString('Sin cobro (Bs 3 pendientes)', json_encode(Bitacora::query()->where('area', 'paquetes')->sole()->cambios, JSON_UNESCAPED_UNICODE));

        $deHoy = $this->deTiendaSol([], ['created_at' => '2026-12-23 09:00:00']);
        Livewire::test(PaquetesEnOficina::class)->mountTableAction('enviar_otro_lugar', $deHoy)->assertTableActionDataSet(['sin_cobro' => true]);
    }

    public function test_deja_de_esperar_y_no_cuenta_como_entregado(): void
    {
        $paquete = $this->deTiendaSol([], ['created_at' => '2026-12-10 10:00:00']);
        $this->assertTrue(PaquetesSinRecoger::falta($paquete));
        EnvioAOtroLugar::enviar($paquete, $this->caja, ['a' => 'Oruro']);

        $this->assertSame(0, VistaPaquetes::cantidades()[VistaPaquetes::OFICINA]);
        $this->assertFalse(PaquetesSinRecoger::falta($paquete->fresh()));
        $this->assertSame(0, Casilleros::estado()['casilleros']['B2']['usados']);
        $this->assertSame([], ResumenNegocio::entregadosPorDia(now()->subDay(), now())->all());
        $this->assertSame(['Enviado a Oruro', 'gray', 'heroicon-m-paper-airplane'], VistaPaquetes::estado($paquete->fresh()));

        Livewire::test(PaquetesEntregados::class)->assertCanSeeTableRecords([$paquete])->assertSee('Enviado a Oruro')
            ->filterTable('enviados', true)->assertCanSeeTableRecords([$paquete]);
        // Entregar paquete dice a dónde fue, y en Editar no se le cambia el estado
        Livewire::test(EntregaPaquete::class)->set('busqueda', $paquete->codigo)->call('buscar')->assertSee('Enviado a Oruro')->assertSee('Se envió a Oruro el 23 de diciembre.');
        $this->actingAs($this->usuario('admin'));
        Livewire::test(EditPackage::class, ['record' => $paquete->getKey()])->assertFormFieldIsDisabled('estado')->assertSee('Enviado a Oruro');
    }

    public function test_lo_que_no_se_puede_enviar(): void
    {
        $entregado = $this->deTiendaSol([], ['estado' => 'entregado', 'fecha_entrega' => now()]);
        $aDomicilio = $this->deTiendaSol([], ['domicilio' => true, 'domicilio_estado' => 'solicitado']);
        $devolucion = $this->deTiendaSol([], ['devolucion_vendedora' => true]);

        foreach ([$entregado, $aDomicilio, $devolucion] as $p) {
            $this->assertFalse(EnvioAOtroLugar::enviar($p, $this->caja, ['a' => 'Oruro']));
        }

        // Otra persona lo entregó mientras la ventana estaba abierta
        $paquete = $this->deTiendaSol();
        Package::query()->whereKey($paquete->id)->update(['estado' => 'entregado']);
        $this->assertFalse(EnvioAOtroLugar::enviar($paquete, $this->caja, ['a' => 'Oruro'], 3, 'efectivo'));
        $this->assertSame(0, Movimiento::query()->count());

        // El repartidor no registra ni envía
        $this->assertFalse(EnvioAOtroLugar::puede($this->deTiendaSol(), $this->usuario('repartidor')));

        foreach ([[['a' => ' '], 0, null], [['a' => 'Oruro', 'el' => '2026-12-30'], 0, null], [['a' => 'Oruro'], 3, null]] as [$envio, $cobro, $metodo]) {
            try {
                EnvioAOtroLugar::enviar($this->deTiendaSol(), $this->caja, $envio, $cobro, $metodo);
                $this->fail('Se envió igual');
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
    }

    public function test_la_vendedora_el_cliente_y_la_busqueda_ven_a_donde_fue(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol')->fresh();
        $paquete = $this->deTiendaSol();
        EnvioAOtroLugar::enviar($paquete, $this->caja, ['a' => 'Oruro', 'con' => 'Flota Azul', 'guia' => '55']);
        $paquete->refresh();

        $this->get('/v/' . $vendedor->enlace)->assertOk()->assertSee(['Enviados a otro lugar', 'Enviado a Oruro', 'Se envió a Oruro el 23 de diciembre, con Flota Azul (guía 55).'])
            ->assertDontSee('Por entregar <span>', false);
        $this->get("/v/{$vendedor->enlace}/paquete/{$paquete->codigo}", ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->assertSee('Enviado a Oruro')->assertDontSee('Recordarle a mi cliente');

        $seguimiento = SeguimientoPaquete::estado($paquete);
        $this->assertSame(['enviado', 'Enviado a Oruro'], [$seguimiento['clave'], $seguimiento['titulo']]);
        $this->assertStringContainsString('comuníquese con su vendedor o con Flota Azul', $seguimiento['texto']);
        $this->assertSame('Enviado a Oruro', \App\Filament\Busqueda\BusquedaGeneral::estado($paquete));

        $resumen = ResumenDelMes::de($vendedor, now());
        $this->assertSame([1, 0, 0], [$resumen['enviados'], $resumen['por_entregar'], $resumen['entregados']]);
        $this->assertStringContainsString('• Enviados a otro lugar: 1', ResumenDelMes::mensaje($vendedor, $resumen));
        $this->assertSame(1, ReporteVendedora::de($vendedor, now())['enviados']);
    }

    public function test_ofrece_los_lugares_y_las_flotas_que_ya_se_usaron(): void
    {
        EnvioAOtroLugar::enviar($this->deTiendaSol(), $this->caja, ['a' => 'Punata', 'con' => 'Flota Azul']);
        EnvioAOtroLugar::enviar($this->deTiendaSol(), $this->caja, ['a' => 'ORURO', 'con' => 'flota azul']);

        $this->assertContains('Punata', EnvioAOtroLugar::lugares());
        $this->assertSame(1, count(array_filter(EnvioAOtroLugar::lugares(), fn (string $l): bool => mb_strtolower($l) === 'oruro')));
        $this->assertSame(['flota azul'], EnvioAOtroLugar::transportes());
    }
}
