<?php

namespace Tests\Feature;

use App\Filament\Pages\Casilleros as PaginaCasilleros;
use App\Filament\Pages\CostosWhatsapp;
use App\Filament\Pages\EntregaPaquete;
use App\Filament\Pages\MapaDomicilios;
use App\Filament\Pages\MiRuta;
use App\Filament\Pages\QrDeCobro;
use App\Filament\Pages\UsoMapas as PaginaUsoMapas;
use App\Filament\Pages\ZonasDomicilio;
use App\Filament\Resources\UserResource;
use App\Filament\Resources\UserResource\Pages\CreateUser;
use App\Models\Package;
use App\Models\User;
use App\Services\Casilleros;
use App\Services\TarifaDomicilio;
use App\Services\UsoMapas;
use App\Services\WhatsApp\CostosWhatsapp as Costos;
use App\Support\BarraMovil;
use App\Support\Permisos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Lo que cada rol puede hacer dentro de las pantallas, según la tabla del 17 de noviembre
 * (App\Support\Permisos). Que la pantalla no muestre un botón no alcanza: aquí se prueba que el
 * sistema lo rechaza aunque el pedido llegue igual (desde la consola del navegador, por ejemplo).
 */
class PermisosPorRolTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $caja;

    private User $repartidor;

    private User $otroRepartidor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-17 10:00:00');

        $this->admin = $this->usuario('admin', ['name' => 'Admin de prueba']);
        $this->caja = $this->usuario('cajero', ['name' => 'Caja de prueba']);
        $this->repartidor = $this->usuario('repartidor', ['name' => 'Repartidor uno']);
        $this->otroRepartidor = $this->usuario('repartidor', ['name' => 'Repartidor dos']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un domicilio pagado, por entregar hoy, de un repartidor (o sin repartidor). */
    private function pagado(?User $de, string $estado = 'programado', string $telefono = '+59170000001'): Package
    {
        return $this->paquete(['destinatario_telefono' => $telefono], [
            'domicilio' => true,
            'domicilio_estado' => $estado,
            'domicilio_monto' => 15,
            'domicilio_pagado_at' => now(),
            'almacenaje_pagado' => 3,
            'domicilio_fecha' => now()->toDateString(),
            'domicilio_repartidor_id' => $de?->id,
            'domicilio_repartidor' => $de?->name,
            'domicilio_lat' => -17.39,
            'domicilio_lng' => -66.16,
        ]);
    }

    /** Un domicilio que el cliente pidió y todavía no se cobró. */
    private function porCobrar(): Package
    {
        return $this->paquete([], [
            'domicilio' => true,
            'domicilio_estado' => 'solicitado',
            'domicilio_lat' => -17.40,
            'domicilio_lng' => -66.15,
        ]);
    }

    private function ids(array $paquetes): array
    {
        return collect($paquetes)->pluck('id')->sort()->values()->all();
    }

    public function test_el_repartidor_ve_solo_sus_domicilios(): void
    {
        $mio = $this->pagado($this->repartidor);
        $ajeno = $this->pagado($this->otroRepartidor, telefono: '+59170000002');
        $this->porCobrar();

        $this->actingAs($this->repartidor);

        Livewire::test(MiRuta::class)
            ->call('misDomicilios')
            ->assertReturned(fn ($datos) => $this->ids($datos) === [$mio->id])
            // Aunque pida los de todos (o los de otro), recibe solo los suyos
            ->call('cargar', now()->toDateString(), null)
            ->assertReturned(fn ($datos) => $this->ids($datos) === [$mio->id])
            ->call('cargar', now()->toDateString(), (string) $this->otroRepartidor->id)
            ->assertReturned(fn ($datos) => $this->ids($datos) === [$mio->id]);

        // Quien cobra ve todos
        $this->actingAs($this->caja);
        Livewire::test(MapaDomicilios::class)
            ->call('cargar', now()->toDateString(), null)
            ->assertReturned(fn ($datos) => count($datos) === 3 && in_array($ajeno->id, $this->ids($datos), true));
    }

    public function test_el_repartidor_no_cobra_ni_asigna_y_marca_no_estaba_solo_en_lo_suyo(): void
    {
        $mio = $this->pagado($this->repartidor, 'en_ruta');
        $ajeno = $this->pagado($this->otroRepartidor, 'en_ruta', '+59170000002');
        $porCobrar = $this->porCobrar();

        $this->actingAs($this->repartidor);

        Livewire::test(MiRuta::class)
            ->assertActionHidden('cobrar')
            ->assertActionHidden('confirmarPago')
            ->assertActionHidden('quitarDomicilio')
            ->call('asignar', $porCobrar->id, $this->repartidor->id)
            ->assertNotified('Tu rol no puede hacer eso')
            ->call('enviarCobro', $porCobrar->id)
            ->call('noEstaba', $ajeno->id)
            ->call('noEstaba', $mio->id);

        $this->assertNull($porCobrar->fresh()->domicilio_repartidor_id);
        $this->assertSame('en_ruta', $ajeno->fresh()->domicilio_estado);
        $this->assertSame('no_estaba', $mio->fresh()->domicilio_estado);
    }

    public function test_caja_asigna_solo_con_el_pago_comprobado_y_solo_a_quien_reparte(): void
    {
        $pagado = $this->pagado(null);
        $porCobrar = $this->porCobrar();

        $this->actingAs($this->caja);

        Livewire::test(MapaDomicilios::class)
            ->call('asignar', $porCobrar->id, $this->repartidor->id)
            ->assertNotified('Tu rol no puede hacer eso')
            ->call('asignar', $pagado->id, $this->caja->id)
            ->assertNotified('Esa persona no puede repartir')
            ->call('asignar', $pagado->id, $this->repartidor->id)
            ->assertNotified('Asignado a Repartidor uno');

        $this->assertNull($porCobrar->fresh()->domicilio_repartidor_id);
        $this->assertSame($this->repartidor->id, (int) $pagado->fresh()->domicilio_repartidor_id);

        // El administrador asigna aunque todavía no esté pagado
        $this->actingAs($this->admin);
        Livewire::test(MapaDomicilios::class)->call('asignar', $porCobrar->id, $this->otroRepartidor->id);
        $this->assertSame($this->otroRepartidor->id, (int) $porCobrar->fresh()->domicilio_repartidor_id);
    }

    public function test_caja_cobra_pero_no_reparte(): void
    {
        $porCobrar = $this->porCobrar();
        $enCamino = $this->pagado($this->repartidor, 'en_ruta');

        $this->actingAs($this->caja);

        // Cobrar sí
        Livewire::test(MapaDomicilios::class)
            ->assertActionVisible('cobrar')
            ->callAction('cobrar', data: ['domicilio' => 15], arguments: ['paquete' => $porCobrar->id]);
        $this->assertSame('esperando_pago', $porCobrar->fresh()->domicilio_estado);

        // Marcar "no estaba" o entregar un domicilio, no
        Livewire::test(MapaDomicilios::class)->call('noEstaba', $enCamino->id);
        $this->assertSame('en_ruta', $enCamino->fresh()->domicilio_estado);

        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $enCamino->id)
            ->set('telefonoVerificacion', '70000001')
            ->call('confirmarEntrega')
            ->assertNotified('Esta entrega a domicilio la confirma quien la lleva, desde Mi ruta, o un administrador.');
        $this->assertSame('pendiente', $enCamino->fresh()->estado);
    }

    public function test_el_repartidor_entrega_lo_suyo_y_no_abre_otros_paquetes(): void
    {
        $mio = $this->pagado($this->repartidor, 'en_ruta');
        $ajeno = $this->pagado($this->otroRepartidor, 'en_ruta', '+59170000002');
        $deOficina = $this->paquete(['destinatario_telefono' => '+59170000003']);

        $this->actingAs($this->repartidor);

        // Ni el de otro repartidor ni uno de la oficina: no los encuentra
        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $ajeno->id)
            ->assertSet('paquete', null)
            ->set('busqueda', $deOficina->codigo)
            ->call('buscar')
            ->assertSet('paquete', null);

        // El suyo sí, y queda como quien lo llevó
        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $mio->id)
            ->set('domicilioRepartidorId', (string) $this->otroRepartidor->id)
            ->set('telefonoVerificacion', '70000001')
            ->call('confirmarEntrega');

        $mio->refresh();
        $this->assertSame('entregado', $mio->estado);
        $this->assertSame($this->repartidor->id, (int) $mio->domicilio_repartidor_id);
        $this->assertSame($this->repartidor->id, (int) $mio->entregado_por);
    }

    public function test_caja_mira_los_ajustes_sin_cambiarlos(): void
    {
        $tarifa = TarifaDomicilio::config();
        $mapbox = UsoMapas::encendido();
        $giro = UsoMapas::giroActivo();
        $cambio = Costos::tipoDeCambio();

        $this->actingAs($this->caja);

        Livewire::test(ZonasDomicilio::class)
            ->call('guardar')
            ->assertNotified('Solo un administrador puede cambiar esto');
        Livewire::test(PaginaUsoMapas::class)
            ->call('encender', ! $mapbox)
            ->call('girar', ! $giro)
            ->assertNotified('Solo un administrador puede cambiar esto');
        Livewire::test(CostosWhatsapp::class)
            ->set('cambio', '9,5')
            ->call('guardarCambio')
            ->assertNotified('Solo un administrador puede cambiar esto');
        Livewire::test(QrDeCobro::class)
            ->call('guardar')
            ->assertNotified('Solo un administrador puede cambiar esto');

        $this->assertSame($tarifa, TarifaDomicilio::config());
        $this->assertSame($mapbox, UsoMapas::encendido());
        $this->assertSame($giro, UsoMapas::giroActivo());
        $this->assertSame($cambio, Costos::tipoDeCambio());

        // El administrador sí
        $this->actingAs($this->admin);
        Livewire::test(CostosWhatsapp::class)->set('cambio', '9,5')->call('guardarCambio')->assertNotified('Tipo de cambio guardado');
        $this->assertSame(9.5, Costos::tipoDeCambio());
    }

    public function test_los_archivos_privados_segun_el_rol(): void
    {
        $paquete = $this->paquete();

        // El repartidor no abre tickets ni comprobantes. El QR de cobro sí, desde el 28 de noviembre: lo muestra para
        // cobrar en la puerta (el QR todavía no se subió: 404, no 403)
        $this->actingAs($this->repartidor);
        $this->get(route('ticket.show', ['package' => $paquete->id]))->assertForbidden();
        $this->get(route('filament.admin.qr-cobro.imagen'))->assertNotFound();
        $this->get(route('filament.admin.domicilio.comprobante', ['paquete' => $paquete->id]))->assertForbidden();
        $this->get(route('filament.admin.paquete.comprobante-remitente', ['paquete' => $paquete->id]))->assertForbidden();
        // Su lista para firmar sí (siempre la suya)
        $this->get(route('filament.admin.domicilios.lista-entregas', ['repartidor' => $this->otroRepartidor->id]))->assertOk();

        // Caja pasa el permiso (el QR todavía no se subió: 404, no 403)
        $this->actingAs($this->caja);
        $this->get(route('filament.admin.qr-cobro.imagen'))->assertNotFound();
        $this->get(route('filament.admin.paquete.comprobante-remitente', ['paquete' => $paquete->id]))->assertOk();
    }

    public function test_la_barra_del_celular_de_cada_rol(): void
    {
        $etiquetas = fn (User $quien) => collect($this->actingAs($quien) ? BarraMovil::botones() : [])->pluck('etiqueta')->all();

        $this->assertSame(['Mi ruta', 'Mapa', 'Entregar', 'Paquetes', 'Más'], $etiquetas($this->admin));
        $this->assertSame(['Mapa', 'Entregar', 'Paquetes', 'Más'], $etiquetas($this->caja));
        $this->assertSame(['Mi ruta', 'Mi cuenta'], $etiquetas($this->repartidor));
    }

    public function test_caja_usa_los_casilleros_pero_no_arma_el_mueble(): void
    {
        $this->actingAs($this->caja);

        // Armar a mano, desde la consola del navegador: la acción está escondida y no se abre
        Livewire::test(PaginaCasilleros::class)
            ->call('mountAction', 'armar')
            ->call('callMountedAction', ['filas' => 'A', 'columnas' => 2, 'otros' => 'PISO', 'lugares' => 5]);
        $this->assertFalse(Casilleros::armados());

        $this->actingAs($this->admin);
        Casilleros::armar(['filas' => 'A', 'columnas' => 2, 'otros' => 'PISO']);
        $antes = Casilleros::config();

        // Lo de todos los días, sí: "Está lleno" y "Tiene lugar"
        $this->actingAs($this->caja);
        Livewire::test(PaginaCasilleros::class)->call('marcarLleno', 'A1')->assertNotified('A1 quedó lleno');
        Livewire::test(PaginaCasilleros::class)->call('tieneLugar', 'A1')->assertNotified('A1 vuelve a tener lugar');

        // Los ajustes y cambiar el mueble, no
        Livewire::test(PaginaCasilleros::class)
            ->call('mountAction', 'ajustes')
            ->call('callMountedAction')
            ->call('mountAction', 'armar')
            ->call('callMountedAction');
        $this->assertSame($antes, Casilleros::config());
        $this->assertSame(3, \App\Models\Casillero::query()->count());
    }

    public function test_un_administrador_crea_una_cuenta_de_repartidor(): void
    {
        $this->assertSame(['admin' => 'Administrador', 'cajero' => 'Caja', 'repartidor' => 'Repartidor'], UserResource::ROLES);

        $this->actingAs($this->admin);

        Livewire::test(CreateUser::class)
            ->fillForm([
                'name' => 'Repartidor nuevo',
                'email' => 'repartidor.nuevo@ejemplo.invalid',
                'celular' => '71234567',
                'password' => 'una-clave-larga',
                'rol' => 'repartidor',
                'activo' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $nuevo = User::where('email', 'repartidor.nuevo@ejemplo.invalid')->sole();
        $this->assertTrue($nuevo->hasRole('repartidor'));
        $this->assertTrue(Permisos::puede(Permisos::REPARTIR, $nuevo));
        $this->assertFalse(Permisos::puede(Permisos::REGISTRAR, $nuevo));
    }
}
