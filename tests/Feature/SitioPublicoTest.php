<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** El sitio web público: abre sin sesión y nunca muestra datos de clientes. */
class SitioPublicoTest extends TestCase
{
    use RefreshDatabase;

    public static function paginas(): array
    {
        return [
            'inicio' => ['/'],
            'servicios' => ['/servicios'],
            'vendedores' => ['/vendedores'],
            'cómo funciona' => ['/como-funciona'],
            'tarifas' => ['/tarifas'],
            'cómo llegar' => ['/como-llegar'],
            'privacidad' => ['/privacidad'],
            'términos' => ['/terminos'],
            // Sin los 4 dígitos, el seguimiento no muestra nada del paquete (mira SeguimientoPaqueteTest)
            'seguimiento' => ['/seguimiento'],
        ];
    }

    #[DataProvider('paginas')]
    public function test_cada_pagina_abre_y_no_muestra_clientes(string $ruta): void
    {
        $this->paquete([
            'destinatario_nombre' => 'Destinataria Secreta Prueba',
            'destinatario_telefono' => '+59171234567',
            'remitente_nombre' => 'Remitente Secreto Prueba',
        ]);

        $this->get($ruta)
            ->assertOk()
            ->assertDontSee('Destinataria Secreta Prueba')
            ->assertDontSee('Remitente Secreto Prueba')
            ->assertDontSee('71234567');
    }

    /** Desde el 28 de noviembre también se cobra en la puerta (CobrarEnLaPuertaTest): el sitio no puede decir que nunca. */
    public function test_ninguna_pagina_promete_que_en_la_puerta_no_se_cobra(): void
    {
        foreach (self::paginas() as $nombre => [$ruta]) {
            $texto = mb_strtolower(preg_replace('/\s+/u', ' ', strip_tags((string) $this->get($ruta)->getContent())));

            foreach (['en la puerta no se cobra', 'nunca te pedirá dinero', 'se paga por adelantado con qr'] as $promesa) {
                $this->assertStringNotContainsString($promesa, $texto, "{$nombre}: {$promesa}");
            }
        }

        $this->get('/servicios')->assertSee('Solo cobra en la puerta si lo coordinaste antes con la oficina.');
        $this->get('/tarifas')->assertSee('O al recibirlo, en efectivo o con QR, si lo coordinas con la oficina.');
    }

    /** La página de vendedores (22 de diciembre, 1A y 2A): primero el formulario, y las capturas de la app. */
    public function test_vendedores_lleva_primero_al_formulario_y_muestra_la_app(): void
    {
        $html = (string) $this->get('/vendedores')->assertOk()->assertSee('Tus paquetes, en tu celular')->getContent();

        $this->assertMatchesRegularExpression('/<div class="acciones">\s*<a class="boton" href="#quiero-ser-vendedor">/', $html);
        $this->assertSame(1, preg_match_all('/id="quiero-ser-vendedor"/', $html));

        foreach (['app-paquetes', 'app-recordar', 'app-clientes', 'app-recojo'] as $captura) {
            $this->assertStringContainsString("img/sitio/{$captura}.webp", $html);
        }
    }

    public function test_el_aviso_de_que_el_sistema_esta_vivo(): void
    {
        // Para un monitor externo que avise si el sitio se cae
        $this->get('/up')->assertOk();
    }

    public function test_el_webhook_del_servicio_viejo_no_existe(): void
    {
        // El servicio en Node de la V1, que se borró
        $this->post('/webhook/whatsapp-conversacion', ['telefono' => '70000001'])->assertNotFound();
    }
}
