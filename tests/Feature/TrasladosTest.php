<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Filament\Pages\Traslados as Pagina;
use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Filament\Resources\PackageResource\Pages\EditPackage;
use App\Filament\Resources\PackageResource\Pages\ListPackages;
use App\Jobs\EnviarAvisoWhatsapp;
use App\Models\Bitacora;
use App\Models\Impresion;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Vendedor;
use App\Models\WhatsappMensaje;
use App\Services\AvisoDestinatario;
use App\Services\Casilleros;
use App\Services\CobroDomicilio;
use App\Services\ComprobanteRemitente;
use App\Services\EnlaceVendedor;
use App\Services\PagoRemitente;
use App\Services\PaquetesSinRecoger;
use App\Services\PlazoCustodia;
use App\Services\SeguimientoPaquete;
use App\Services\Sucursales;
use App\Services\Traslados;
use App\Services\WhatsApp\AvisosWhatsapp;
use App\Support\VistaPaquetes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El traslado entre oficinas (App\Services\Traslados; V4, paso 6, 21 de diciembre): «¿Dónde lo recoge?» en cada paquete
 * (1A), «En camino» al registrarlo, sin hoja (2B), la caja del pago del remitente se elige (3) y la vendedora lo ve (4A).
 */
class TrasladosTest extends TestCase
{
    use RefreshDatabase;

    private Sucursal $cochabamba;

    private Sucursal $quillacollo;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 10:00:00');
        Queue::fake();
        config(['encarbox.impresion' => 'cola', 'encarbox.imprimir_al_registrar' => false, 'encarbox.whatsapp_api_enabled' => true]);

        $this->cochabamba = Sucursal::query()->where('principal', true)->sole();
        $this->quillacollo = Sucursal::query()->where('nombre', 'Quillacollo')->sole();
        $this->quillacollo->forceFill(['activa' => true])->save();
        $this->actingAs($this->usuario('admin'));
        Sucursales::conOficina($this->cochabamba->getKey(), fn () => Casilleros::armar(['filas' => 'A B', 'columnas' => 3, 'otros' => 'PISO']));
        Sucursales::copiarMueble($this->quillacollo->getKey());
        auth()->logout();
        Sucursales::enPanel(true);
    }

    protected function tearDown(): void
    {
        Sucursales::enPanel(false);
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function caja(Sucursal $sucursal): User
    {
        $cuenta = $this->usuario('cajero', ['sucursal_id' => $sucursal->getKey()]);
        $this->actingAs($cuenta);
        Sucursales::olvidarFiltro();

        return $cuenta;
    }

    private function general(): User
    {
        $cuenta = $this->usuario('admin');
        $this->actingAs($cuenta);
        Sucursales::olvidarFiltro();

        return $cuenta;
    }

    /** Uno que ya va de Cochabamba a Quillacollo. */
    private function enCamino(array $datos = [], array $columnas = []): Package
    {
        return $this->paquete($datos + ['ubicacion' => 'A1'], $columnas + [
            'sucursal_id' => $this->quillacollo->getKey(), 'sucursal_origen_id' => $this->cochabamba->getKey(), 'estado' => Package::EN_CAMINO,
        ]);
    }

    private function todos()
    {
        return Package::withoutGlobalScope(Package::FILTRO_SUCURSAL);
    }

    /** @param array<string, array<string, mixed>> $paquetes por nombre del destinatario */
    private function registrar(array $paquetes, array $datos = [], ?Testable $pagina = null): Testable
    {
        $pagina ??= Livewire::test(CreatePackage::class);
        $celular = 70000010;
        $lista = [];

        foreach ($paquetes as $nombre => $mas) {
            $lista['uuid-' . count($lista)] = $mas + [
                'destinatario_nombre' => $nombre,
                'destinatario_telefono' => (string) $celular++,
                'descripcion' => 'Caja',
                'bultos' => 1,
                'costo_almacenaje' => 3,
                'estado_recepcion' => 'buen_estado',
                'fragil' => false,
                'contiene_valores' => false,
                'ubicacion' => Casilleros::AUTOMATICO,
            ];
        }

        return $pagina->set('data.paquetes', $lista)
            ->fillForm($datos + ['remitente_nombre' => 'Tienda Sol', 'remitente_telefono' => '70000099'])
            ->call('create');
    }

    public function test_un_recibo_con_uno_que_se_queda_y_otro_que_viaja(): void
    {
        // En Quillacollo, A1 ya está lleno: el casillero que se reserva es uno libre de allá
        foreach (range(1, 5) as $i) {
            $this->paquete(['ubicacion' => 'A1'], ['sucursal_id' => $this->quillacollo->getKey()]);
        }

        $this->caja($this->cochabamba);
        $this->registrar(['María Fernández' => [], 'Luis Vargas' => ['destino_id' => $this->quillacollo->getKey()], 'Ana Rojas' => []])->assertHasNoFormErrors();

        $p = $this->todos()->whereIn('destinatario_nombre', ['María Fernández', 'Luis Vargas', 'Ana Rojas'])->get()->keyBy('destinatario_nombre');
        $this->assertSame(['pendiente', $this->cochabamba->getKey(), null, 'A1'], [$p['María Fernández']->estado, $p['María Fernández']->sucursal_id, $p['María Fernández']->sucursal_origen_id, $p['María Fernández']->ubicacion]);
        $this->assertSame([Package::EN_CAMINO, $this->quillacollo->getKey(), $this->cochabamba->getKey(), 'A2'], [$p['Luis Vargas']->estado, $p['Luis Vargas']->sucursal_id, $p['Luis Vargas']->sucursal_origen_id, $p['Luis Vargas']->ubicacion]);
        // El que sigue en el recibo va con el de aquí, no con el que viaja
        $this->assertSame('A1', $p['Ana Rojas']->ubicacion);
        $this->assertCount(1, $p->pluck('lote')->unique());

        // Su lugar quedó reservado allá, y no ocupa nada aquí
        $a2 = fn (Sucursal $s): array => Sucursales::conOficina($s->getKey(), fn () => Casilleros::estado()['casilleros']['A2']);
        $this->assertSame([1, 1], [$a2($this->quillacollo)['usados'], count($a2($this->quillacollo)['por_llegar'])]);
        $this->assertSame(0, $a2($this->cochabamba)['usados']);

        // El aviso, solo a los que ya pueden recogerlo
        Queue::assertPushed(EnviarAvisoWhatsapp::class, 2);
        $this->assertNull($p['Luis Vargas']->aviso_pedido_at);
    }

    public function test_el_formulario_ofrece_las_otras_sucursales_y_no_acepta_otra_cosa(): void
    {
        $this->caja($this->cochabamba);
        $pagina = Livewire::test(CreatePackage::class)->assertSee('¿Dónde lo recoge?')->assertSee('Aquí, en Cochabamba');
        $this->registrar(['Luis Vargas' => ['destino_id' => 9999]], pagina: $pagina)->assertHasErrors(['data.paquetes.uuid-0.destino_id']);
        $this->assertSame(0, $this->todos()->count());

        // Con una sola sucursal atendiendo, nada de esto aparece
        $this->quillacollo->forceFill(['activa' => false])->save();
        Sucursales::olvidarFiltro();
        Livewire::test(CreatePackage::class)->assertDontSee('¿Dónde lo recoge?');
        $this->assertFalse(Pagina::shouldRegisterNavigation());
    }

    public function test_el_general_mirando_todas_registra_con_el_casillero_automatico(): void
    {
        $this->general();
        $pagina = Livewire::test(CreatePackage::class);
        $this->assertTrue($pagina->get('casilleroAutomatico'));

        $this->registrar(['María Fernández' => [], 'Luis Vargas' => ['destino_id' => $this->cochabamba->getKey()]], ['sucursal_id' => $this->quillacollo->getKey()], $pagina)->assertHasNoFormErrors();

        $maria = $this->todos()->where('destinatario_nombre', 'María Fernández')->sole();
        $luis = $this->todos()->where('destinatario_nombre', 'Luis Vargas')->sole();
        $this->assertSame([$this->quillacollo->getKey(), 'pendiente', 'A1'], [$maria->sucursal_id, $maria->estado, $maria->ubicacion]);
        $this->assertSame([$this->cochabamba->getKey(), $this->quillacollo->getKey(), Package::EN_CAMINO], [$luis->sucursal_id, $luis->sucursal_origen_id, $luis->estado]);
    }

    public function test_esta_lleno_es_solo_del_mueble_de_aqui(): void
    {
        $this->caja($this->cochabamba);
        $pagina = Livewire::test(CreatePackage::class);
        $pagina->set('llenosDesde', ['A1' => 'uuid-0']);
        $this->registrar(['María Fernández' => [], 'Luis Vargas' => ['destino_id' => $this->quillacollo->getKey()]], pagina: $pagina)->assertHasNoFormErrors();

        $this->assertSame('A2', $this->todos()->where('destinatario_nombre', 'María Fernández')->value('ubicacion'));
        $this->assertSame('A1', $this->todos()->where('destinatario_nombre', 'Luis Vargas')->value('ubicacion'));
        $this->assertFalse(Sucursales::conOficina($this->quillacollo->getKey(), fn () => Casilleros::estado()['casilleros']['A1']['marcado']));
    }

    public function test_lo_que_paga_el_remitente_entra_a_la_caja_que_se_elige(): void
    {
        $this->caja($this->cochabamba);
        $paga = ['pago_remitente' => true];
        $viaja = $paga + ['destino_id' => $this->quillacollo->getKey()];
        $cajaDe = fn (string $nombre): int => (int) Movimiento::withoutGlobalScopes()->where('package_id', $this->todos()->where('destinatario_nombre', $nombre)->value('id'))->sole()->sucursal_id;

        $this->registrar(['Uno' => $viaja], ['pago_remitente_metodo' => 'efectivo'])->assertHasNoFormErrors();
        $this->assertSame($this->cochabamba->getKey(), $cajaDe('Uno'));

        $this->registrar(['Dos' => $viaja, 'Tres' => $paga], ['pago_remitente_metodo' => 'qr', 'pago_remitente_caja' => 'destino'])->assertHasNoFormErrors();
        $this->assertSame($this->quillacollo->getKey(), $cajaDe('Dos'));
        // El que se queda, siempre a la de aquí
        $this->assertSame($this->cochabamba->getKey(), $cajaDe('Tres'));

        // Al quitarlo, el ajuste va a la misma caja donde entró, aunque el paquete ya sea de la otra
        $this->general();
        $uno = $this->todos()->where('destinatario_nombre', 'Uno')->sole();
        $this->assertTrue(PagoRemitente::quitar($uno));
        $this->assertSame([$this->cochabamba->getKey()], Movimiento::withoutGlobalScopes()->where('package_id', $uno->id)->pluck('sucursal_id')->unique()->values()->all());
    }

    public function test_quien_lo_mando_lo_ve_mientras_viaja_y_solo_lo_recibe_la_otra_oficina(): void
    {
        $p = $this->enCamino(['destinatario_nombre' => 'Luis Vargas']);

        $deAqui = $this->caja($this->cochabamba);
        Livewire::test(ListPackages::class)->assertCanSeeTableRecords([$p])->assertSee('En camino a Quillacollo');
        Livewire::test(Pagina::class)->assertSee('Salieron de Cochabamba')->assertSee('Luis Vargas')->call('recibir', $p->id);
        $this->assertCount(0, Traslados::recibir([$p->id], $deAqui));
        $this->assertTrue($p->fresh()->enCamino());

        $deAlla = $this->caja($this->quillacollo);
        $this->assertSame('1', Pagina::getNavigationBadge());
        Livewire::test(Pagina::class)->assertSee('Por llegar a Quillacollo')->assertSee('Cochabamba → Quillacollo')
            ->call('recibir', $p->id)->assertNotified('Se recibió 1 paquete');

        $p = $this->todos()->find($p->id);
        $this->assertSame(['pendiente', 'A1', $deAlla->id], [$p->estado, $p->ubicacion, $p->recibido_por]);
        $this->assertNotNull($p->aviso_pedido_at);
        Queue::assertPushed(EnviarAvisoWhatsapp::class, 1);
        $this->assertStringContainsString('Recibió el paquete', (string) Bitacora::query()->latest('id')->value('descripcion'));

        // Un segundo toque (o dos personas a la vez): cuenta y avisa una sola vez
        $this->assertCount(0, Traslados::recibir([$p->id], $deAlla));
        Queue::assertPushed(EnviarAvisoWhatsapp::class, 1);

        // Ya llegó: es solo de Quillacollo
        $this->caja($this->cochabamba);
        $this->assertNull(Package::find($p->id));
    }

    public function test_recibir_toda_la_lista_menos_el_que_no_llego(): void
    {
        $uno = $this->enCamino(['destinatario_nombre' => 'Uno Paz']);
        $dos = $this->enCamino(['destinatario_nombre' => 'Dos Paz', 'ubicacion' => 'A2']);
        $falta = $this->enCamino(['destinatario_nombre' => 'Falta Paz']);
        $this->caja($this->quillacollo);

        Livewire::test(Pagina::class)
            ->mountAction('recibirLista')
            ->assertActionDataSet(['paquetes' => [$uno->id, $dos->id, $falta->id]])
            // Con set y no setActionData, que sumaría estas marcas a las que ya vienen puestas
            ->set('mountedActionsData.0.paquetes', [(string) $uno->id, (string) $dos->id])
            ->callMountedAction()
            ->assertHasNoActionErrors()
            ->assertNotified('Se recibieron 2 paquetes');

        $this->assertSame(['pendiente', 'pendiente', Package::EN_CAMINO], [$uno->fresh()->estado, $dos->fresh()->estado, $falta->fresh()->estado]);
    }

    public function test_escanear_uno_detras_de_otro(): void
    {
        $p = $this->enCamino(['destinatario_nombre' => 'Luis Vargas']);
        $deAlla = $this->paquete(['destinatario_nombre' => 'Eva Soto'], ['sucursal_id' => $this->quillacollo->getKey()]);
        $deCochabamba = $this->paquete(['destinatario_nombre' => 'Ana Rojas']);
        $this->caja($this->quillacollo);
        $pagina = Livewire::test(Pagina::class);
        $talon = fn (Package $p): string => 'REF-' . str_pad((string) $p->id, 4, '0', STR_PAD_LEFT);

        $pagina->call('escaneado', $talon($p))->assertReturned(['ok' => true, 'resultado' => 'ok', 'mensaje' => 'Luis Vargas: recibido, guárdalo en A1.', 'contexto' => ['cuenta' => 'No falta ninguno']]);
        $this->assertSame('pendiente', $p->fresh()->estado);
        $pagina->call('escaneado', $talon($p))->assertReturned(fn (array $r): bool => $r['resultado'] === 'repetido');
        $pagina->call('escaneado', $talon($deAlla))->assertReturned(fn (array $r): bool => $r['resultado'] === 'revisar' && str_contains($r['mensaje'], 'no estaba en camino'));
        // Uno de la otra oficina: sin decir de quién es
        $pagina->call('escaneado', $talon($deCochabamba))->assertReturned(fn (array $r): bool => $r['resultado'] === 'revisar' && ! str_contains($r['mensaje'], 'Ana'));
        $pagina->call('escaneado', 'https://otro.negocio/x')->assertReturned(fn (array $r): bool => $r['ok'] === false);

        // Escrito a mano, solo el número del talón
        $otro = $this->enCamino(['destinatario_nombre' => 'Rosa Lima']);
        $pagina->set('escrito', (string) $otro->id)->call('anotarEscrito')->assertSee('Rosa Lima: recibido');
    }

    public function test_el_almacenaje_cuenta_desde_que_llega(): void
    {
        $p = $this->enCamino();
        $this->assertSame(0, Carbon::withTestNow('2026-12-26 10:00', fn () => $p->diasAlmacenaje()));

        // Viajó 5 días; a los 6 de llegar sigue en el primer período, y recién al octavo empieza el segundo
        Carbon::setTestNow('2026-12-26 10:00');
        Traslados::recibir([$p->id], $this->caja($this->quillacollo));
        $p->refresh();
        Carbon::setTestNow('2027-01-01 10:00');
        $this->assertSame([6, 3.0], [$p->diasAlmacenaje(), $p->almacenajeTotal()]);
        $this->assertSame(0, PaquetesSinRecoger::cuantos());
        Carbon::setTestNow('2027-01-03 10:00');
        $this->assertSame([8, 6.0, 6.0], [$p->diasAlmacenaje(), $p->almacenajeTotal(), CobroDomicilio::almacenajeAl($p, now())]);
        $this->assertSame(1, PaquetesSinRecoger::cuantos());
        $this->assertStringContainsString('desde el 26 de diciembre', PaquetesSinRecoger::mensaje($p));
    }

    public function test_no_se_entrega_mientras_viaja(): void
    {
        $p = $this->enCamino(['destinatario_telefono' => '+59170000001']);

        foreach ([[$this->cochabamba, 'Se entrega allá, cuando lo reciban.'], [$this->quillacollo, 'Si ya llegó, recíbelo primero en Traslados.']] as [$sucursal, $texto]) {
            $this->caja($sucursal);
            Livewire::test(EntregaPaquete::class)
                ->set('busqueda', $p->codigo)->call('buscar')
                ->assertSee($texto)->assertSee('En camino a Quillacollo')
                ->set('telefonoVerificacion', '70000001')->set('cobroConfirmado', true)->call('confirmarEntrega');
            $this->assertTrue($this->todos()->find($p->id)->enCamino());
        }

        $this->assertSame(0, Movimiento::withoutGlobalScopes()->count());
        $this->assertSame(0, VistaPaquetes::cantidades()[VistaPaquetes::OFICINA]);
    }

    public function test_ya_no_viaja_se_queda_donde_se_registro(): void
    {
        $this->paquete(['ubicacion' => 'A1', 'costo_almacenaje' => 15]);
        $p = $this->enCamino(['ubicacion' => 'B3']);

        // La otra oficina no lo decide
        $quien = $this->caja($this->quillacollo);

        try {
            Traslados::quedarse($p, $quien);
            $this->fail('Quillacollo no tendría que poder');
        } catch (InvalidArgumentException) {
            $this->assertTrue($p->fresh()->enCamino());
        }

        $this->caja($this->cochabamba);
        Livewire::test(Pagina::class)->callAction('quedarse', arguments: ['paquete' => $p->id])->assertNotified($p->codigo . ' ya no viaja');
        $p->refresh();
        $this->assertSame(['pendiente', $this->cochabamba->getKey(), null, 'A2', null], [$p->estado, $p->sucursal_id, $p->sucursal_origen_id, $p->ubicacion, $p->llego_at]);
        Queue::assertPushed(EnviarAvisoWhatsapp::class, 1);
    }

    public function test_la_vendedora_y_el_cliente_ven_que_viaja(): void
    {
        $p = $this->enCamino(['destinatario_nombre' => 'Luis Vargas', 'remitente_telefono' => '+59170000099']);
        $vendedor = Vendedor::anotar('70000099', 'Tienda Sol');

        $this->assertSame('En camino a Quillacollo', EnlaceVendedor::estado($p)[0]);
        $this->get('/v/' . $vendedor->enlace)->assertOk()->assertSee('En camino a Quillacollo')->assertSee('En camino a otra oficina');

        $estado = SeguimientoPaquete::estado($p);
        $this->assertSame(['en_camino', 'En camino a Quillacollo', false], [$estado['clave'], $estado['titulo'], $estado['oficina']]);
        $this->assertSame('Recibido en la oficina de Cochabamba', $estado['pasos'][0]['titulo']);

        Traslados::recibir([$p->id], $this->caja($this->quillacollo));
        $this->assertSame('En la oficina de Quillacollo', EnlaceVendedor::estado($p->fresh())[0]);
        $this->assertSame('oficina', SeguimientoPaquete::estado($p->fresh())['clave']);
    }

    public function test_el_recibo_del_remitente_sigue_entero_despues_de_que_llega(): void
    {
        $this->caja($this->cochabamba);
        $this->registrar(['María Fernández' => [], 'Luis Vargas' => ['destino_id' => $this->quillacollo->getKey()]])->assertHasNoFormErrors();
        $maria = Package::query()->where('destinatario_nombre', 'María Fernández')->sole();
        $viaja = $this->todos()->where('destinatario_nombre', 'Luis Vargas')->sole();
        Traslados::recibir([$viaja->id], $this->caja($this->quillacollo));

        $this->caja($this->cochabamba);
        $this->assertSame(['María Fernández', 'Luis Vargas'], ComprobanteRemitente::paquetes($maria)->pluck('destinatario_nombre')->all());
    }

    public function test_el_recibo_impreso_dice_donde_se_recoge_cada_uno(): void
    {
        config(['encarbox.imprimir_al_registrar' => true]);
        $this->caja($this->cochabamba);
        $impreso = fn (): string => (string) base64_decode(Impresion::query()->latest('id')->firstOrFail()->datos);

        $this->registrar(['María Fernández' => [], 'Luis Vargas' => ['destino_id' => $this->quillacollo->getKey()]])->assertHasNoFormErrors();
        $this->assertSame(1, substr_count($impreso(), 'SE RECOGE EN'));
        $this->assertStringContainsString('QUILLACOLLO', $impreso());

        // Desde 4, en su renglón de letra chica
        $this->registrar(['Uno Paz' => [], 'Dos Paz' => [], 'Tres Paz' => [], 'Cuatro Paz' => ['destino_id' => $this->quillacollo->getKey()]])->assertHasNoFormErrors();
        $this->assertMatchesRegularExpression('/Cuatro Paz.*QUILLACOLLO/', $impreso());

        // El comprobante en PDF, con la dirección
        $this->quillacollo->forceFill(['direccion' => 'Plaza Bolívar #10, Quillacollo'])->save();
        $viaja = $this->todos()->where('destinatario_nombre', 'Luis Vargas')->sole();
        $this->assertStringStartsWith('%PDF', ComprobanteRemitente::pdf(ComprobanteRemitente::paquetes($viaja))->output());
    }

    public function test_un_boton_de_whatsapp_mientras_viaja_no_pide_nada(): void
    {
        config(['services.whatsapp.token' => 'token', 'services.whatsapp.phone_number_id' => '1', 'services.whatsapp.app_secret' => 'secreto']);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.salida']]])]);
        $p = $this->enCamino(['destinatario_telefono' => '+59170000001']);
        $cuerpo = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['id' => '2', 'changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp',
            'messages' => [['from' => '59170000001', 'id' => 'wamid.1', 'timestamp' => (string) time(), 'type' => 'button', 'button' => ['payload' => 'DOMICILIO:' . $p->id, 'text' => 'Quiero domicilio']]],
        ]]]]]]);
        $this->call('POST', '/webhook/whatsapp', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_X_HUB_SIGNATURE_256' => 'sha256=' . hash_hmac('sha256', $cuerpo, 'secreto')], $cuerpo)->assertOk();

        $this->assertStringContainsString('está en camino a nuestra oficina de Quillacollo', (string) WhatsappMensaje::where('direccion', 'saliente')->latest('id')->value('contenido'));
        $this->assertNull($p->fresh()->domicilio_estado);
    }

    public function test_editar_uno_que_viaja_no_le_cambia_el_estado(): void
    {
        $p = $this->enCamino(['destinatario_nombre' => 'Luis Vargas']);
        $this->general();
        Livewire::test(EditPackage::class, ['record' => $p->getRouteKey()])
            ->assertFormSet(['estado' => Package::EN_CAMINO])
            ->fillForm(['destinatario_nombre' => 'Luis Vargas Paz', 'estado' => 'pendiente'])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(['Luis Vargas Paz', Package::EN_CAMINO], [$p->fresh()->destinatario_nombre, $p->fresh()->estado]);
    }

    public function test_mandar_a_otra_sucursal_uno_que_ya_esperaba(): void
    {
        // Lleva 10 días en Cochabamba: debe dos semanas (Bs 6). Ya se le escribió a los 7 días
        $p = $this->paquete(['destinatario_nombre' => 'Luis Vargas', 'ubicacion' => 'B2'], ['recordatorio_at' => now(), 'domicilio_estado' => 'esperando_ubicacion']);
        Carbon::setTestNow('2026-12-31 10:00');
        $this->assertSame(6.0, $p->fresh()->almacenajeTotal());

        $this->caja($this->cochabamba);
        Livewire::test(ListPackages::class)
            ->mountTableAction('mandar_sucursal', $p)
            ->assertSee('Hoy debe Bs 6 de almacenaje')
            ->assertTableActionDataSet(['destino' => $this->quillacollo->getKey()])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified($p->codigo . ' va a Quillacollo');

        $p->refresh();
        $this->assertSame([Package::EN_CAMINO, $this->quillacollo->getKey(), $this->cochabamba->getKey(), 'A1', null, null], [$p->estado, $p->sucursal_id, $p->sucursal_origen_id, $p->ubicacion, $p->recordatorio_at, $p->domicilio_estado]);
        $this->assertSame(0, Sucursales::conOficina($this->cochabamba->getKey(), fn () => Casilleros::estado()['casilleros']['B2']['usados']));
        $this->assertStringContainsString('Mandó el paquete', (string) Bitacora::query()->latest('id')->value('descripcion'));
        Queue::assertNothingPushed();
        Livewire::test(Pagina::class)->assertSee('salió hoy, 10:00');

        // Llega al día siguiente: lo que debía no se pierde, y sigue contando desde el registro
        Carbon::setTestNow('2027-01-01 10:00');
        Traslados::recibir([$p->id], $this->caja($this->quillacollo));
        $p->refresh();
        $this->assertSame([11, 6.0, 6.0], [$p->diasAlmacenaje(), $p->almacenajeTotal(), CobroDomicilio::almacenajeAl($p, now())]);
        Queue::assertPushed(EnviarAvisoWhatsapp::class, 1);

        // «Escribirle», a los 7 días de estar en Quillacollo y no el día en que llegó
        $this->assertSame([0, false], [PaquetesSinRecoger::cuantos(), PaquetesSinRecoger::lleva($p)]);
        Carbon::setTestNow('2027-01-08 10:00');
        $this->assertSame([1, true], [PaquetesSinRecoger::cuantos(), PaquetesSinRecoger::lleva($p)]);
        // El plazo de custodia, como el almacenaje: 30 días desde el 21 de diciembre
        Carbon::setTestNow('2027-01-19 10:00');
        $this->assertSame([0, false], [PlazoCustodia::porAvisar(Package::query())->count(), PlazoCustodia::cumplio($p)]);
        Carbon::setTestNow('2027-01-20 10:00');
        $this->assertSame([1, true], [PlazoCustodia::porAvisar(Package::query())->count(), PlazoCustodia::cumplio($p)]);

        // De vuelta a Cochabamba: tampoco empieza de cero
        $this->general();
        Traslados::mandar($p, $this->cochabamba->getKey(), auth()->user());
        $this->assertSame('2026-12-21', $p->fresh()->almacenajeDesde()->toDateString());
    }

    public function test_al_cliente_le_llega_otra_vez_el_aviso_con_la_direccion_de_alla(): void
    {
        config(['services.whatsapp.token' => 'token', 'services.whatsapp.phone_number_id' => '1']);
        $enviados = 0;
        Http::fake(['graph.facebook.com/*/messages' => function () use (&$enviados) {
            return Http::response(['messages' => [['id' => 'wamid.' . (++$enviados)]]]);
        }, '*' => Http::response(['id' => 'archivo', 'data' => []])]);
        $p = $this->paquete(['ubicacion' => 'A1']);
        $aviso = fn () => (new EnviarAvisoWhatsapp($p->id))->handle(app(AvisosWhatsapp::class));
        $mandados = fn (): int => WhatsappMensaje::where('package_id', $p->id)->whereIn('plantilla', AvisoDestinatario::plantillas())->count();
        $aviso();
        $aviso();
        $this->assertSame(1, $mandados());

        Carbon::setTestNow('2026-12-23 10:00');
        Traslados::mandar($p, $this->quillacollo->getKey(), $this->caja($this->cochabamba));
        $aviso();
        $this->assertSame(1, $mandados(), 'En camino no se avisa');

        Carbon::setTestNow('2026-12-24 10:00');
        Traslados::recibir([$p->id], $this->caja($this->quillacollo));
        $aviso();
        $aviso();
        $this->assertSame(2, $mandados());
    }

    public function test_lo_que_no_se_manda_a_otra_sucursal(): void
    {
        $quien = $this->caja($this->cochabamba);
        $domicilio = $this->paquete([], ['domicilio' => true, 'domicilio_estado' => 'solicitado']);
        $entregado = $this->paquete([], ['estado' => 'entregado', 'fecha_entrega' => now()]);
        $devolucion = $this->paquete([], ['devolucion_vendedora' => true]);
        // Pagó el domicilio y prefirió recogerlo aquí: hay que devolverle, y esa plata está en esta caja
        $porDevolver = $this->paquete([], ['devolucion_monto' => 15, 'devolucion_pedida_at' => now()]);
        $deAlla = $this->paquete([], ['sucursal_id' => $this->quillacollo->getKey()]);
        $normal = $this->paquete();

        foreach ([$domicilio, $entregado, $devolucion, $porDevolver, $deAlla] as $p) {
            $antes = [$p->estado, $p->sucursal_id];
            $this->assertFalse(Traslados::puedeMandar($p));

            try {
                Traslados::mandar($p, $this->quillacollo->getKey(), $quien);
                $this->fail('No se tendría que mandar');
            } catch (InvalidArgumentException) {
                $fresco = $this->todos()->find($p->id);
                $this->assertSame($antes, [$fresco->estado, $fresco->sucursal_id]);
            }
        }

        foreach ([$this->cochabamba->getKey(), 9999] as $destino) {
            try {
                Traslados::mandar($normal, $destino, $quien);
                $this->fail('Ese destino no vale');
            } catch (InvalidArgumentException) {
                $this->assertSame('pendiente', $normal->fresh()->estado);
            }
        }

        // El repartidor, no; y con una sola sucursal, el botón no aparece
        $this->actingAs($this->usuario('repartidor'));
        Sucursales::olvidarFiltro();
        $this->assertFalse(Traslados::puedeMandar($normal));
        $this->quillacollo->forceFill(['activa' => false])->save();
        $this->caja($this->cochabamba);
        Livewire::test(ListPackages::class)->assertTableActionHidden('mandar_sucursal', $normal);
    }

    public function test_uno_que_ya_esperaba_y_al_final_no_viaja_no_se_avisa_otra_vez(): void
    {
        $p = $this->paquete(['ubicacion' => 'B2']);
        $quien = $this->caja($this->cochabamba);
        Traslados::mandar($p, $this->quillacollo->getKey(), $quien);
        Livewire::test(Pagina::class)->mountAction('quedarse', ['paquete' => $p->id])->assertSee('ya tuvo su aviso de aquí')->callMountedAction();

        $p->refresh();
        $this->assertSame(['pendiente', $this->cochabamba->getKey(), null, null], [$p->estado, $p->sucursal_id, $p->sucursal_origen_id, $p->salio_at]);
        Queue::assertNothingPushed();
        $this->assertSame('2026-12-21', $p->almacenajeDesde()->toDateString());
    }

    public function test_el_repartidor_no_ve_traslados(): void
    {
        $p = $this->enCamino();
        $this->actingAs($quien = $this->usuario('repartidor'));
        Sucursales::olvidarFiltro();

        $this->assertFalse(Pagina::canAccess());
        $this->get('/admin/traslados')->assertForbidden();
        $this->assertCount(0, Traslados::recibir([$p->id], $quien));
        $this->assertTrue($p->fresh()->enCamino());
    }
}
