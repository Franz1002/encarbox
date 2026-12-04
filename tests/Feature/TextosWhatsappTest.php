<?php

namespace Tests\Feature;

use App\Models\Package;
use App\Services\CobroDomicilio;
use App\Services\DevolucionDomicilio;
use App\Services\WhatsApp\Respuestas;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Lo que Franz cambió el 4 de diciembre al revisar todos los mensajes de WhatsApp: el botón de la ubicación por su
 * nombre, el QR para retirar en la oficina, «este QR» debajo del cobro, «pendiente» en vez de «atento», los números de
 * consulta solo al final y la respuesta automática sin las direcciones wa.me.
 */
class TextosWhatsappTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function ejemplo(): Package
    {
        return (new Package)->forceFill([
            'destinatario_nombre' => 'María Fernández', 'codigo' => 'ENB-K3A7UV',
            'domicilio_monto' => 15, 'domicilio_almacenaje' => 3, 'domicilio_fecha' => '2026-12-05',
        ]);
    }

    public function test_el_pedido_de_la_ubicacion_nombra_su_boton(): void
    {
        foreach ([Respuestas::pedirUbicacion(' ENB-K3A7UV'), Respuestas::pedirOtraUbicacion(' ENB-K3A7UV')] as $texto) {
            $this->assertStringContainsString('toque «Enviar ubicación»', $texto);
            $this->assertStringNotContainsString('botón de abajo', $texto);
        }
    }

    public function test_en_la_oficina_sirve_el_qr_del_aviso(): void
    {
        $this->assertStringContainsString('Muestre el QR de la imagen de nuestro aviso o diga su número de paquete y su celular.', Respuestas::oficina($this->ejemplo(), ' ENB-K3A7UV'));
        $this->assertStringContainsString('Muestre el QR de la imagen de nuestro aviso', DevolucionDomicilio::respuestaRecojo($this->ejemplo()));
    }

    public function test_el_cobro_dice_este_qr_solo_debajo_de_la_foto(): void
    {
        $this->assertStringContainsString('Puede pagar con este QR.', CobroDomicilio::mensaje($this->ejemplo(), conElQr: true));
        // «Enviar cobro a mano»: el personal manda el QR aparte
        $this->assertStringContainsString('Puede pagar con el QR que le enviamos.', CobroDomicilio::mensaje($this->ejemplo()));
    }

    public function test_pendiente_en_vez_de_atento(): void
    {
        Carbon::setTestNow('2026-12-04 10:00');

        $texto = CobroDomicilio::mensajePagoConfirmado($this->ejemplo());

        $this->assertStringContainsString('Le pedimos estar pendiente ese día.', $texto);
        $this->assertStringNotContainsString('atento', $texto);
    }

    public function test_los_numeros_de_consulta_no_van_a_mitad_del_pedido(): void
    {
        foreach ([Respuestas::pedidoRegistrado(), Respuestas::pedidoMismaDireccion(), Respuestas::lugarMarcado('ENB-K3A7UV', 'Portón negro', false)] as $texto) {
            $this->assertStringNotContainsString('62208746', $texto);
            $this->assertStringEndsWith('Antes de la entrega le confirmaremos el costo por este medio.', $texto);
        }
    }

    public function test_la_respuesta_automatica_va_sin_direcciones(): void
    {
        $texto = (string) config('encarbox.whatsapp_respuesta_automatica');

        $this->assertStringNotContainsString('wa.me', $texto);
        $this->assertStringEndsWith('Si es urgente, escríbanos al WhatsApp 62208746 o al 67547583.', $texto);
    }
}
