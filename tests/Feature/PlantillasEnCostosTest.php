<?php

namespace Tests\Feature;

use App\Filament\Pages\CostosWhatsapp as Pagina;
use App\Services\WhatsApp\CostosWhatsapp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** «Costos y límite» muestra todas las plantillas, con su estado y su categoría en Meta (23 de diciembre, a pedido de Franz). */
class PlantillasEnCostosTest extends TestCase
{
    use RefreshDatabase;

    /** @param  array<string, array{0: string, 1: string}>  $cambios  nombre => [estado, categoría] */
    private function meta(array $cambios = [], array $faltan = []): void
    {
        config([
            'encarbox.whatsapp_api_enabled' => true,
            'services.whatsapp.token' => 'token-de-prueba',
            'services.whatsapp.phone_number_id' => '100000000000001',
            'services.whatsapp.waba_id' => '300000000000003',
        ]);
        $nombres = array_diff(array_values(array_diff_key(config('encarbox.whatsapp_plantillas'), ['idioma' => 1])), $faltan);

        Http::fake(fn ($pedido) => str_contains($pedido->url(), 'message_templates')
            ? Http::response(['data' => array_values(array_map(fn (string $n): array => [
                'name' => $n, 'status' => $cambios[$n][0] ?? 'APPROVED', 'category' => $cambios[$n][1] ?? 'UTILITY', 'language' => 'es',
            ], $nombres))])
            : Http::response(['data' => []]));
    }

    private function primeras(): array
    {
        return collect(CostosWhatsapp::plantillasDelSistema())->where('primera', true)->pluck('nombre')->values()->all();
    }

    public function test_estan_todas_y_dice_cual_sale(): void
    {
        $this->meta();

        $this->assertEqualsCanonicalizing(
            array_values(array_diff_key(config('encarbox.whatsapp_plantillas'), ['idioma' => 1])),
            array_column(CostosWhatsapp::plantillasDelSistema(), 'nombre'),
        );
        $this->assertSame(['aviso_paquete_imagen_v4', 'aviso_paquete_domicilio_v2', 'comprobante_remitente'], $this->primeras());
    }

    public function test_si_meta_pausa_la_nueva_sale_la_de_antes(): void
    {
        $this->meta(['aviso_paquete_imagen_v4' => ['PAUSED', 'UTILITY']], ['aviso_paquete_domicilio_v2']);

        $this->assertSame(['aviso_paquete_imagen_v3', 'aviso_paquete_domicilio_v1', 'comprobante_remitente'], $this->primeras());
    }

    public function test_avisa_si_meta_paso_a_marketing_una_que_sale(): void
    {
        $this->meta(['aviso_paquete_imagen_v4' => ['APPROVED', 'MARKETING']]);
        $this->actingAs($this->usuario('admin'));

        Livewire::test(Pagina::class)
            ->assertSee('Meta pasó a Marketing: aviso_paquete_imagen_v4.')
            ->assertSeeInOrder(['Las que salen ahora', 'aviso_paquete_imagen_v4', 'aviso_paquete_domicilio_v2', 'De respaldo', 'aviso_paquete_imagen_v3']);
    }

    public function test_con_todo_en_utilidad_no_avisa_nada(): void
    {
        $this->meta();
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(Pagina::class)->assertSee('aviso_paquete_texto_v3')->assertDontSee('Meta pasó a Marketing');
    }
}
