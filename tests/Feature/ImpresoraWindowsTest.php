<?php

namespace Tests\Feature;

use App\Console\Commands\ImpresionAtender;
use App\Filament\Pages\Impresora;
use App\Models\User;
use App\Notifications\AvisoPanel;
use App\Services\Avisos\AvisosImpresora;
use App\Services\Avisos\AvisosPanel;
use App\Services\ColaImpresion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * La impresora vista desde Windows (23 de noviembre, a pedido de Franz): la ventana de la oficina mira una vez por minuto
 * si la impresora existe, si está sin conexión y cuánto esperan los tickets en su cola, y lo cuenta en cada consulta. Con
 * la PC conectada, el panel avisa si la cola está trabada (un ticket esperando más de 2 minutos), si está sin conexión,
 * sin papel, con la tapa abierta, atascada o si no está instalada: en la página, el ícono y la campana, una vez por
 * problema, y se apaga solo cuando Windows deja de verlo.
 */
class ImpresoraWindowsTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'clave-de-prueba-impresora';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-17 10:00:00');
        config(['encarbox.impresion' => 'cola', 'encarbox.impresion_token' => self::CLAVE]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** La PC pregunta, contando cómo ve Windows la impresora (los w_…). */
    private function pregunta(array $windows = []): void
    {
        $this->postJson('/api/impresion/pendientes', ['pc' => 'OFICINA-1', 'impresora' => 'TICKET'] + $windows, ['Authorization' => 'Bearer ' . self::CLAVE])
            ->assertOk();
    }

    private function anda(): array
    {
        return ['w_existe' => 1, 'w_sinconexion' => 0, 'w_problema' => '', 'w_trabajos' => 0, 'w_espera' => 0, 'w_edad' => 5];
    }

    private function trabada(int $espera = 150): array
    {
        return ['w_trabajos' => 2, 'w_espera' => $espera] + $this->anda();
    }

    /** Los títulos de los avisos de Windows sin ver de esa persona. */
    private function campana(User $usuario): array
    {
        return $usuario->unreadNotifications()->where('type', AvisoPanel::class)->get()
            ->filter(fn ($n): bool => ($n->data['aviso']['tipo'] ?? null) === AvisosImpresora::WINDOWS)
            ->map(fn ($n): string => html_entity_decode($n->data['title'], ENT_QUOTES))
            ->values()->all();
    }

    public function test_lee_lo_que_contesta_el_guion_de_powershell(): void
    {
        $this->assertSame(
            ['existe' => true, 'sinconexion' => false, 'problema' => '', 'trabajos' => 2, 'espera' => 140],
            ImpresionAtender::leerEstadoWindows("\xEF\xBB\xBFexiste=1\r\nsinconexion=0\r\nproblema=\r\ntrabajos=2\r\nespera=140\r\n"),
        );
        $this->assertSame('papel', ImpresionAtender::leerEstadoWindows("existe=1\nproblema=papel\n")['problema']);
        $this->assertFalse(ImpresionAtender::leerEstadoWindows("existe=0\n")['existe']);
        // Algo que no es lo suyo no se toma
        $this->assertSame('', ImpresionAtender::leerEstadoWindows("existe=1\nproblema=<b>x</b>\n")['problema']);

        // Si no pudo mirar, nada
        $this->assertNull(ImpresionAtender::leerEstadoWindows("error=Acceso denegado\r\n"));
        $this->assertNull(ImpresionAtender::leerEstadoWindows(''));
    }

    public function test_lo_visto_va_en_la_consulta_con_su_edad(): void
    {
        $visto = ['existe' => true, 'sinconexion' => false, 'problema' => '', 'trabajos' => 1, 'espera' => 100, 'en' => 1000];

        // 30 segundos después de mirar: el ticket lleva 30 segundos más esperando
        $this->assertSame(
            ['w_existe' => 1, 'w_sinconexion' => 0, 'w_problema' => '', 'w_trabajos' => 1, 'w_espera' => 130, 'w_edad' => 30],
            ImpresionAtender::windowsParaElSistema($visto, 1030),
        );
        $this->assertSame([], ImpresionAtender::windowsParaElSistema(null));
    }

    public function test_la_cola_trabada_avisa_en_la_pagina_el_icono_y_la_campana_una_vez(): void
    {
        $caja = $this->usuario('cajero');
        $this->actingAs($caja);

        // Un ticket que recién entró a la cola de Windows no es un problema
        $this->pregunta($this->trabada(40));
        $this->assertNull(ColaImpresion::problemaDeWindows());

        $this->pregunta($this->trabada(150));
        $problema = ColaImpresion::problemaDeWindows();
        $this->assertSame('trabada', $problema['codigo']);
        $this->assertSame('La impresora no está sacando los tickets', $problema['titulo']);
        $this->assertStringContainsString('Hay 2 tickets esperando en la cola de Windows, el más viejo desde hace 2 min', $problema['texto']);
        $this->assertStringContainsString('No vuelvas a pedirlos', $problema['texto']);

        $icono = AvisosImpresora::paraElIcono();
        $this->assertSame('rojo', $icono['color']);
        $this->assertSame('Impresora de la oficina: la impresora no está sacando los tickets.', $icono['texto']);

        Livewire::test(Impresora::class)->assertSee('La impresora no está sacando los tickets');

        AvisosImpresora::revisar();
        // Sigue el mismo problema un minuto después: no se repite
        Carbon::setTestNow(now()->addMinute());
        $this->pregunta($this->trabada(210));
        AvisosImpresora::revisar();
        $this->assertSame(['La impresora no está sacando los tickets'], $this->campana($caja));

        // Salieron: el aviso se apaga solo y el ícono vuelve a verde
        Carbon::setTestNow(now()->addMinute());
        $this->pregunta($this->anda());
        AvisosPanel::apagarResueltos();
        $this->assertSame([], $this->campana($caja));
        $this->assertSame('verde', AvisosImpresora::paraElIcono()['color']);
    }

    public function test_cada_problema_tiene_su_texto(): void
    {
        $this->pregunta(['w_existe' => 0] + $this->anda());
        $this->assertSame('La impresora no está en Windows', ColaImpresion::problemaDeWindows()['titulo']);
        $this->assertStringContainsString('ninguna impresora «TICKET»', ColaImpresion::problemaDeWindows()['texto']);

        $this->pregunta(['w_sinconexion' => 1] + $this->anda());
        $this->assertSame('La impresora está sin conexión en Windows', ColaImpresion::problemaDeWindows()['titulo']);

        $this->pregunta(['w_problema' => 'papel', 'w_trabajos' => 1, 'w_espera' => 20] + $this->anda());
        $sinPapel = ColaImpresion::problemaDeWindows();
        $this->assertSame('La impresora no tiene papel', $sinPapel['titulo']);
        $this->assertStringContainsString('Hay 1 ticket esperando en la cola de Windows desde hace 1 min.', $sinPapel['texto']);

        $this->pregunta(['w_problema' => 'tapa'] + $this->anda());
        $this->assertSame('tapa', ColaImpresion::problemaDeWindows()['codigo']);
    }

    public function test_un_problema_nuevo_es_otro_aviso(): void
    {
        $admin = $this->usuario('admin');

        $this->pregunta($this->trabada());
        AvisosImpresora::revisar();
        Carbon::setTestNow(now()->addMinute());
        $this->pregunta(['w_problema' => 'papel'] + $this->trabada());
        AvisosImpresora::revisar();
        AvisosPanel::apagarResueltos();

        // El de la cola ya no vale (ahora Windows dice otra cosa): queda el del papel
        $this->assertSame(['La impresora no tiene papel'], $this->campana($admin));
    }

    public function test_sin_noticias_de_la_pc_o_con_lo_visto_viejo_no_se_dice_nada(): void
    {
        $this->pregunta($this->trabada());
        $this->assertNotNull(ColaImpresion::problemaDeWindows());

        // La PC dejó de preguntar: eso ya lo dice "se desconectó", no se suma lo de Windows
        Carbon::setTestNow(now()->addMinutes(2));
        $this->assertNull(ColaImpresion::problemaDeWindows());

        // Pregunta, pero una ventana vieja (no manda lo de Windows) o que no pudo mirar: lo de antes vence a los 3 minutos
        Carbon::setTestNow(now()->addMinutes(2));
        $this->pregunta();
        $this->assertNull(ColaImpresion::problemaDeWindows());
    }

    public function test_el_repartidor_no_recibe_el_aviso(): void
    {
        $repartidor = $this->usuario('repartidor');

        $this->pregunta($this->trabada());
        AvisosImpresora::revisar();

        $this->assertSame([], $this->campana($repartidor));
    }

    public function test_el_guion_va_sin_acentos_y_solo_lee(): void
    {
        $guion = file_get_contents(base_path('scripts/oficina/estado-impresora.ps1'));

        $this->assertMatchesRegularExpression('/^[\x09\x0A\x0D\x20-\x7E]*$/', $guion);
        $this->assertStringContainsString('Get-CimInstance -ClassName Win32_Printer', $guion);
        $this->assertStringContainsString('Get-CimInstance -ClassName Win32_PrintJob', $guion);
        // Nada que cambie la impresora ni sus trabajos
        $this->assertDoesNotMatchRegularExpression('/Set-|Remove-|Invoke-CimMethod|Restart-|Stop-/i', $guion);

        // La ventana lo corre con el nombre de la impresora, como el otro guion
        $comando = (new \ReflectionMethod(ImpresionAtender::class, 'comandoPowershell'))->invoke(null, 'estado-impresora.ps1', ['-Nombre', 'TICKET']);
        $this->assertStringEndsWith('estado-impresora.ps1', $comando[6]);
        $this->assertSame(['-Nombre', 'TICKET'], array_slice($comando, 7));
    }
}
