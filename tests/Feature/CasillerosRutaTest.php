<?php

namespace Tests\Feature;

use App\Filament\Pages\Casilleros as PantallaCasilleros;
use App\Filament\Pages\MapaDomicilios;
use App\Filament\Pages\MiRuta;
use App\Models\Package;
use App\Models\User;
use App\Services\Casilleros;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Los casilleros en la ruta (segunda parte, 19 de noviembre): cada parada dice de qué casillero sacar el paquete y el
 * número de su talón (Mi ruta lo junta arriba: "Sácalos de: C8 (2)…"), "No estaba" dice dónde guardarlo, y el menú
 * avisa cuando quedan pocos casilleros con lugar.
 */
class CasillerosRutaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-20 09:00:00');
        $this->admin = $this->usuario('admin', ['name' => 'Franz']);
        $this->actingAs($this->admin);
        Casilleros::armar(['filas' => 'A B', 'columnas' => 3, 'otros' => 'PISO, MESA']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Un domicilio pagado, por entregar hoy, de $repartidor, que espera en $casillero. */
    private function porEntregar(User $repartidor, ?string $casillero, string $estado = 'programado'): Package
    {
        return $this->paquete(['ubicacion' => $casillero], [
            'domicilio' => true,
            'domicilio_estado' => $estado,
            'domicilio_pagado_at' => now(),
            'domicilio_fecha' => now()->toDateString(),
            'domicilio_repartidor_id' => $repartidor->id,
            'domicilio_lat' => -17.39,
            'domicilio_lng' => -66.16,
        ]);
    }

    public function test_cada_parada_dice_su_casillero_y_su_talon(): void
    {
        $luis = $this->usuario('repartidor', ['name' => 'Luis']);
        $paquete = $this->porEntregar($luis, 'b-2');
        $talon = '#' . str_pad((string) $paquete->id, 4, '0', STR_PAD_LEFT);

        // En Mi ruta (el repartidor) y en el Mapa de domicilios (la oficina)
        $this->actingAs($luis);
        Livewire::test(MiRuta::class)
            ->call('misDomicilios')
            ->assertReturned(fn ($datos) => $datos[0]['casillero'] === 'B2' && $datos[0]['talon'] === $talon);

        $this->actingAs($this->usuario('cajero'));
        Livewire::test(MapaDomicilios::class)
            ->call('cargar', now()->toDateString(), null)
            ->assertReturned(fn ($datos) => collect($datos)->firstWhere('id', $paquete->id)['casillero'] === 'B2');

        // Entregado, ya no está en ningún casillero
        $paquete->forceFill(['estado' => 'entregado', 'fecha_entrega' => now()])->save();
        Livewire::test(MapaDomicilios::class)
            ->call('cargar', now()->toDateString(), null)
            ->assertReturned(fn ($datos) => collect($datos)->firstWhere('id', $paquete->id)['casillero'] === null);
    }

    public function test_no_estaba_dice_donde_guardarlo(): void
    {
        $luis = $this->usuario('repartidor', ['name' => 'Luis']);
        $paquete = $this->porEntregar($luis, 'B2', 'en_ruta');
        $sin = $this->porEntregar($luis, null, 'en_ruta');
        $this->actingAs($luis);

        Livewire::test(MiRuta::class)
            ->call('noEstaba', $paquete->id)
            ->assertNotified(Notification::make()->title('Marcado: no estaba')->body("{$paquete->codigo} vuelve a la oficina: guárdalo en B2.")->warning());

        // Sin casillero, como antes
        Livewire::test(MiRuta::class)
            ->call('noEstaba', $sin->id)
            ->assertNotified(Notification::make()->title('Marcado: no estaba')->body("{$sin->codigo} vuelve a la oficina.")->warning());

        // Su lugar lo esperó: sigue contando en B2
        $this->assertSame([$paquete->id], Casilleros::estado()['casilleros']['B2']['paquetes']);
    }

    public function test_el_menu_avisa_cuando_quedan_pocos_casilleros_con_lugar(): void
    {
        // 6 casilleros, todos con lugar: 10 o menos, en ámbar
        $this->assertSame('6', PantallaCasilleros::getNavigationBadge());
        $this->assertSame('warning', PantallaCasilleros::getNavigationBadgeColor());
        $this->assertSame('Quedan 6 casilleros con lugar', PantallaCasilleros::getNavigationBadgeTooltip());

        // Sin ninguno, en rojo
        foreach (['A1', 'A2', 'A3', 'B1', 'B2', 'B3'] as $codigo) {
            Casilleros::marcarLleno($codigo);
        }
        $this->assertSame('0', PantallaCasilleros::getNavigationBadge());
        $this->assertSame('danger', PantallaCasilleros::getNavigationBadgeColor());
        $this->assertSame('No queda ningún casillero con lugar', PantallaCasilleros::getNavigationBadgeTooltip());

        // Con más de 10 con lugar, nada: 20 casilleros, 6 llenos
        Casilleros::armar(['filas' => 'A B C D', 'columnas' => 5, 'otros' => 'PISO, MESA']);
        $this->assertNull(PantallaCasilleros::getNavigationBadge());

        // Y caja lo ve en el menú; el repartidor, no (no usa los casilleros)
        foreach (['A4', 'A5', 'B4', 'B5', 'C1', 'C2', 'C3', 'C4', 'C5', 'D1', 'D2'] as $codigo) {
            Casilleros::marcarLleno($codigo);
        }
        $this->actingAs($this->usuario('cajero'));
        $this->assertSame('3', PantallaCasilleros::getNavigationBadge());
        $this->actingAs($this->usuario('repartidor'));
        $this->assertNull(PantallaCasilleros::getNavigationBadge());
    }

    public function test_sin_el_mueble_armado_no_hay_numero(): void
    {
        \App\Models\Casillero::query()->delete();

        $this->assertNull(PantallaCasilleros::getNavigationBadge());
    }
}
