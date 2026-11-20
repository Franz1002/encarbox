<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Filament\Resources\PackageResource\Pages\CreatePackage;
use App\Filament\Resources\PackageResource\Pages\ListPackages;
use App\Models\Bitacora;
use App\Models\Impresion;
use App\Models\Movimiento;
use App\Models\Package;
use App\Services\CobroDomicilio;
use App\Services\PagoRemitente;
use App\Services\TicketTermico;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El remitente que paga el almacenaje al dejar el paquete (20 de noviembre, a pedido de Franz; App\Services\PagoRemitente):
 * se marca paquete por paquete al registrar, paga la tarifa (los primeros 7 días) y entra a la caja en ese momento. Al
 * retirar no se cobra nada si no pasaron los 7 días; si pasaron, solo lo que sigue.
 */
class PagoRemitenteTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 10:00:00');
        config(['encarbox.impresion' => 'cola', 'encarbox.imprimir_al_registrar' => false]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function paqueteDelFormulario(string $nombre, string $celular, array $mas = []): array
    {
        return $mas + [
            'destinatario_nombre' => $nombre,
            'destinatario_telefono' => $celular,
            'descripcion' => 'Caja',
            'bultos' => 1,
            'costo_almacenaje' => 3,
            'estado_recepcion' => 'buen_estado',
            'ubicacion' => 'B4',
        ];
    }

    /**
     * El formulario con estos paquetes: el primero va en el que trae vacío, los demás con "Agregar otro paquete".
     *
     * @return array{0: Testable, 1: array<int, string>}
     */
    private function formulario(array $paquetes, array $mas = []): array
    {
        $pagina = Livewire::test(CreatePackage::class);
        $claves = [array_key_first($pagina->get('data.paquetes'))];

        for ($i = 1; $i < count($paquetes); $i++) {
            $pagina->call('mountFormComponentAction', 'data.paquetes', 'add')->call('callMountedFormComponentAction');
            $claves = array_keys($pagina->get('data.paquetes'));
        }

        $datos = $mas + ['remitente_nombre' => 'Tienda Sol', 'remitente_telefono' => '70000099', 'paquetes' => []];

        foreach (array_values($paquetes) as $i => $paquete) {
            $datos['paquetes'][$claves[$i]] = $paquete;
        }

        return [$pagina->fillForm($datos), $claves];
    }

    /** Un paquete que el remitente pagó al dejarlo, como lo deja el registro. */
    private function pagado(array $datos = [], string $metodo = 'efectivo'): Package
    {
        $paquete = $this->paquete($datos + ['lote' => 'R-01005']);
        PagoRemitente::cobrar($paquete, $metodo);

        return $paquete->fresh();
    }

    public function test_el_remitente_paga_un_paquete_al_dejarlo_y_entra_a_la_caja(): void
    {
        $this->actingAs($ana = $this->usuario('cajero', ['name' => 'Ana']));

        [$pagina] = $this->formulario([
            $this->paqueteDelFormulario('María Fernández', '70000001', ['pago_remitente' => true, 'costo_almacenaje' => 5]),
            $this->paqueteDelFormulario('Juan Rojas', '70000002'),
        ], ['pago_remitente_metodo' => 'efectivo']);

        $pagina->assertSee('Cóbrale ahora Bs 5: 1 de 2 paquetes')
            ->call('create')
            ->assertHasNoFormErrors()
            ->assertNotified();

        [$maria, $juan] = Package::query()->orderBy('id')->get()->all();
        $this->assertSame(5.0, (float) $maria->remitente_pago);
        $this->assertSame('efectivo', $maria->remitente_pago_metodo);
        $this->assertSame(5.0, (float) $maria->almacenaje_pagado);
        // El otro lo paga su destinatario al retirar, como siempre
        $this->assertSame(0.0, (float) $juan->remitente_pago);
        $this->assertSame(0.0, (float) $juan->almacenaje_pagado);

        // En la caja, ya: el primer período, con quien registró y el número de recibo
        $caja = Movimiento::sole();
        $this->assertSame('registro', $caja->tipo);
        $this->assertSame($maria->id, (int) $caja->package_id);
        $this->assertSame($maria->lote, $caja->lote);
        $this->assertSame('5.00', (string) $caja->monto);
        $this->assertSame('efectivo', $caja->metodo);
        $this->assertSame($ana->id, $caja->user_id);
        $this->assertSame('Almacenaje (primeros 7 días): lo pagó el remitente al dejarlo', $caja->concepto);
    }

    public function test_el_aviso_de_registrado_dice_lo_que_se_cobro(): void
    {
        $this->actingAs($this->usuario('cajero'));

        [$pagina] = $this->formulario([
            $this->paqueteDelFormulario('María Fernández', '70000001', ['pago_remitente' => true]),
        ], ['pago_remitente_metodo' => 'qr']);

        $pagina->call('create')->assertHasNoFormErrors();

        // Los avisos, como los toma la campana flotante de Filament (assertNotified los saca de la sesión)
        $avisos = new \Filament\Notifications\Livewire\Notifications();
        $avisos->mount();
        $registrado = $avisos->notifications->first(fn ($aviso): bool => $aviso->getTitle() === 'Paquete registrado. Código: ' . Package::sole()->codigo);

        $this->assertNotNull($registrado);
        $this->assertSame('Cobrado al remitente: Bs 3 por QR.', $registrado->getBody());
    }

    public function test_sin_decir_como_pago_no_se_registra(): void
    {
        $this->actingAs($this->usuario('cajero'));

        [$pagina] = $this->formulario([$this->paqueteDelFormulario('María Fernández', '70000001', ['pago_remitente' => true])]);

        $pagina->call('create')->assertHasFormErrors(['pago_remitente_metodo' => 'required']);

        $this->assertSame(0, Package::count());
        $this->assertSame(0, Movimiento::count());
    }

    public function test_al_retirarlo_antes_de_los_7_dias_no_se_cobra_nada(): void
    {
        $paquete = $this->pagado();
        Carbon::setTestNow('2026-11-25 10:00:00');
        $this->actingAs($this->usuario('cajero'));

        // Sin nada que cobrar no se pide «Ya cobré»
        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->assertSee('Lo pagó el remitente: no se cobra nada.')
            ->set('telefonoVerificacion', '70000001')
            ->call('confirmarEntrega');

        $this->assertSame('entregado', $paquete->fresh()->estado);
        // En la caja, solo lo que pagó el remitente al dejarlo
        $this->assertSame(['registro'], Movimiento::query()->pluck('tipo')->all());
        $this->assertSame(0, Impresion::count());
    }

    public function test_pasados_los_7_dias_se_cobra_solo_lo_que_sigue(): void
    {
        $paquete = $this->pagado();
        // 10 días: empezó el segundo período
        Carbon::setTestNow('2026-11-30 10:00:00');
        $this->actingAs($this->usuario('cajero'));

        $pagina = Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->assertSee('Lo pagó el remitente al dejarlo: Bs 3 en efectivo')
            ->set('telefonoVerificacion', '70000001')
            ->set('cobroConfirmado', true)
            ->call('confirmarEntrega');

        $this->assertSame('entregado', $paquete->fresh()->estado);
        $recargo = Movimiento::query()->where('tipo', 'recargo')->sole();
        $this->assertSame('3.00', (string) $recargo->monto);
        // El primer período no se vuelve a anotar
        $this->assertSame(1, Movimiento::query()->where('tipo', 'registro')->count());

        // Su comprobante, si lo pide: el total es lo que pagó él, sin lo del remitente
        $pagina->dispatch('imprimir-comprobante', paquete: $paquete->id);
        $bytes = base64_decode(Impresion::sole()->datos);
        $this->assertMatchesRegularExpression('/Almacenaje 10 d.as \(2 x Bs 3\.00\) +Bs 6\.00/', $bytes);
        $this->assertMatchesRegularExpression('/Lo pag. el remitente +-Bs 3\.00/', $bytes);
        $this->assertMatchesRegularExpression('/TOTAL COBRADO \(efectivo\) +Bs 3\.00/', $bytes);
    }

    public function test_el_recibo_impreso_dice_que_esta_pagado(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $uno = $this->pagado();

        TicketTermico::imprimir(TicketTermico::paquetesDelRecibo($uno), conTalones: false);
        $bytes = base64_decode(Impresion::query()->latest('id')->first()->datos);
        $this->assertMatchesRegularExpression('/Almacenaje 7 d.as: Bs 3\.00 PAGADO \(efectivo\)/', $bytes);
        $this->assertStringNotContainsString('lo paga al retirar', $bytes);

        // Con varios, cada pagado y el total
        $otro = $this->paquete(['lote' => 'R-01005', 'destinatario_nombre' => 'Juan Rojas']);
        TicketTermico::imprimir(TicketTermico::paquetesDelRecibo($uno), conTalones: false);
        $bytes = base64_decode(Impresion::query()->latest('id')->first()->datos);
        // (entre el almacenaje y el código de cada uno va el comando de la negrita: \S*)
        $this->assertMatchesRegularExpression('/Almacenaje Bs 3\.00 PAGADO +\S*' . $uno->codigo . '/', $bytes);
        $this->assertMatchesRegularExpression('/Almacenaje Bs 3\.00 +\S*' . $otro->codigo . '/', $bytes);
        $this->assertMatchesRegularExpression('/PAGADO ahora \(efectivo\) +Bs 3\.00/', $bytes);
        $this->assertStringContainsString('el que no dice PAGADO', $bytes);
        $this->assertStringContainsString($otro->codigo, $bytes);
    }

    public function test_el_domicilio_no_vuelve_a_cobrar_lo_que_pago_el_remitente(): void
    {
        $paquete = $this->pagado();

        // Pide la entrega al día siguiente: el almacenaje de los primeros 7 días ya está pagado
        $this->assertSame(['domicilio' => 15.0, 'almacenaje' => 0.0, 'total' => 15.0], CobroDomicilio::calcular($paquete, 15));
    }

    public function test_el_administrador_quita_un_pago_marcado_por_error(): void
    {
        $paquete = $this->pagado();

        // Caja no lo ve: el libro de caja lo corrige el administrador
        $this->actingAs($this->usuario('cajero'));
        Livewire::test(ListPackages::class)->assertTableActionHidden('quitar_pago_remitente', $paquete);

        $this->actingAs($this->usuario('admin', ['name' => 'Franz']));
        Livewire::test(ListPackages::class)
            ->callTableAction('quitar_pago_remitente', $paquete)
            ->assertNotified('Pago del remitente quitado');

        $paquete->refresh();
        $this->assertSame(0.0, (float) $paquete->remitente_pago);
        $this->assertNull($paquete->remitente_pago_metodo);
        $this->assertSame(0.0, (float) $paquete->almacenaje_pagado);

        // La caja no se borra: va un ajuste en negativo, con la misma forma de pago
        $ajuste = Movimiento::query()->where('tipo', 'ajuste')->sole();
        $this->assertSame('-3.00', (string) $ajuste->monto);
        $this->assertSame('efectivo', $ajuste->metodo);
        $this->assertSame(0.0, (float) Movimiento::sum('monto'));

        $anotada = Bitacora::query()->sole();
        $this->assertSame('cobros', $anotada->area);
        $this->assertSame('Quitó el pago del remitente de ' . $paquete->codigo, $anotada->descripcion);
        $this->assertSame(['Lo pagó el remitente: Bs 3 en efectivo → No'], $anotada->lineas());

        // Dos veces no: ya no tiene el pago
        $this->assertFalse(PagoRemitente::quitar($paquete));
        $this->assertSame(1, Movimiento::query()->where('tipo', 'ajuste')->count());
    }

    public function test_no_se_quita_si_su_domicilio_ya_se_cobro(): void
    {
        $paquete = $this->pagado();
        $paquete->forceFill(['domicilio' => true, 'domicilio_estado' => 'esperando_pago', 'domicilio_cobrado_at' => now()])->save();

        $this->assertFalse(PagoRemitente::sePuedeQuitar($paquete->fresh()));
        $this->assertFalse(PagoRemitente::quitar($paquete));
        $this->assertSame(3.0, (float) $paquete->fresh()->remitente_pago);
    }
}
