<?php

namespace Tests\Feature;

use App\Filament\Pages\Casilleros;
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
use App\Filament\Resources\IncidenciaResource;
use App\Filament\Resources\MovimientoResource;
use App\Filament\Resources\PackageResource;
use App\Filament\Resources\UserResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Qué pantallas abre cada rol: la tabla de permisos del 17 de noviembre (App\Support\Permisos).
 * Si cambian los permisos, esta tabla cambia con ellos. Lo que cada rol puede hacer dentro de una
 * pantalla (cobrar, asignar, entregar, guardar) está en PermisosPorRolTest.
 */
class AccesoPorRolTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Pantalla => [administrador, caja, repartidor]: 200 la abre, 403 no; "a Mi ruta" y "al inicio",
     * lo lleva ahí (el repartidor empieza en Mi ruta; caja no reparte, y la app del celular abre en Mi ruta).
     */
    public static function pantallas(): array
    {
        return [
            'Inicio' => [fn () => Dashboard::getUrl(), 200, 200, 'a Mi ruta'],
            'Paquetes' => [fn () => PackageResource::getUrl('index'), 200, 200, 403],
            'Registrar paquete' => [fn () => PackageResource::getUrl('create'), 200, 200, 403],
            'Entregar paquete' => [fn () => EntregaPaquete::getUrl(), 200, 200, 200],
            'Mapa de domicilios' => [fn () => MapaDomicilios::getUrl(), 200, 200, 403],
            'Mi ruta' => [fn () => MiRuta::getUrl(), 200, 'al inicio', 200],
            'Conversaciones' => [fn () => Conversaciones::getUrl(), 200, 200, 403],
            'Cierre de caja' => [fn () => CierreCajaResource::getUrl('index'), 200, 200, 403],
            'Libro de caja' => [fn () => MovimientoResource::getUrl('index'), 200, 200, 403],
            'Reporte por fecha' => [fn () => ReportePorFecha::getUrl(), 200, 200, 403],
            'Zonas y precios' => [fn () => ZonasDomicilio::getUrl(), 200, 200, 403],
            'QR de cobro' => [fn () => QrDeCobro::getUrl(), 200, 200, 403],
            'Uso de mapas' => [fn () => UsoMapas::getUrl(), 200, 200, 403],
            'Costos de WhatsApp' => [fn () => CostosWhatsapp::getUrl(), 200, 200, 403],
            'Usuarios' => [fn () => UserResource::getUrl('index'), 200, 403, 403],
            // El repartidor anota las suyas desde Mi ruta, pero la lista no la ve (18 de noviembre)
            'Incidencias' => [fn () => IncidenciaResource::getUrl('index'), 200, 200, 403],
            // El mueble lo usa quien está en la oficina; armarlo, solo el administrador (19 de noviembre)
            'Casilleros' => [fn () => Casilleros::getUrl(), 200, 200, 403],
        ];
    }

    #[DataProvider('pantallas')]
    public function test_cada_rol_abre_lo_que_le_toca(callable $url, int|string $admin, int|string $caja, int|string $repartidor): void
    {
        foreach (['admin' => $admin, 'cajero' => $caja, 'repartidor' => $repartidor] as $rol => $esperado) {
            $respuesta = $this->actingAs($this->usuario($rol))->get($url());

            match ($esperado) {
                'a Mi ruta' => $respuesta->assertRedirect(MiRuta::getUrl()),
                'al inicio' => $respuesta->assertRedirect(Dashboard::getUrl()),
                default => $respuesta->assertStatus($esperado),
            };
        }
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
            route('filament.admin.incidencia.foto', ['incidencia' => 1, 'foto' => 1]),
            route('ticket.show', ['package' => $paquete->id]),
        ] as $url) {
            $this->get($url)->assertRedirect(route('filament.admin.auth.login'));
        }
    }
}
