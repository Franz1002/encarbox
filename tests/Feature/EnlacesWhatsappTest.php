<?php

namespace Tests\Feature;

use App\Models\WhatsappMensaje;
use App\Services\WhatsApp\Conversaciones;
use App\Services\WhatsApp\Respuestas;
use App\Support\EnlacesWhatsapp;
use App\Support\TextoConEnlaces;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Los enlaces de los mensajes de WhatsApp (4 de diciembre, a pedido de Franz: en el celular del cliente se veían como
 * texto y no se podían tocar). El seguimiento sale en un botón «Ver mi paquete», la oficina como pin de mapa, y en
 * Conversaciones los enlaces del texto se tocan.
 */
class EnlacesWhatsappTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_oficina_pasa_a_pin_y_el_seguimiento_a_boton(): void
    {
        $paquete = $this->paquete();
        $url = route('seguimiento.paquete', ['codigo' => $paquete->codigo]);

        $partes = EnlacesWhatsapp::partir(Respuestas::oficina($paquete, ' ' . $paquete->codigo));

        $this->assertTrue($partes['oficina']);
        $this->assertSame(['texto' => 'Ver mi paquete', 'url' => $url], $partes['boton']);
        $this->assertStringNotContainsString('http', $partes['texto']);
        $this->assertStringNotContainsString('Ver en el mapa', $partes['texto']);
        $this->assertStringContainsString("Horario: {$this->horario()}.\n\nMuestre el QR de la imagen", $partes['texto'], 'sin un renglón vacío de más');
        $this->assertStringEndsWith('Puede ver su paquete con el botón de abajo.', $partes['texto']);
    }

    public function test_cada_invitacion_tiene_su_boton(): void
    {
        $url = 'https://encarbox.org/seguimiento/ENB-K3A7UV';

        $this->assertSame('Ver por dónde va', EnlacesWhatsapp::partir("En camino.\n\nPuede ver por dónde va aquí: {$url}")['boton']['texto']);
        $this->assertSame('Calificar la entrega', EnlacesWhatsapp::partir("¡Gracias!\n\n¿Cómo le fue? Cuéntenos aquí: {$url}")['boton']['texto']);

        // En medio del mensaje, la frase sigue con su punto
        $this->assertSame(
            "Confirmamos su pago.\n\nPuede seguir su paquete con el botón de abajo.\n\nLe pedimos estar pendiente.",
            EnlacesWhatsapp::partir("Confirmamos su pago.\n\nPuede seguir su paquete aquí: {$url}\n\nLe pedimos estar pendiente.")['texto'],
        );
    }

    public function test_un_texto_sin_enlaces_no_cambia(): void
    {
        $texto = 'Listo, registramos su pedido de entrega a domicilio.';

        $this->assertSame(['texto' => $texto, 'boton' => null, 'oficina' => false], EnlacesWhatsapp::partir($texto));

        // Otro enlace cualquiera no es el seguimiento: queda escrito
        $this->assertNull(EnlacesWhatsapp::partir('Mire aquí: https://encarbox.org/tarifas')['boton']);
    }

    public function test_en_el_panel_los_enlaces_se_tocan_y_lo_demas_queda_escapado(): void
    {
        $html = TextoConEnlaces::html('Vea: https://encarbox.org/seguimiento/ENB-K3A7UV. <b>hola</b> & chau');

        $this->assertSame(
            'Vea: <a href="https://encarbox.org/seguimiento/ENB-K3A7UV" target="_blank" rel="noopener noreferrer nofollow">'
            . 'https://encarbox.org/seguimiento/ENB-K3A7UV</a>. &lt;b&gt;hola&lt;/b&gt; &amp; chau',
            $html,
        );

        // Un cliente no puede meter un enlace a otra cosa que una página
        $this->assertStringNotContainsString('<a', TextoConEnlaces::html('javascript:alert(1)'));
        $this->assertStringNotContainsString('" onmouseover', TextoConEnlaces::html('https://x.com/"onmouseover="alert(1)'));
    }

    public function test_conversaciones_muestra_el_boton_y_el_pin_de_la_oficina(): void
    {
        $paquete = $this->paquete();
        $telefono = '59170000001';
        $url = route('seguimiento.paquete', ['codigo' => $paquete->codigo]);

        $boton = WhatsappMensaje::create([
            'package_id' => $paquete->id, 'direccion' => 'saliente', 'telefono' => $telefono, 'tipo' => 'interactive',
            'contenido' => 'Puede ver su paquete con el botón de abajo.', 'wamid' => 'wamid.b1', 'estado' => 'sent',
            'payload' => ['type' => 'interactive', 'interactive' => ['type' => 'cta_url', 'body' => ['text' => 'x'],
                'action' => ['name' => 'cta_url', 'parameters' => ['display_text' => 'Ver mi paquete', 'url' => $url]]]],
        ]);
        $pin = WhatsappMensaje::create([
            'package_id' => $paquete->id, 'direccion' => 'saliente', 'telefono' => $telefono, 'tipo' => 'location',
            'wamid' => 'wamid.b2', 'estado' => 'sent',
            'payload' => ['type' => 'location', 'location' => ['latitude' => -17.391183, 'longitude' => -66.157566, 'name' => 'Encarbox', 'address' => 'Calle Colombia #235']],
        ]);

        $hilo = Conversaciones::hilo($telefono)->keyBy('id');

        $this->assertSame(['texto' => 'Ver mi paquete', 'url' => $url], $hilo[$boton->id]['boton_enlace']);
        $this->assertSame('Encarbox', $hilo[$pin->id]['ubicacion']['nombre']);
        // La de la oficina no es una ubicación que el sistema usó para un domicilio
        $this->assertFalse($hilo[$pin->id]['ubicacion']['para_domicilio']);
    }

    private function horario(): string
    {
        return (string) config('encarbox.sitio.horario');
    }
}
