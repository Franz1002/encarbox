<?php

namespace Tests\Feature;

use App\Jobs\EnviarAvisoWhatsapp;
use App\Models\Package;
use App\Models\WhatsappMensaje;
use App\Services\AvisoDestinatario;
use App\Services\WhatsApp\AvisosWhatsapp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * El 5 de diciembre, al registrar un recibo de 80 paquetes, arriba salió que 80 avisos «no salieron» aunque habían
 * llegado: la plantilla con la imagen del ticket no estaba entre las del aviso. Y mientras la cola los manda de a poco,
 * no se dice que no salieron.
 */
class AvisoConImagenTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pedido(): Package
    {
        Carbon::setTestNow('2026-12-05 11:00');
        $paquete = $this->paquete();
        AvisoDestinatario::pedir($paquete);
        Carbon::setTestNow('2026-12-05 11:20');

        return $paquete->fresh();
    }

    private function enviado(Package $paquete, string $plantilla, string $estado = 'delivered'): void
    {
        WhatsappMensaje::create([
            'package_id' => $paquete->id,
            'direccion' => 'saliente',
            'telefono' => '59170000001',
            'tipo' => 'template',
            'plantilla' => $plantilla,
            'estado' => $estado,
        ]);
    }

    public function test_la_plantilla_con_imagen_es_un_aviso(): void
    {
        $this->assertContains(config('encarbox.whatsapp_plantillas.aviso_con_imagen'), AvisoDestinatario::plantillas());
    }

    public function test_un_aviso_con_imagen_que_llego_no_sale_como_que_no_salio(): void
    {
        $paquete = $this->pedido();
        $this->enviado($paquete, config('encarbox.whatsapp_plantillas.aviso_con_imagen'));

        $this->assertCount(0, AvisoDestinatario::sinEntregar());

        // Si Meta lo rechaza, sí
        WhatsappMensaje::query()->update(['estado' => 'failed']);
        $this->assertCount(1, AvisoDestinatario::sinEntregar());
    }

    public function test_un_reintento_no_manda_otra_vez_el_aviso_con_imagen(): void
    {
        $paquete = $this->pedido();
        $this->enviado($paquete, config('encarbox.whatsapp_plantillas.aviso_con_imagen'));
        Http::fake();

        (new EnviarAvisoWhatsapp($paquete->id))->handle(app(AvisosWhatsapp::class));

        Http::assertNothingSent();
        $this->assertSame(1, WhatsappMensaje::count());
    }

    public function test_mientras_espera_en_la_cola_no_se_dice_que_no_salio(): void
    {
        $paquete = $this->pedido();
        $otro = $this->paquete();
        AvisoDestinatario::pedir($otro);
        $otro->forceFill(['aviso_pedido_at' => now()->subMinutes(20)])->save();

        // El aviso del primero todavía espera su turno en la cola de la base (la del hosting)
        Queue::connection('database')->push(new EnviarAvisoWhatsapp($paquete->id));

        $this->assertSame([$otro->id], AvisoDestinatario::sinEntregar()->pluck('id')->all());
    }
}
