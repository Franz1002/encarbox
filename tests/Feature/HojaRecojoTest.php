<?php

namespace Tests\Feature;

use App\Filament\Resources\VendedorResource\Pages\ListVendedores;
use App\Http\Controllers\HojaRecojoController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * La hoja de recojo en blanco (HojaRecojoController, 22 de diciembre). Franz la eligió simple, para llenar a mano, en carta
 * acostada que se parte en dos: el original para la oficina y la copia para la vendedora, como constancia.
 */
class HojaRecojoTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_original_y_la_copia_piden_lo_mismo(): void
    {
        $html = view('pdf.hoja-recojo', HojaRecojoController::datos())->render();

        foreach (['ORIGINAL', 'COPIA', 'Para Encarbox', 'Para quien entrega'] as $una) {
            $this->assertSame(1, substr_count($html, ">{$una}<"), $una);
        }

        foreach (['>CONSTANCIA DE RECOJO<', '>Fecha<', '>Nombre o tienda<', 'class="total"', '>Nombre y firma<', '>Nombre y firma, Encarbox<'] as $dos) {
            $this->assertSame(2, substr_count($html, $dos), $dos);
        }

        // También se les recoge a vendedores y a tiendas
        $this->assertStringNotContainsStringIgnoringCase('vendedora', $html);
    }

    public function test_sale_en_una_carta_acostada_para_quienes_registran(): void
    {
        $this->actingAs($this->usuario('cajero'));
        $pdf = $this->get(route('filament.admin.vendedores.hoja-recojo'))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertSame(1, preg_match_all('#/Type\s*/Page\b(?!s)#', $pdf));
        $this->assertMatchesRegularExpression('#/MediaBox\s*\[0\.000 0\.000 792\.000 612\.000\]#', $pdf);
        Livewire::test(ListVendedores::class)->assertActionVisible('hoja_recojo');

        $this->actingAs($this->usuario('repartidor'))->get(route('filament.admin.vendedores.hoja-recojo'))->assertForbidden();
    }
}
