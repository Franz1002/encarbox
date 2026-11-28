<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Filament\Resources\PackageResource\Pages\PaquetesEnOficina;
use App\Filament\Resources\PackageResource\Pages\PaquetesEntregados;
use App\Models\Bitacora;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\User;
use App\Models\Vendedor;
use App\Services\Casilleros;
use App\Services\DevolucionRemitente;
use App\Services\PaquetesSinRecoger;
use App\Services\ResumenDelMes;
use App\Services\ResumenNegocio;
use App\Services\SeguimientoPaquete;
use App\Support\VistaPaquetes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * «Devolver al remitente» (28 de noviembre): el comprador canceló y el paquete vuelve a quien lo envió. Un estado propio,
 * «devuelto», que no cuenta como entregado; sin cobro de entrada; se ve en Entregados, en la página del vendedor y en el
 * seguimiento; administradores y caja; queda en la bitácora.
 */
class DevolucionRemitenteTest extends TestCase
{
    use RefreshDatabase;

    private User $caja;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-28 15:20:00');
        $this->caja = $this->usuario('cajero', ['name' => 'Ana Rojas']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un paquete de Tienda Sol que llegó el miércoles 25 y espera en B4. */
    private function deTiendaSol(array $datos = [], array $columnas = []): Package
    {
        return $this->paquete($datos + [
            'remitente_nombre' => 'Tienda Sol',
            'remitente_telefono' => '+59170000099',
            'destinatario_nombre' => 'María Fernández',
            'ubicacion' => 'B4',
        ], $columnas + ['created_at' => '2026-11-25 10:00:00']);
    }

    public function test_caja_lo_devuelve_sin_cobro_y_deja_de_esperar(): void
    {
        $this->actingAs($this->caja);
        $paquete = $this->deTiendaSol();

        Livewire::test(PaquetesEnOficina::class)
            ->assertTableActionVisible('devolver_remitente', $paquete)
            ->mountTableAction('devolver_remitente', $paquete)
            ->assertTableActionDataSet(['motivo' => DevolucionRemitente::MOTIVO_SUGERIDO, 'sin_cobro' => true])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified($paquete->codigo . ' se devolvió al remitente');

        $paquete->refresh();
        $this->assertSame('devuelto', $paquete->estado);
        $this->assertSame('El comprador canceló el pedido', $paquete->devuelto_motivo);
        $this->assertSame($this->caja->id, (int) $paquete->devuelto_por);
        $this->assertSame(0.0, (float) $paquete->devuelto_cobro);
        $this->assertSame('Tienda Sol (remitente)', $paquete->retirado_por);
        $this->assertSame(3, (int) $paquete->dias_almacenaje);

        // Sin cobro: nada en la caja. En la bitácora, sí
        $this->assertSame(0, Movimiento::query()->count());
        $bitacora = Bitacora::query()->where('area', 'paquetes')->sole();
        $this->assertSame('Devolvió al remitente el paquete ' . $paquete->codigo, $bitacora->descripcion);
        $this->assertStringContainsString('Sin cobro (Bs 3 pendientes)', json_encode($bitacora->cambios, JSON_UNESCAPED_UNICODE));

        // Ya no espera: ni en Retiro en oficina, ni en su casillero, ni para los 7 días. Está en Entregados, con su marca
        $this->assertSame(0, VistaPaquetes::cantidades()[VistaPaquetes::OFICINA]);
        $this->assertSame(['Devuelto', 'gray', 'heroicon-m-arrow-uturn-left'], VistaPaquetes::estado($paquete));
        $this->assertFalse(PaquetesSinRecoger::falta($paquete));
        Livewire::test(PaquetesEntregados::class)
            ->assertCanSeeTableRecords([$paquete])
            ->assertSee('Devuelto al remitente')
            ->filterTable('devueltos', true)
            ->assertCanSeeTableRecords([$paquete]);

        // No cuenta como entregado
        $this->assertSame([], ResumenNegocio::entregadosPorDia(now()->subDay(), now())->all());
    }

    public function test_si_se_cobra_entra_a_la_caja_como_almacenaje(): void
    {
        $this->actingAs($this->caja);
        $paquete = $this->deTiendaSol();

        Livewire::test(PaquetesEnOficina::class)
            ->mountTableAction('devolver_remitente', $paquete)
            ->setTableActionData(['sin_cobro' => false])
            ->assertTableActionDataSet(['cobro' => 3])
            ->setTableActionData(['cobro' => 3, 'metodo' => 'qr'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors();

        $movimiento = Movimiento::query()->sole();
        $this->assertSame('registro', $movimiento->tipo);
        $this->assertSame(3.0, (float) $movimiento->monto);
        $this->assertSame('qr', $movimiento->metodo);
        $this->assertSame('Ana Rojas', $movimiento->user_nombre);
        $this->assertFalse((bool) $movimiento->modificado);
        $this->assertSame('Bs 3 por QR', DevolucionRemitente::textoCobro(3, 'qr'));
        $this->assertSame(3.0, (float) $paquete->fresh()->recargo_cobrado);
    }

    public function test_lo_que_no_se_puede_devolver(): void
    {
        $this->actingAs($this->caja);
        $entregado = $this->deTiendaSol([], ['estado' => 'entregado', 'fecha_entrega' => now()]);
        $aDomicilio = $this->deTiendaSol([], ['domicilio' => true, 'domicilio_estado' => 'solicitado']);
        $enOficina = $this->deTiendaSol();

        $this->assertFalse(DevolucionRemitente::puede($entregado));
        $this->assertFalse(DevolucionRemitente::puede($aDomicilio));
        $this->assertFalse(DevolucionRemitente::devolver($entregado, $this->caja, 'Canceló'));

        try {
            DevolucionRemitente::devolver($enOficina, $this->caja, '   ');
            $this->fail('Devolvió sin motivo');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Escribe por qué se devuelve.', $e->getMessage());
        }

        try {
            DevolucionRemitente::devolver($enOficina, $this->caja, 'Canceló', 5.0, 'tarjeta');
            $this->fail('Cobró sin decir cómo');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Elige cómo pagó.', $e->getMessage());
        }

        // Dos a la vez: cuenta una
        $copia = Package::query()->find($enOficina->id);
        $this->assertTrue(DevolucionRemitente::devolver($enOficina, $this->caja, 'Canceló'));
        $this->assertFalse(DevolucionRemitente::devolver($copia, $this->caja, 'Canceló'));
        $this->assertSame(1, Bitacora::query()->where('area', 'paquetes')->count());

        // El repartidor no lo ve ni lo puede hacer
        $repartidor = $this->usuario('repartidor');
        $this->assertFalse(DevolucionRemitente::puede($this->deTiendaSol(), $repartidor));
    }

    public function test_el_vendedor_y_el_comprador_lo_ven(): void
    {
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
        $paquete = $this->deTiendaSol(['destinatario_telefono' => '+59170004567']);
        DevolucionRemitente::devolver($paquete, $this->caja, 'El comprador canceló el pedido');

        // Su página: aparte, «Se los devolvimos», con el día; sin el motivo
        $this->get($vendedor->url())
            ->assertOk()
            ->assertSee('Se los devolvimos')
            ->assertSee('Se lo devolvimos')
            ->assertSee('28 de noviembre')
            ->assertDontSee('canceló');

        // Su resumen del mes
        $resumen = ResumenDelMes::de($vendedor, now());
        $this->assertSame(1, $resumen['devueltos']);
        $this->assertStringContainsString('• Se los devolvimos: 1', ResumenDelMes::mensaje($vendedor, $resumen));

        // El seguimiento del comprador: devuelto, sin el motivo
        $estado = SeguimientoPaquete::estado($paquete->fresh());
        $this->assertSame('devuelto', $estado['clave']);
        $this->assertSame('Se devolvió al remitente', $estado['titulo']);
        $this->assertStringNotContainsString('canceló', json_encode($estado, JSON_UNESCAPED_UNICODE));
    }

    public function test_entregar_paquete_lo_muestra_devuelto_y_el_casillero_queda_libre(): void
    {
        $this->actingAs($this->usuario('admin'));
        Casilleros::armar(['filas' => 'A B', 'columnas' => 4, 'otros' => 'PISO']);
        $paquete = $this->deTiendaSol();
        $this->assertSame([$paquete->id], Casilleros::estado()['casilleros']['B4']['paquetes']);

        DevolucionRemitente::devolver($paquete, $this->caja, 'El comprador canceló el pedido');

        $this->assertSame([], Casilleros::estado()['casilleros']['B4']['paquetes']);
        Livewire::test(EntregaPaquete::class)
            ->set('busqueda', $paquete->codigo)
            ->call('buscar')
            ->assertSee('Devuelto al remitente')
            ->assertSee('El comprador canceló el pedido')
            ->assertDontSee('Confirmar entrega');
    }
}
