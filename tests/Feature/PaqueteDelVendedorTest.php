<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Models\Vendedor;
use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;
use App\Services\PaqueteDelVendedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Tocar un paquete en la página del vendedor (App\Services\PaqueteDelVendedor, 22 de diciembre). Franz eligió que
 * «Recordarle a mi cliente» abra el chat de su cliente, solo mientras lo espera en la oficina (2A), y que se le diga si
 * nuestro aviso le llegó (3A).
 */
class PaqueteDelVendedorTest extends TestCase
{
    use RefreshDatabase;

    private Vendedor $vendedor;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-22 10:00:00');
        $this->vendedor = Vendedor::anotar('70000099', 'Tienda Sol');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function paqueteSuyo(array $datos = [], array $columnas = []): Package
    {
        return $this->paquete($datos + ['remitente_nombre' => 'Tienda Sol', 'remitente_telefono' => '70000099', 'destinatario_nombre' => 'Ana Rojas', 'destinatario_telefono' => '+59170000001'], $columnas)->fresh();
    }

    private function aviso(Package $p, string $estado): WhatsappMensaje
    {
        return WhatsappMensaje::create(['direccion' => 'saliente', 'telefono' => '59170000001', 'tipo' => 'template', 'plantilla' => config('encarbox.whatsapp_plantillas.aviso_con_pdf'), 'estado' => $estado, 'package_id' => $p->id]);
    }

    private function ver(Package $p, bool $entera = false)
    {
        return $this->get("/v/{$this->vendedor->enlace}/paquete/{$p->codigo}", $entera ? [] : ['X-Requested-With' => 'XMLHttpRequest']);
    }

    private function pasos(Package $p): array
    {
        return array_map(fn (array $paso): array => [$paso['titulo'], $paso['estado']], PaqueteDelVendedor::pasos($p->fresh()));
    }

    public function test_el_detalle_de_uno_que_espera_en_la_oficina(): void
    {
        $p = $this->paqueteSuyo(['descripcion' => 'Zapatillas'], ['created_at' => '2026-12-20 09:30:00']);
        $this->aviso($p, 'read');

        $html = html_entity_decode((string) $this->ver($p)->assertOk()
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
            ->assertSeeInOrder([$p->codigo, 'Ana Rojas', 'Zapatillas', 'Lo recibimos', '20 de diciembre, 09:30', 'Le avisamos a su cliente', 'Esperando que lo recojan', 'Entregado'])
            ->assertSee(['Recordarle a mi cliente', 'Compartir seguimiento', 'Consultar por este paquete'])
            // Solo la parte de adentro, y sin montos
            ->assertDontSee(['<html', 'Bs ', 'Volver a mis paquetes'], false)
            ->getContent());

        // El chat de su cliente, con el mensaje de ella; compartir y consultar, sin el celular de su cliente
        $this->assertStringContainsString('https://wa.me/59170000001?text=' . rawurlencode('Hola, Ana Rojas. Le escribe Tienda Sol. Su paquete lo espera en la oficina de Encarbox: ' . config('encarbox.sitio.direccion')), $html);
        $this->assertSame(1, substr_count($html, '59170000001'));
        $this->assertStringContainsString('https://wa.me/' . config('encarbox.sitio.whatsapp') . '?text=' . rawurlencode("Hola, soy Tienda Sol. Consulto por el paquete {$p->codigo}, de Ana Rojas."), $html);

        // Sin JavaScript, su propia página
        $this->ver($p, entera: true)->assertOk()->assertSee(['Volver a mis paquetes', 'Ana Rojas'])->assertSee('<html', false);
    }

    public function test_solo_ve_los_suyos(): void
    {
        $ajeno = $this->paquete(['remitente_telefono' => '70000098', 'destinatario_nombre' => 'De Otra Tienda']);
        $this->ver($ajeno)->assertNotFound()->assertDontSee('De Otra Tienda');
        $this->get("/v/{$this->vendedor->enlace}/paquete/ENB-ZZZZZZ")->assertNotFound();
        $this->get('/v/' . str_repeat('a', 20) . "/paquete/{$ajeno->codigo}")->assertNotFound()->assertSee('Este enlace no funciona');

        // Uno suyo de hace meses, que ya no está en la lista, sí
        $viejo = $this->paqueteSuyo([], ['created_at' => now()->subDays(90), 'estado' => 'entregado', 'fecha_entrega' => now()->subDays(80)]);
        $this->ver($viejo)->assertOk()->assertSee('Entregado')->assertDontSee(['Recordarle', 'Compartir seguimiento', '59170000001']);
    }

    public function test_el_celular_de_su_cliente_solo_mientras_lo_espera_en_la_oficina(): void
    {
        foreach ([
            [['domicilio' => true, 'domicilio_estado' => 'programado', 'domicilio_pagado_at' => now()], false],
            [['domicilio' => true, 'domicilio_estado' => 'en_ruta', 'domicilio_pagado_at' => now()], false],
            [['domicilio' => true, 'domicilio_estado' => 'no_estaba', 'domicilio_no_estaba_at' => now()], true],
            [['estado' => 'devuelto', 'devuelto_at' => now()], false],
            [['estado' => 'abandonado'], false],
            [['estado' => Package::EN_CAMINO], false],
        ] as [$columnas, $esta]) {
            $p = $this->paqueteSuyo([], $columnas);
            $html = (string) $this->ver($p)->assertOk()->getContent();
            $this->assertSame($esta, str_contains($html, '59170000001'), json_encode($columnas));
        }

        // En la lista no va el de nadie
        $this->get('/v/' . $this->vendedor->enlace)->assertOk()->assertDontSee('70000001');
    }

    public function test_si_a_su_cliente_le_llego_el_aviso(): void
    {
        $p = $this->paqueteSuyo([], ['aviso_pedido_at' => now()]);
        $this->assertSame(['Le estamos avisando a su cliente', 'ahora'], $this->pasos($p)[1]);

        // Pasó una hora y nunca salió
        $p->forceFill(['aviso_pedido_at' => now()->subHours(2)])->save();
        $this->assertSame(['No le llegó nuestro aviso', 'aviso'], $this->pasos($p)[1]);
        $this->ver($p)->assertSee('Avisarle a mi cliente');

        // Salió, y después le llegó
        $mensaje = $this->aviso($p, 'sent');
        $this->assertSame(['Le enviamos el aviso a su cliente', 'hecho'], $this->pasos($p)[1]);
        $mensaje->update(['estado' => 'delivered']);
        $this->assertSame(['Le avisamos a su cliente', 'hecho'], $this->pasos($p)[1]);
        $mensaje->update(['estado' => 'failed']);
        $this->assertSame(['No le llegó nuestro aviso', 'aviso'], $this->pasos($p)[1]);

        // Tocó «No deseo avisos»
        WhatsappBaja::create(['telefono' => '59170000001', 'origen' => 'boton']);
        $this->assertSame(['Su cliente no recibe nuestros avisos', 'aviso'], $this->pasos($p)[1]);

        // La oficina ya le escribió: no se le pide a ella. Y sin haberlo pedido (WhatsApp apagado), no se dice nada
        $p->forceFill(['aviso_cerrado_at' => now()])->save();
        $this->assertCount(3, $this->pasos($p));
    }

    public function test_por_atender_junta_los_que_piden_algo_de_ella(): void
    {
        $normal = $this->paqueteSuyo(['destinatario_nombre' => 'Uno Normal']);
        $viejo = $this->paqueteSuyo(['destinatario_nombre' => 'Dos Viejo'], ['created_at' => now()->subDays(8)]);
        $noEstaba = $this->paqueteSuyo(['destinatario_nombre' => 'Tres Domicilio'], ['domicilio' => true, 'domicilio_estado' => 'no_estaba']);
        $sinAviso = $this->paqueteSuyo(['destinatario_nombre' => 'Cuatro Sin Aviso']);
        $this->aviso($sinAviso, 'failed');
        // Entregado: ya no importa si el aviso falló
        $entregado = $this->paqueteSuyo([], ['estado' => 'entregado', 'fecha_entrega' => now()]);
        $this->aviso($entregado, 'failed');

        $html = (string) $this->get('/v/' . $this->vendedor->enlace)->assertOk()
            ->assertSee('No le llegó nuestro aviso: avísele usted.')->getContent();

        $this->assertMatchesRegularExpression('#data-filtro="atender"[^>]*>\s*Por atender <span class="ven-chip__numero">3</span>#', $html);
        preg_match_all('#data-texto="([a-z ]+) enb-[a-z0-9]+"\s+data-atender#', $html, $marcados);
        $this->assertEqualsCanonicalizing(['dos viejo', 'tres domicilio', 'cuatro sin aviso'], $marcados[1]);
        $this->assertStringContainsString("/v/{$this->vendedor->enlace}/paquete/{$normal->codigo}\" data-abrir-paquete", $html);
        $this->assertSame(1, substr_count($html, 'No le llegó nuestro aviso'));
    }

    public function test_el_camino_de_un_domicilio_que_salio_dos_veces(): void
    {
        $p = $this->paqueteSuyo([], ['created_at' => '2026-12-18 09:00:00', 'domicilio' => true, 'domicilio_estado' => 'entregado', 'domicilio_pagado_at' => '2026-12-19 10:00:00',
            'domicilio_no_estaba_at' => '2026-12-20 11:00:00', 'estado' => 'entregado', 'fecha_entrega' => '2026-12-21 12:00:00']);

        $this->assertSame([['Lo recibimos', 'hecho'], ['Pidió la entrega a domicilio', 'hecho'], ['Fuimos a entregarlo y no estaba', 'hecho'], ['Entregado', 'hecho']], $this->pasos($p));
    }
}
