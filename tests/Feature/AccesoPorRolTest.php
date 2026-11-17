<?php

namespace Tests\Feature;

use App\Filament\Pages\Conversaciones;
use App\Filament\Pages\CostosWhatsapp;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\EntregaPaquete;
use App\Filament\Pages\MapaDomicilios;
use App\Filament\Pages\MiRuta;
use App\Filament\Pages\QrDeCobro;
use App\Filament\Pages\ReportePorFecha;
use App\Filament\Pages\UsoMapas;
use App\Filament\Pages\ZonasDomicilio;
use App\Filament\Resources\CierreCajaResource;
use App\Filament\Resources\MovimientoResource;
use App\Filament\Resources\PackageResource;
use App\Filament\Resources\UserResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Qué puede abrir cada rol. Si cambian los permisos (por ejemplo, con el rol de repartidor),
 * esta tabla cambia con ellos.
 */
class AccesoPorRolTest extends TestCase
{
    use RefreshDatabase;

    /** Pantalla => [¿la abre el administrador?, ¿la abre el cajero?] */
    public static function pantallas(): array
    {
        return [
            'Inicio' => [fn () => Dashboard::getUrl(), true, true],
            'Paquetes' => [fn () => PackageResource::getUrl('index'), true, true],
            'Registrar paquete' => [fn () => PackageResource::getUrl('create'), true, true],
            'Entregar paquete' => [fn () => EntregaPaquete::getUrl(), true, true],
            'Mapa de domicilios' => [fn () => MapaDomicilios::getUrl(), true, true],
            'Mi ruta' => [fn () => MiRuta::getUrl(), true, true],
            'Conversaciones' => [fn () => Conversaciones::getUrl(), true, true],
            'Cierre de caja' => [fn () => CierreCajaResource::getUrl('index'), true, true],
            'Libro de caja' => [fn () => MovimientoResource::getUrl('index'), true, false],
            'Zonas y precios' => [fn () => ZonasDomicilio::getUrl(), true, false],
            'QR de cobro' => [fn () => QrDeCobro::getUrl(), true, false],
            'Uso de mapas' => [fn () => UsoMapas::getUrl(), true, false],
            'Costos de WhatsApp' => [fn () => CostosWhatsapp::getUrl(), true, false],
            'Reporte por fecha' => [fn () => ReportePorFecha::getUrl(), true, false],
            'Usuarios' => [fn () => UserResource::getUrl('index'), true, false],
        ];
    }

    #[DataProvider('pantallas')]
    public function test_el_administrador_y_el_cajero_abren_lo_que_les_toca(callable $url, bool $admin, bool $cajero): void
    {
        $this->actingAs($this->usuario('admin'))->get($url())->assertStatus($admin ? 200 : 403);
        $this->actingAs($this->usuario('cajero'))->get($url())->assertStatus($cajero ? 200 : 403);
    }

    public function test_sin_sesion_el_panel_lleva_a_iniciar_sesion(): void
    {
        $this->get(Dashboard::getUrl())->assertRedirect(route('filament.admin.auth.login'));
        $this->get(MapaDomicilios::getUrl())->assertRedirect(route('filament.admin.auth.login'));
    }

    public function test_una_cuenta_desactivada_no_entra(): void
    {
        $this->actingAs($this->usuario('admin', ['activo' => false]))
            ->get(Dashboard::getUrl())
            ->assertStatus(403);
    }

    public function test_los_archivos_privados_piden_sesion(): void
    {
        $paquete = $this->paquete();

        foreach ([
            route('filament.admin.qr-cobro.imagen'),
            route('filament.admin.domicilio.comprobante', ['paquete' => $paquete->id]),
            route('filament.admin.paquete.comprobante-remitente', ['paquete' => $paquete->id]),
            route('filament.admin.domicilios.lista-entregas'),
            route('ticket.show', ['package' => $paquete->id]),
        ] as $url) {
            $this->get($url)->assertRedirect(route('filament.admin.auth.login'));
        }
    }
}
