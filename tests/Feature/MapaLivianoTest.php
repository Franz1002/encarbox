<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * El mapa liviano (7 de diciembre, a pedido de Franz: en su celular el mapa no llegaba a cargar y al acercar o alejar
 * se trababa). Lo que hace se probó en un celular simulado con el procesador 20 veces más lento: pasa solo a liviano y
 * dibuja la mitad de puntos; en uno rápido no cambia nada. Aquí se cuida que siga puesto.
 */
class MapaLivianoTest extends TestCase
{
    public function test_el_mapa_baja_la_nitidez_si_tarda_y_lo_recuerda(): void
    {
        $mapa = (string) file_get_contents(public_path('js/mapa-encarbox.js'));

        $this->assertStringContainsString("var CLAVE_LIVIANO = 'encarbox-mapa-liviano';", $mapa);
        // Mide el mapa propio y la carga de Mapbox
        $this->assertStringContainsString('vigilarDibujo(rBase);', $mapa);
        $this->assertStringContainsString("ponerLiviano('Mapbox no cargó en '", $mapa);
        // Los lienzos a un punto por punto y Mapbox a 1,5
        $this->assertStringContainsString('m = liviano ? 1 : (L.Browser.retina ? 2 : 1);', $mapa);
        $this->assertStringContainsString('var FINURA_MAPBOX_LIVIANO = 1.5;', $mapa);
    }

    public function test_los_dos_dedos_son_del_mapa_desde_que_empieza_a_cargar(): void
    {
        $css = (string) file_get_contents(public_path('css/mapa-encarbox.css'));

        $this->assertMatchesRegularExpression('/\.mapa-encarbox,\s*\.mapa-encarbox \.leaflet-container \{\s*touch-action: none;/', $css);
    }

    public function test_el_diagnostico_se_enciende_con_la_direccion_y_no_tapa_los_toques(): void
    {
        $mapa = (string) file_get_contents(public_path('js/mapa-encarbox.js'));
        $css = (string) file_get_contents(public_path('css/mapa-encarbox.css'));

        $this->assertStringContainsString("get('mapa-diagnostico')", $mapa);
        $this->assertMatchesRegularExpression('/\.me-diagnostico \{[^}]*pointer-events: none;/s', $css);
    }

    public function test_las_animaciones_de_mi_ruta_no_repintan_la_pagina(): void
    {
        $css = (string) file_get_contents(public_path('css/mi-ruta.css'));

        // El latido y la onda solo crecen y se apagan (transform y opacity): nada de animar una sombra
        $this->assertMatchesRegularExpression('/@keyframes mr-latido \{[^}]*transform: scale\(1\); opacity/s', $css);
        preg_match('/@keyframes mr-latido \{(?:[^{}]*\{[^}]*\})*\s*\}/s', $css, $bloque);
        $this->assertNotEmpty($bloque);
        $this->assertStringNotContainsString('box-shadow', $bloque[0]);
        // Y en el modo liviano, quietas
        $this->assertStringContainsString('.eb-mapa-liviano .mapa-encarbox .mr-yo::after { animation: none; }', $css);
        $this->assertStringContainsString("classList.add('eb-mapa-liviano')", (string) file_get_contents(public_path('js/mapa-encarbox.js')));
    }

    public function test_con_mapbox_los_limites_los_dibuja_mapbox_y_no_el_lienzo(): void
    {
        $mapa = (string) file_get_contents(public_path('js/mapa-encarbox.js'));

        // Las líneas punteadas van como capas de Mapbox cuando es el fondo, y vuelven al lienzo sin él
        $this->assertStringContainsString("id: 'encarbox-limites'", $mapa);
        $this->assertStringContainsString("'line-dasharray': l.guion", $mapa);
        $this->assertStringContainsString("gl.on('style.load'", $mapa);
        $this->assertMatchesRegularExpression('/basePropia\(true\);\s*lineasEnMapbox\(\);/', $mapa);
        // Para comparar en un celular: ?mapa-limites=lienzo
        $this->assertStringContainsString("get('mapa-limites') === 'lienzo'", $mapa);
    }
}
