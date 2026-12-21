<?php

namespace Tests\Feature;

use App\Filament\Resources\VendedorResource\Pages\ListVendedores;
use App\Models\Package;
use App\Models\ResumenEnviado;
use App\Models\Vendedor;
use App\Services\EnlaceVendedor;
use App\Services\ResumenDelMes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El resumen del mes de los vendedores, como lo eligió Franz el 20 de noviembre: los paquetes que nos dejó ese mes y
 * cómo van ahora, con lo que pagó él al dejarlos; en su página (este mes y el anterior) y por WhatsApp desde
 * Vendedores, el mes que elija el personal, con «Ya se lo envié».
 */
class ResumenVendedorTest extends TestCase
{
    use RefreshDatabase;

    private Vendedor $vendedor;

    protected function setUp(): void
    {
        parent::setUp();
        // Un miércoles a media mañana
        Carbon::setTestNow('2026-11-18 10:00:00');
        $this->vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function deTiendaSol(string $cuando, array $columnas = []): Package
    {
        return $this->paquete(
            ['remitente_nombre' => 'Tienda Sol', 'remitente_telefono' => '70000099', 'destinatario_telefono' => '+59171234567'],
            $columnas + ['created_at' => Carbon::parse($cuando)],
        );
    }

    /** Octubre: 6 paquetes de Tienda Sol, de todo un poco; noviembre: 2 que esperan. Y lo que no tiene que contar. */
    private function unMesDeTodo(): void
    {
        $this->deTiendaSol('2026-10-01 08:05', ['estado' => 'entregado', 'remitente_pago' => 3, 'remitente_pago_metodo' => 'efectivo']);
        $this->deTiendaSol('2026-10-09 12:00', ['estado' => 'entregado', 'remitente_pago' => 3, 'remitente_pago_metodo' => 'qr']);
        $this->deTiendaSol('2026-10-15 16:30', ['estado' => 'entregado']);
        $this->deTiendaSol('2026-10-20 09:00', ['estado' => 'entregado', 'domicilio' => true]);
        $this->deTiendaSol('2026-10-28 11:00', ['domicilio' => true, 'domicilio_estado' => 'no_estaba']);
        // Se había marcado pagado por error y el administrador lo quitó: ya no cuenta como pagado
        $this->deTiendaSol('2026-10-31 23:59', ['estado' => 'abandonado', 'remitente_pago' => 0]);

        $this->deTiendaSol('2026-11-02 09:00');
        $this->deTiendaSol('2026-11-17 18:00');

        // De septiembre, de otro vendedor en octubre, y de hace más de un año: nada de eso es de octubre
        $this->deTiendaSol('2026-09-30 23:59', ['estado' => 'entregado']);
        $this->paquete(['remitente_telefono' => '70000098'], ['created_at' => Carbon::parse('2026-10-10 10:00')]);
        $this->deTiendaSol('2025-11-30 10:00', ['estado' => 'entregado']);
    }

    public function test_cuenta_los_paquetes_que_nos_dejo_ese_mes_y_como_van_ahora(): void
    {
        $this->unMesDeTodo();

        $octubre = ResumenDelMes::de($this->vendedor, Carbon::parse('2026-10-15'));
        unset($octubre['mes']);

        $this->assertSame([
            'actual' => false,
            'dejados' => 6,
            'entregados' => 4,
            'en_oficina' => 3,
            'a_domicilio' => 1,
            'por_entregar' => 1,
            'vencidos' => 1,
            // Los devueltos al remitente (28 de noviembre, App\Services\DevolucionRemitente): ese mes, ninguno
            'devueltos' => 0,
            'pagados' => 2,
            'pagado' => 6.0,
        ], $octubre);

        $noviembre = ResumenDelMes::de($this->vendedor, now());
        $this->assertTrue($noviembre['actual']);
        $this->assertSame([2, 0, 2, 0.0], [$noviembre['dejados'], $noviembre['entregados'], $noviembre['por_entregar'], $noviembre['pagado']]);
        $this->assertTrue($noviembre['mes']->eq(Carbon::parse('2026-11-01')));
    }

    public function test_el_mensaje_va_en_renglones_y_sin_lo_que_es_cero(): void
    {
        $this->unMesDeTodo();
        $url = $this->vendedor->url();

        $this->assertSame(
            "Hola, Tienda Sol. Le escribimos de Encarbox con su resumen de octubre:\n"
            . "• Paquetes que nos dejó: 6\n"
            . "• Entregados: 4 (3 en la oficina y 1 a domicilio)\n"
            . "• Por entregar: 1\n"
            . "• Pasaron el plazo de custodia: 1\n"
            . "• Almacenaje que pagó al dejarlos: Bs 6 (2 paquetes)\n"
            . "Puede ver cómo van sus paquetes en su enlace: {$url}\n"
            . '¡Gracias por confiar en nosotros!',
            ResumenDelMes::mensaje($this->vendedor, ResumenDelMes::de($this->vendedor, Carbon::parse('2026-10-01'))),
        );

        // El de ahora dice "hasta hoy"; sin entregados, sin pagos y sin vencidos, esos renglones no van
        $this->assertSame(
            "Hola, Tienda Sol. Le escribimos de Encarbox con su resumen de noviembre, hasta hoy:\n"
            . "• Paquetes que nos dejó: 2\n"
            . "• Por entregar: 2\n"
            . "Puede ver cómo van sus paquetes en su enlace: {$url}\n"
            . '¡Gracias por confiar en nosotros!',
            ResumenDelMes::mensaje($this->vendedor, ResumenDelMes::de($this->vendedor, now())),
        );

        // Todo entregado en un solo lado, un solo pago, y de otro año: el año va con el mes
        $this->deTiendaSol('2025-12-05 10:00', ['estado' => 'entregado', 'domicilio' => true, 'remitente_pago' => 5, 'remitente_pago_metodo' => 'efectivo']);
        $diciembre = ResumenDelMes::mensaje($this->vendedor, ResumenDelMes::de($this->vendedor, Carbon::parse('2025-12-01')));
        $this->assertStringContainsString("con su resumen de diciembre de 2025:\n", $diciembre);
        $this->assertStringContainsString("• Entregados: 1 (a domicilio)\n", $diciembre);
        $this->assertStringContainsString("• Almacenaje que pagó al dejarlos: Bs 5 (1 paquete)\n", $diciembre);
        $this->assertStringNotContainsString('Por entregar', $diciembre);

        // Un mes sin paquetes no tiene mensaje
        $this->assertNull(ResumenDelMes::mensaje($this->vendedor, ResumenDelMes::de($this->vendedor, Carbon::parse('2026-08-01'))));

        // El WhatsApp de la oficina con el mensaje ya escrito; sin mensaje, o con un celular que no sirve, no hay enlace
        $mensaje = ResumenDelMes::mensaje($this->vendedor, ResumenDelMes::de($this->vendedor, now()));
        $this->assertSame('https://wa.me/59170000099?text=' . rawurlencode($mensaje), ResumenDelMes::enlaceWhatsapp($this->vendedor, $mensaje));
        $this->assertNull(ResumenDelMes::enlaceWhatsapp($this->vendedor, null));
    }

    public function test_los_meses_que_se_pueden_elegir_y_el_que_viene_elegido(): void
    {
        $this->unMesDeTodo();
        $this->deTiendaSol('2025-12-05 10:00');

        // Los últimos 12 con paquetes, el más nuevo primero; el de noviembre del año pasado ya no entra
        $meses = ResumenDelMes::meses($this->vendedor);
        $this->assertSame([
            '2026-11' => 'Noviembre, hasta hoy',
            '2026-10' => 'Octubre',
            '2026-09' => 'Septiembre',
            '2025-12' => 'Diciembre de 2025',
        ], $meses);

        // Viene elegido el mes pasado; si ese mes no dejó nada, el más nuevo con paquetes
        $this->assertSame('2026-10', ResumenDelMes::sugerido($meses));
        $this->assertSame('2026-11', ResumenDelMes::sugerido(['2026-11' => 'Noviembre, hasta hoy', '2026-09' => 'Septiembre']));
        $this->assertNull(ResumenDelMes::sugerido([]));

        // Un mes escrito de otra forma no es un mes
        $this->assertNull(ResumenDelMes::desde('2026-13'));
        $this->assertNull(ResumenDelMes::desde('octubre'));
        $this->assertNull(ResumenDelMes::desde(null));
        $this->assertTrue(ResumenDelMes::desde('2026-10')->eq(Carbon::parse('2026-10-01 00:00:00')));
    }

    public function test_su_pagina_muestra_este_mes_y_el_anterior_con_lo_que_pago(): void
    {
        $this->unMesDeTodo();

        $html = (string) $this->get($this->vendedor->url())
            ->assertOk()
            ->assertSee(['Resumen por mes', 'Noviembre, hasta hoy', 'Octubre'])
            ->assertSeeInOrder(['Octubre', 'Paquetes que nos dejó', '6', 'Entregados', '4', '3 en la oficina y 1 a domicilio',
                'Por entregar', '1', 'Pasaron el plazo de custodia', '1', 'Almacenaje que pagó al dejarlos', 'Bs 6', '2 paquetes'])
            // Ni el celular de sus clientes
            ->assertDontSee('71234567')
            ->getContent();

        // «Mi mes» trae este mes y el anterior, no septiembre. Septiembre sí está en «Ver meses anteriores» de «Mis
        // paquetes» (desde el 21 de diciembre), que es otra cosa: por eso se mira solo dentro de «Mi mes»
        $miMes = \Illuminate\Support\Str::after($html, 'data-seccion="mes"');
        $this->assertStringContainsString('Octubre', $miMes);
        $this->assertStringNotContainsString('Septiembre', $miMes);
    }

    public function test_en_su_pagina_el_mes_anterior_va_solo_si_nos_dejo_algo(): void
    {
        // Empezó este mes: solo este mes
        $this->deTiendaSol('2026-11-10 10:00');
        $this->get($this->vendedor->url())->assertSee(['Resumen por mes', 'Noviembre, hasta hoy'])->assertDontSee('Octubre');

        // El mes pasado sí y este no: los dos, y este dice que todavía no
        Package::query()->delete();
        $this->deTiendaSol('2026-10-10 10:00');
        $this->get($this->vendedor->url())
            ->assertSee(['Octubre', 'Noviembre, hasta hoy', 'Todavía no nos dejó paquetes este mes.']);

        // Nada en los dos: no hay resumen
        Package::query()->delete();
        $this->deTiendaSol('2026-08-10 10:00');
        $this->assertSame([], ResumenDelMes::paraSuPagina($this->vendedor));
        $this->get($this->vendedor->url())->assertOk()->assertDontSee('Resumen por mes');
    }

    public function test_desde_vendedores_se_elige_el_mes_y_se_anota_quien_se_lo_envio(): void
    {
        $this->unMesDeTodo();
        $this->actingAs($caja = $this->usuario('cajero'));

        $octubre = ResumenDelMes::mensaje($this->vendedor, ResumenDelMes::de($this->vendedor, Carbon::parse('2026-10-01')));
        $noviembre = ResumenDelMes::mensaje($this->vendedor, ResumenDelMes::de($this->vendedor, now()));

        Livewire::test(ListVendedores::class)
            ->assertTableActionVisible('resumen', $this->vendedor)
            ->mountTableAction('resumen', $this->vendedor)
            // Viene elegido octubre, el mes pasado, con su mensaje y el botón de WhatsApp
            ->assertTableActionDataSet(['mes' => '2026-10'])
            ->assertSee([$octubre, 'Enviar por WhatsApp', 'https://wa.me/59170000099?text=' . rawurlencode($octubre)])
            // Al cambiar el mes, cambia el mensaje
            ->setTableActionData(['mes' => '2026-11'])
            ->assertSee($noviembre)
            ->assertDontSee($octubre)
            ->setTableActionData(['mes' => '2026-10'])
            ->callMountedTableAction()
            ->assertHasNoTableActionErrors()
            ->assertNotified('Anotado: le enviaste a Tienda Sol su resumen de octubre');

        $envio = ResumenEnviado::sole();
        $this->assertSame([$this->vendedor->id, '2026-10', $caja->id], [(int) $envio->vendedor_id, $envio->mes, (int) $envio->enviado_por]);
        $this->assertSame('Se lo envió ' . $caja->name . ' el 18 de noviembre a las 10:00', ResumenDelMes::enviado($this->vendedor, Carbon::parse('2026-10-01')));
        $this->assertNull(ResumenDelMes::enviado($this->vendedor, now()));

        // El mensaje lleva su enlace: si todavía no se lo habían enviado, queda anotado también
        $this->assertSame('Se lo envió ' . $caja->name . ' el 18 de noviembre', EnlaceVendedor::enviado($this->vendedor->fresh()));

        // Otra vez el mismo mes, más tarde y otra persona: queda la última
        Carbon::setTestNow('2026-11-18 16:20:00');
        $this->actingAs($admin = $this->usuario('admin'));
        Livewire::test(ListVendedores::class)
            ->mountTableAction('resumen', $this->vendedor)
            ->assertSee('El de octubre: Se lo envió ' . $caja->name . ' el 18 de noviembre a las 10:00')
            ->callMountedTableAction()
            ->assertNotified('Anotado: le enviaste a Tienda Sol su resumen de octubre');

        $this->assertSame(1, ResumenEnviado::count());
        $this->assertSame($admin->id, (int) ResumenEnviado::sole()->enviado_por);

        // El enlace se lo había enviado la cajera: eso no cambia
        $this->assertSame($caja->id, (int) $this->vendedor->fresh()->enlace_enviado_por);
    }

    public function test_un_mes_que_no_esta_en_la_lista_no_se_anota(): void
    {
        $this->unMesDeTodo();
        $this->actingAs($this->usuario('cajero'));

        // Agosto no tiene paquetes de Tienda Sol, y lo que no es un mes tampoco sirve
        foreach (['2026-08', 'octubre'] as $mes) {
            Livewire::test(ListVendedores::class)
                ->mountTableAction('resumen', $this->vendedor)
                ->setTableActionData(['mes' => $mes])
                ->callMountedTableAction()
                ->assertHasTableActionErrors(['mes']);
        }

        $this->assertSame(0, ResumenEnviado::count());
    }

    public function test_sin_paquetes_en_12_meses_no_hay_nada_que_enviar(): void
    {
        $this->deTiendaSol('2025-06-10 10:00');
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(ListVendedores::class)
            ->mountTableAction('resumen', $this->vendedor)
            ->assertSee('En los últimos 12 meses no nos dejó paquetes: no hay resumen que enviarle.')
            ->assertDontSee('Enviar por WhatsApp')
            ->assertDontSee('Ya se lo envié');

        $this->assertSame(0, ResumenEnviado::count());
    }

    public function test_si_se_borra_el_vendedor_se_van_sus_resumenes(): void
    {
        $this->deTiendaSol('2026-10-10 10:00');
        ResumenDelMes::anotarEnvio($this->vendedor, Carbon::parse('2026-10-01'), $this->usuario('cajero'));
        $this->assertSame(1, ResumenEnviado::count());

        $this->vendedor->delete();

        $this->assertSame(0, ResumenEnviado::count());
    }
}
