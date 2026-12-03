<?php

namespace Tests\Feature;

use App\Filament\Pages\Auth\MiCuenta;
use App\Jobs\AvisarAlCelular;
use App\Models\Package;
use App\Models\User;
use App\Models\WhatsappMensaje;
use App\Notifications\AvisoPanel;
use App\Services\Avisos\AvisosCelular;
use App\Services\Avisos\AvisosPanel;
use App\Services\CobroDomicilio;
use App\Support\PreferenciasAvisos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Concerns\CelularDePrueba;
use Tests\TestCase;

/**
 * Qué avisos quiere cada persona (23 de noviembre, a pedido de Franz): en "Mi cuenta", por grupos (domicilios y cobros,
 * mensajes de clientes, impresora), la campana y el celular por separado, y si la campana suena. Sin elegir, todo
 * encendido, como hasta entonces.
 */
class PreferenciasAvisosTest extends TestCase
{
    use CelularDePrueba;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-17 10:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pedido(): Package
    {
        return $this->paquete(['destinatario_nombre' => 'María Fernández'], [
            'domicilio' => true,
            'domicilio_estado' => 'solicitado',
            'domicilio_lat' => -17.40,
            'domicilio_lng' => -66.15,
        ]);
    }

    /** Los tipos de los avisos sin ver de esa persona. */
    private function campana(User $usuario): array
    {
        return $usuario->unreadNotifications()->where('type', AvisoPanel::class)->get()
            ->map(fn ($n): string => (string) ($n->data['aviso']['tipo'] ?? ''))->values()->all();
    }

    private function mensaje(): WhatsappMensaje
    {
        return WhatsappMensaje::create([
            'wamid' => 'wamid.prueba.1', 'direccion' => 'entrante', 'telefono' => '59170000001',
            'tipo' => 'text', 'contenido' => 'Hola', 'estado' => 'recibido',
        ]);
    }

    public function test_sin_elegir_todo_queda_encendido(): void
    {
        // Desde el 30 de noviembre, los mensajes de clientes también pueden ir al celular
        $this->assertSame(
            ['campana' => ['domicilios' => true, 'mensajes' => true, 'impresora' => true, 'vendedores' => true, 'sistema' => true, 'calificaciones' => true], 'celular' => ['domicilios' => true, 'mensajes' => true], 'sonido' => true],
            PreferenciasAvisos::de($this->usuario('cajero')),
        );
        // Cada tipo de aviso de la campana es de un grupo
        foreach (AvisosPanel::TIPOS as $tipo) {
            $this->assertNotNull(PreferenciasAvisos::grupoDe($tipo), "El aviso «{$tipo}» no está en ningún grupo");
        }
        $this->assertNotNull(PreferenciasAvisos::grupoDe('impresora_windows'));
    }

    public function test_quien_apaga_los_mensajes_no_los_recibe_y_los_demas_si(): void
    {
        $ana = $this->usuario('cajero');
        $luis = $this->usuario('cajero');
        PreferenciasAvisos::guardar($ana, ['campana' => ['mensajes' => false]]);

        AvisosPanel::mensaje($this->mensaje());
        AvisosCelular::avisar('pedido', $this->pedido());

        $this->assertSame(['pedido'], $this->campana($ana->fresh()));
        $this->assertEqualsCanonicalizing(['mensaje', 'pedido'], $this->campana($luis));
    }

    public function test_quien_apaga_los_domicilios_en_la_campana_no_los_recibe(): void
    {
        $ana = $this->usuario('admin');
        PreferenciasAvisos::guardar($ana, ['campana' => ['domicilios' => false]]);

        AvisosCelular::avisar('pedido', $this->pedido());

        $this->assertSame([], $this->campana($ana));
    }

    public function test_el_celular_va_aparte_de_la_campana(): void
    {
        $ana = $this->usuario('cajero');
        $luis = $this->usuario('cajero');
        [$equipoAna] = $this->equipo($ana);
        [$equipoLuis] = $this->equipo($luis);
        // Ana: en la campana sí, en el celular no
        PreferenciasAvisos::guardar($ana, ['celular' => ['domicilios' => false]]);
        Http::fake(['fcm.googleapis.com/*' => Http::response('', 201)]);

        $paquete = $this->pedido();
        CobroDomicilio::cobrar($paquete, 15);
        Carbon::setTestNow('2026-11-18 09:00:00');
        (new AvisarAlCelular('por_vencer', $paquete->id, (string) Carbon::parse($paquete->fresh()->domicilio_vence_at)->getTimestamp(), now()->toIso8601String(), false))->handle();

        $enviados = collect(Http::recorded())->map(fn ($par) => $par[0]->url())->all();
        $this->assertContains($equipoLuis->endpoint, $enviados);
        $this->assertNotContains($equipoAna->endpoint, $enviados);
        $this->assertSame(['por_vencer'], $this->campana($ana));
    }

    public function test_sin_celular_la_pagina_suena_y_sin_sonido_avisa_igual(): void
    {
        $ana = $this->usuario('cajero');
        $this->actingAs($ana);
        PreferenciasAvisos::guardar($ana, ['celular' => ['domicilios' => false]]);

        $paquete = $this->pedido();
        CobroDomicilio::cobrar($paquete, 15);
        $paquete->forceFill(['domicilio_comprobante_at' => now()])->save();
        AvisosCelular::avisar('comprobante', $paquete->fresh());

        $respuesta = $this->getJson(route('filament.admin.avisos.campana'))->assertOk()->json();
        // No le va al celular: la página tiene que sonar
        $this->assertFalse($respuesta['nuevos'][0]['alCelular']);
        $this->assertTrue($respuesta['sonido']);

        PreferenciasAvisos::guardar($ana->fresh(), ['sonido' => false]);
        // En el sistema cada pedido lee la cuenta de nuevo; aquí la sesión de la prueba guarda la de antes
        $this->actingAs($ana->fresh());
        $sinSonido = $this->getJson(route('filament.admin.avisos.campana'))->assertOk()->json();
        $this->assertFalse($sinSonido['sonido']);
        $this->assertCount(1, $sinSonido['nuevos']);
    }

    public function test_en_mi_cuenta_se_elige_y_se_guarda_al_tocar(): void
    {
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);

        Livewire::test(MiCuenta::class)
            ->assertSee('Qué avisos quieres')
            ->assertSee('Domicilios y cobros')
            ->assertSee('Mensajes de clientes')
            ->assertSee('Sonido en la campana')
            ->set('preferencias.campana.mensajes', false)
            ->assertNotified('Guardado')
            ->set('preferencias.sonido', false);

        $guardado = PreferenciasAvisos::de($caja->fresh());
        $this->assertFalse($guardado['campana']['mensajes']);
        $this->assertTrue($guardado['campana']['domicilios']);
        $this->assertFalse($guardado['sonido']);
        // No pasa por la bitácora: es una preferencia de la persona sobre su propia cuenta
        $this->assertSame(0, \App\Models\Bitacora::query()->count());
    }

    public function test_lo_que_no_es_una_casilla_se_ignora(): void
    {
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);

        // Armado a mano desde el navegador: un grupo que no existe y el celular de la impresora, que no va al celular
        Livewire::test(MiCuenta::class)
            ->set('preferencias.campana.inventado', false)
            ->set('preferencias.celular.impresora', false);

        $this->assertSame(
            ['campana' => ['domicilios' => true, 'mensajes' => true, 'impresora' => true, 'vendedores' => true, 'sistema' => true, 'calificaciones' => true], 'celular' => ['domicilios' => true, 'mensajes' => true], 'sonido' => true],
            PreferenciasAvisos::de($caja->fresh()),
        );
    }

    public function test_el_repartidor_no_tiene_la_seccion(): void
    {
        $this->actingAs($this->usuario('repartidor'));

        Livewire::test(MiCuenta::class)->assertDontSee('Qué avisos quieres');
    }
}
