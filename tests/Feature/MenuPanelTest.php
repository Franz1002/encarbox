<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * El menú del panel (21 de diciembre, lo aprobó Franz): arriba, sin grupo, lo de todos los días; después WhatsApp, Caja
 * y Reportes; y abajo, cerrados al abrir, Configuración (lo que se arma una vez) y Seguridad.
 */
class MenuPanelTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, list<string>> grupo => entradas, en el orden del menú */
    private function menu(): array
    {
        return collect(filament()->getNavigation())
            ->mapWithKeys(fn ($grupo): array => [(string) ($grupo->getLabel() ?? '') => collect($grupo->getItems())->map->getLabel()->values()->all()])
            ->all();
    }

    public function test_el_administrador_ve_lo_de_todos_los_dias_arriba_y_la_configuracion_abajo(): void
    {
        $admin = $this->usuario('admin');
        $admin->forceFill(['superusuario' => true])->saveQuietly();
        $this->actingAs($admin->fresh())->get('/admin')->assertOk();

        $menu = $this->menu();

        $this->assertSame(['', 'WhatsApp', 'Caja', 'Reportes', 'Configuración', 'Seguridad'], array_keys($menu));
        $this->assertSame(['Inicio', 'Entregar paquete', 'Paquetes', 'Mapa de domicilios', 'Vendedores', 'Mi ruta'], $menu['']);
        // «Simular cliente» va al final, y solo en la demo
        $this->assertSame(['Conversaciones', 'Respuestas rápidas', 'No quieren avisos', 'Costos y límite'], $menu['WhatsApp']);
        $this->assertSame(['Caja ahora', 'Cierre de caja', 'Libro de caja'], $menu['Caja']);
        $this->assertSame(['Resultado del mes', 'Reporte de domicilios', 'Calificaciones', 'Visitas del sitio', 'Incidencias'], $menu['Reportes']);
        $this->assertSame(['Casilleros', 'Zonas y precios', 'Promociones', 'QR de cobro', 'Uso de mapas', 'Sucursales', 'Usuarios'], array_values(array_diff($menu['Configuración'], ['Impresora'])));

        // Configuración y Seguridad empiezan cerrados
        $grupos = collect(filament()->getNavigation())->keyBy(fn ($grupo): string => (string) $grupo->getLabel());
        $this->assertTrue($grupos['Configuración']->isCollapsed());
        $this->assertTrue($grupos['Seguridad']->isCollapsed());
        $this->assertFalse($grupos['WhatsApp']->isCollapsed());
    }

    public function test_el_repartidor_sigue_viendo_solo_mi_ruta(): void
    {
        $this->actingAs($this->usuario('repartidor'))->get('/admin/mi-ruta')->assertOk();

        $this->assertSame(['' => ['Mi ruta']], $this->menu());
    }
}
