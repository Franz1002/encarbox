<?php

namespace Tests\Feature;

use App\Filament\Pages\EtiquetasVendedores;
use App\Http\Controllers\EtiquetasVendedoresController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Las etiquetas en blanco para regalarles a los vendedores (27 de noviembre, a pedido de Franz): de 6 × 3 cm, para
 * llenarlas con lapicero, en una hoja adhesiva oficio, A4 o carta.
 */
class EtiquetasVendedoresTest extends TestCase
{
    use RefreshDatabase;

    public function test_las_etiquetas_entran_en_cada_hoja_sin_tocar_el_borde_que_no_se_imprime(): void
    {
        foreach (EtiquetasVendedoresController::PAPELES as $clave => $papel) {
            $columnas = EtiquetasVendedoresController::COLUMNAS;
            $margenLados = ($papel['ancho'] - $columnas * 60) / 2;
            $margenArriba = ($papel['alto'] - $papel['filas'] * 30) / 2;

            // La impresora de tinta deja unos 3 mm sin imprimir en cada borde
            $this->assertGreaterThanOrEqual(3, $margenLados, $clave);
            $this->assertGreaterThanOrEqual(3, $margenArriba, $clave);
            // Y no cabría otra fila
            $this->assertLessThan(3, ($papel['alto'] - ($papel['filas'] + 1) * 30) / 2, $clave);
        }

        $this->assertSame(30, EtiquetasVendedoresController::cuantas('oficio'));
        $this->assertSame(27, EtiquetasVendedoresController::cuantas('a4'));
        $this->assertSame(27, EtiquetasVendedoresController::cuantas('carta'));
    }

    public function test_cada_hoja_lleva_sus_etiquetas_y_sus_lineas_para_recortar(): void
    {
        $html = view('pdf.etiquetas-vendedores', [
            'papel' => EtiquetasVendedoresController::PAPELES['oficio'],
            'icono' => public_path('img/pwa/icono-192.png'),
        ])->render();

        $this->assertSame(30, substr_count($html, '<div class="etv">'));
        // 4 líneas verticales y 11 horizontales: el contorno y entre cada etiqueta
        $this->assertSame(4, substr_count($html, 'class="corte-v"'));
        $this->assertSame(11, substr_count($html, 'class="corte-h"'));
        $this->assertSame(30, substr_count($html, 'class="etv__linea etv__l2"'));
        foreach (['Para', 'Celular', 'encarbox.org'] as $texto) {
            $this->assertStringContainsString($texto, $html);
        }
    }

    public function test_sin_la_franja_azul_y_solo_para_quien_es_y_su_celular(): void
    {
        // Franz, 1 de diciembre, después de imprimirlas: la franja azul no salió bien en la impresora de tinta, y
        // «PAQUETE PARA ENTREGAR» y «Qué es» no hacían falta: mejor más espacio para escribir
        $html = view('pdf.etiquetas-vendedores', [
            'papel' => EtiquetasVendedoresController::PAPELES['a4'],
            'icono' => public_path('img/pwa/icono-192.png'),
        ])->render();

        $this->assertStringNotContainsString('PAQUETE PARA ENTREGAR', $html);
        $this->assertStringNotContainsString('Qué es', $html);
        $this->assertSame(27, substr_count($html, 'class="etv__linea etv__l2"'));
        $this->assertSame(0, substr_count($html, 'etv__l3'));

        // Ningún fondo de color: solo el blanco de la etiqueta
        preg_match_all('/background(?:-color)?\s*:\s*([^;]+);/i', $html, $fondos);
        $this->assertNotEmpty($fondos[1]);
        foreach ($fondos[1] as $fondo) {
            $this->assertContains(strtolower(trim($fondo)), ['#fff', '#ffffff', 'white'], $fondo);
        }
    }

    public function test_el_pdf_sale_en_tamano_real_en_una_sola_hoja_de_cada_papel(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $medidas = ['oficio' => '612.000 936.000', 'a4' => '595.280 841.890', 'carta' => '612.000 792.000'];
        foreach ($medidas as $clave => $medida) {
            $respuesta = $this->get(route('filament.admin.vendedores.etiquetas', ['papel' => $clave]))
                ->assertOk()
                ->assertHeader('Content-Type', 'application/pdf');

            $pdf = (string) $respuesta->getContent();
            $this->assertStringContainsString("/MediaBox [0.000 0.000 {$medida}]", $pdf, $clave);
            // Una sola hoja: cuántas se imprimen se elige en «Copias»
            $this->assertSame(1, preg_match_all('#/Type /Page\b(?!s)#', $pdf), $clave);
            // Que el visor no la achique para que entre en la hoja: las etiquetas saldrían de menos de 6 × 3 cm
            $this->assertStringContainsString('/PrintScaling /None', $pdf, $clave);
            $this->assertStringContainsString("etiquetas-vendedores-{$clave}.pdf", (string) $respuesta->headers->get('Content-Disposition'));
        }

        // Sin decir el papel, oficio
        $this->assertStringContainsString(
            '/MediaBox [0.000 0.000 612.000 936.000]',
            (string) $this->get(route('filament.admin.vendedores.etiquetas'))->assertOk()->getContent(),
        );

        // Un papel que no está
        $this->get(route('filament.admin.vendedores.etiquetas', ['papel' => 'legal']))->assertNotFound();
    }

    public function test_las_usan_administradores_y_caja_pero_no_el_repartidor(): void
    {
        $this->actingAs($this->usuario('repartidor'));
        $this->get(route('filament.admin.vendedores.etiquetas', ['papel' => 'a4']))->assertForbidden();
        $this->get(EtiquetasVendedores::getUrl())->assertForbidden();

        $this->actingAs($this->usuario('admin'));
        $this->get(route('filament.admin.vendedores.etiquetas', ['papel' => 'a4']))->assertOk();
    }

    public function test_la_pantalla_muestra_la_etiqueta_y_un_boton_por_hoja(): void
    {
        $this->actingAs($this->usuario('cajero'));

        $html = (string) $this->get(EtiquetasVendedores::getUrl())->assertOk()->getContent();

        // La misma etiqueta que el PDF, con el cubo desde la web
        $this->assertSame(1, substr_count($html, '<div class="etv">'));
        $this->assertStringContainsString('src="' . asset('img/pwa/icono-192.png') . '"', $html);

        // Un botón por hoja, en otra pestaña, con cuántas salen y su medida
        foreach (['oficio' => '30 etiquetas · 21,6 × 33 cm', 'a4' => '27 etiquetas · 21 × 29,7 cm', 'carta' => '27 etiquetas · 21,6 × 27,9 cm'] as $clave => $detalle) {
            $url = e(route('filament.admin.vendedores.etiquetas', ['papel' => $clave]));
            $this->assertMatchesRegularExpression('#<a[^>]*href="' . preg_quote($url, '#') . '"[^>]*target="_blank"#s', $html, $clave);
            $this->assertStringContainsString($detalle, $html);
        }
        $this->assertStringContainsString('nunca «Ajustar»', $html);
        // Cómo se llama el oficio en la lista de la impresora (Franz no lo encontraba, 1 de diciembre)
        $this->assertStringContainsString('«8.5 x 13»', $html);

        // En el menú, debajo de Vendedores
        Livewire::test(EtiquetasVendedores::class)->assertSee('Recorta por las líneas punteadas.');
        $this->assertSame('Vendedores', EtiquetasVendedores::getNavigationParentItem());
    }
}
