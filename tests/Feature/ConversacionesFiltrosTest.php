<?php

namespace Tests\Feature;

use App\Filament\Pages\Conversaciones as Pagina;
use App\Models\WhatsappMensaje;
use App\Models\WhatsappVisto;
use App\Services\WhatsApp\Conversaciones;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Conversaciones: los filtros Todos · No leídos · Le escribieron y «Ver más» para los chats antiguos (5 de diciembre,
 * a pedido de Franz: con muchos avisos por día, la lista de 80 dejaba afuera los chats viejos).
 */
class ConversacionesFiltrosTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function mensaje(string $telefono, string $direccion = 'saliente', string $tipo = 'template'): WhatsappMensaje
    {
        return WhatsappMensaje::create([
            'direccion' => $direccion,
            'telefono' => $telefono,
            'tipo' => $tipo,
            'contenido' => $direccion === 'entrante' ? 'Hola' : 'Aviso',
            'wamid' => 'wamid.' . Str::random(14),
            'estado' => $direccion === 'entrante' ? 'recibido' : 'delivered',
        ]);
    }

    /** Tres chats: uno solo con el aviso, uno que escribió y ya se leyó, y uno con algo sin leer. */
    private function tres(): void
    {
        Carbon::setTestNow('2026-12-05 10:00');
        $this->mensaje('59170000001');

        $this->mensaje('59170000002');
        $this->mensaje('59170000002', 'entrante', 'text');
        WhatsappVisto::create(['telefono' => '59170000002', 'visto_at' => now()->addMinute()]);

        $this->mensaje('59170000003');
        $this->mensaje('59170000003', 'entrante', 'text');
        Carbon::setTestNow('2026-12-05 10:05');
    }

    public function test_cada_filtro_trae_lo_suyo_y_cuenta_cuantos_hay(): void
    {
        $this->tres();

        $telefonos = fn (string $filtro) => Conversaciones::lista('', $filtro)->pluck('telefono')->sort()->values()->all();

        $this->assertSame(['59170000001', '59170000002', '59170000003'], $telefonos('todos'));
        $this->assertSame(['59170000003'], $telefonos('sin_leer'));
        $this->assertSame(['59170000002', '59170000003'], $telefonos('escribieron'));
        $this->assertSame(['todos' => 3, 'sin_leer' => 1, 'escribieron' => 2], Conversaciones::cuentas());

        // La búsqueda va dentro del filtro
        $this->assertCount(0, Conversaciones::lista('70000001', 'escribieron'));
        $this->assertCount(1, Conversaciones::lista('70000003', 'escribieron'));
    }

    public function test_ver_mas_trae_los_chats_antiguos(): void
    {
        for ($i = 0; $i < Conversaciones::MAXIMO_EN_LISTA + 5; $i++) {
            $this->mensaje('591700' . str_pad((string) $i, 5, '0', STR_PAD_LEFT));
        }
        $antiguo = '59170000000';

        $this->actingAs($this->usuario('cajero'));

        Livewire::test(Pagina::class)
            ->assertViewHas('lista', fn ($lista) => $lista->count() === Conversaciones::MAXIMO_EN_LISTA
                && ! $lista->contains('telefono', $antiguo))
            ->assertViewHas('hayMas', true)
            ->assertSee('Ver más conversaciones')
            ->call('verMas')
            ->assertViewHas('lista', fn ($lista) => $lista->count() === Conversaciones::MAXIMO_EN_LISTA + 5
                && $lista->contains('telefono', $antiguo))
            ->assertViewHas('hayMas', false)
            ->assertDontSee('Ver más conversaciones');
    }

    public function test_la_pantalla_filtra_y_vuelve_a_empezar_al_cambiar(): void
    {
        $this->tres();
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(Pagina::class)
            ->assertSee('No leídos')
            ->assertSee('Le escribieron')
            ->call('verMas')
            ->call('filtrar', 'sin_leer')
            ->assertSet('mostrar', Conversaciones::MAXIMO_EN_LISTA)
            ->assertViewHas('lista', fn ($lista) => $lista->pluck('telefono')->all() === ['59170000003'])
            ->call('filtrar', 'cualquier-cosa')
            ->assertSet('filtro', 'todos')
            // Un filtro inventado desde el navegador no rompe la página
            ->set('filtro', 'otro')
            ->assertViewHas('lista', fn ($lista) => $lista->count() === 3);
    }

    public function test_sin_nada_sin_leer_lo_dice(): void
    {
        $this->mensaje('59170000001');
        $this->actingAs($this->usuario('cajero'));

        Livewire::test(Pagina::class)
            ->call('filtrar', 'sin_leer')
            ->assertSee('No hay mensajes sin leer.');
    }
}
