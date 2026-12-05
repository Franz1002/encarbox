<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Los mapas: el botón de pantalla completa y el acercamiento hasta 19 (5 de diciembre, a pedido de Franz). Lo que hace
 * el botón se probó en el navegador; aquí se cuida que siga puesto donde va y que no se cuele donde no.
 */
class MapaPantallaCompletaTest extends TestCase
{
    private function js(string $archivo): string
    {
        return (string) file_get_contents(public_path('js/' . $archivo));
    }

    public function test_todos_los_mapas_traen_el_boton_menos_mi_ruta_que_tiene_el_suyo(): void
    {
        $mapa = $this->js('mapa-encarbox.js');
        $this->assertStringContainsString("'me-completa-btn'", $mapa);
        $this->assertStringContainsString('pantallaCompleta: true', $mapa);
        // Se sale también con el gesto de atrás y con Escape
        $this->assertStringContainsString("addEventListener('popstate', completaAtras)", $mapa);
        $this->assertStringContainsString("addEventListener('keydown', completaTecla)", $mapa);

        $this->assertStringContainsString('pantallaCompleta: false', $this->js('mi-ruta.js'));
        // En el Mapa de domicilios va el mapa con su ficha encima
        $this->assertStringContainsString('pantallaCompleta: this.$refs.mapa.parentElement', $this->js('mapa-domicilios.js'));
    }

    public function test_la_pantalla_completa_queda_debajo_de_las_ventanas_de_filament(): void
    {
        $css = (string) file_get_contents(public_path('css/mapa-encarbox.css'));
        $this->assertMatchesRegularExpression('/\.me-completa \{[^}]*z-index: 39/s', $css);
    }

    public function test_se_acerca_hasta_19(): void
    {
        $this->assertStringContainsString('var MAX_ZOOM = 19;', $this->js('mapa-encarbox.js'));
        $this->assertStringContainsString('maxZoom: MAX_ZOOM', $this->js('mapa-encarbox.js'));
    }
}
