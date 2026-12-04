<?php

namespace Tests\Feature;

use App\Filament\Pages\EntregaPaquete;
use App\Jobs\AgradecerEntrega;
use App\Models\Package;
use App\Models\User;
use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;
use App\Services\CobroDomicilio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * El gracias al cliente al entregarle un domicilio (28 de noviembre, a pedido de Franz): un texto libre, solo si
 * escribió en las últimas 24 horas (gratis). Fuera de ese rango, con la baja o en la oficina, nada.
 */
class GraciasAlEntregarTest extends TestCase
{
    use RefreshDatabase;

    private User $repartidor;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'encarbox.whatsapp_api_enabled' => true,
            'services.whatsapp.token' => 'token-de-prueba',
            'services.whatsapp.phone_number_id' => '100000000000001',
        ]);

        $enviados = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$enviados) {
            return Http::response(['messages' => [['id' => 'wamid.salida.' . (++$enviados)]]]);
        }]);

        $this->repartidor = $this->usuario('repartidor');
    }

    /** Un domicilio con el cobro enviado y sin pagar, que el repartidor cobra en la puerta. */
    private function domicilio(): Package
    {
        $paquete = $this->paquete(['destinatario_nombre' => 'María Fernández', 'destinatario_telefono' => '+59170000001'], [
            'domicilio' => true,
            'domicilio_estado' => 'solicitado',
            'domicilio_lat' => -17.39,
            'domicilio_lng' => -66.16,
        ]);
        CobroDomicilio::cobrar($paquete, 15);
        $paquete->forceFill(['domicilio_repartidor_id' => $this->repartidor->id])->save();

        return $paquete->fresh();
    }

    private function escribio(int $horasAtras): void
    {
        $m = new WhatsappMensaje([
            'direccion' => 'entrante',
            'telefono' => '59170000001',
            'tipo' => 'text',
            'contenido' => 'Pagaré en mi casa',
            'wamid' => 'wamid.entrada.' . $horasAtras,
            'estado' => 'recibido',
        ]);
        $m->created_at = now()->subHours($horasAtras);
        $m->save();
    }

    private function entregar(Package $paquete): void
    {
        $this->actingAs($this->repartidor);

        Livewire::test(EntregaPaquete::class)
            ->call('seleccionar', $paquete->id)
            ->set('metodoCobro', 'efectivo')
            ->set('cobroConfirmado', true)
            ->set('telefonoVerificacion', '70000001')
            ->call('confirmarEntrega');

        $this->assertSame('entregado', $paquete->fresh()->estado);
    }

    private function gracias(): ?string
    {
        return WhatsappMensaje::where('direccion', 'saliente')->where('contenido', 'like', '%Gracias por confiar%')->value('contenido');
    }

    public function test_si_escribio_en_las_ultimas_24_horas_le_llega_el_gracias(): void
    {
        $paquete = $this->domicilio();
        $this->escribio(3);

        $this->entregar($paquete);

        // Desde el 3 de diciembre, con el enlace para calificar («¿Cómo le fue?», App\Services\Calificaciones)
        $this->assertSame("Hola, María. Entregamos su paquete {$paquete->codigo}. ¡Gracias por confiar en Encarbox!\n\n"
            . '¿Cómo le fue? Cuéntenos con el botón de abajo.', $this->gracias());
        // El enlace va en el botón «Calificar la entrega» (4 de diciembre)
        Http::assertSent(fn (Request $r): bool => ($r['interactive']['type'] ?? null) === 'cta_url'
            && $r['interactive']['action']['parameters']['url'] === \App\Services\SeguimientoPaquete::enlace($paquete)
            && $r['interactive']['action']['parameters']['display_text'] === 'Calificar la entrega');
    }

    public function test_pasadas_las_24_horas_no_se_manda_nada(): void
    {
        $paquete = $this->domicilio();
        $this->escribio(25);

        $this->entregar($paquete);

        $this->assertNull($this->gracias());
        Http::assertNothingSent();
    }

    public function test_si_nunca_escribio_o_pidio_la_baja_tampoco(): void
    {
        $paquete = $this->domicilio();
        $this->entregar($paquete);
        $this->assertNull($this->gracias());

        $otro = $this->domicilio();
        $this->escribio(1);
        WhatsappBaja::create(['telefono' => '59170000001']);
        $this->entregar($otro);
        $this->assertNull($this->gracias());
    }

    public function test_en_la_oficina_no_se_manda(): void
    {
        $paquete = $this->paquete(['destinatario_telefono' => '+59170000001']);
        $this->escribio(1);

        $this->assertFalse(AgradecerEntrega::corresponde(tap($paquete)->forceFill(['estado' => 'entregado'])));
    }
}
