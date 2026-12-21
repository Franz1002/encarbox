<?php

namespace App\Filament\Pages;

use App\Services\RutaPorCalle;
use App\Services\UsoMapas as Uso;
use App\Support\Permisos;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * "Uso de mapas": cuánto llevan gastado del cupo gratis de Mapbox (cargas del mapa por mes) y de
 * las rutas por calle (consultas por día), día por día, para no pasarse. También los interruptores
 * para apagar Mapbox (y volver al mapa propio) y para apagar el giro del mapa. Las cuentas están en
 * App\Services\UsoMapas.
 */
class UsoMapas extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationLabel = 'Uso de mapas';
    protected static ?string $navigationGroup = 'Configuración';

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'Uso de mapas y rutas';

    protected static ?string $slug = 'uso-mapas';

    protected static string $view = 'filament.pages.uso-mapas';

    /** Qué mes se mira: "actual" o "anterior". */
    public string $mes = 'actual';

    /** La miran administradores y caja; los interruptores, solo el administrador (App\Support\Permisos). */
    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::VER_AJUSTES);
    }

    public function verMes(string $mes): void
    {
        $this->mes = $mes === 'anterior' ? 'anterior' : 'actual';
    }

    public function encender(bool $si): void
    {
        if (! Permisos::puede(Permisos::CAMBIAR_AJUSTES)) {
            Notification::make()->title('Solo un administrador puede cambiar esto')->warning()->send();

            return;
        }

        Uso::encender($si);

        Notification::make()
            ->title($si ? 'Mapa detallado encendido' : 'Mapa detallado apagado')
            ->body($si ? 'Se ve al abrir de nuevo una pantalla con mapa.' : 'Las pantallas usan el mapa propio de Encarbox. No se gastan cargas.')
            ->success()
            ->send();
    }

    public function girar(bool $si): void
    {
        if (! Permisos::puede(Permisos::CAMBIAR_AJUSTES)) {
            Notification::make()->title('Solo un administrador puede cambiar esto')->warning()->send();

            return;
        }

        Uso::girar($si);

        Notification::make()
            ->title($si ? 'Giro del mapa encendido' : 'Giro del mapa apagado')
            ->body($si ? 'Se puede girar al abrir de nuevo una pantalla con mapa.' : 'Al abrir de nuevo una pantalla con mapa, el norte queda siempre arriba.')
            ->success()
            ->send();
    }

    protected function getViewData(): array
    {
        $esteMes = $this->mes === 'actual';
        $mes = $esteMes ? now() : now()->subMonthNoOverflow();

        $cargas = Uso::delMes(Uso::MAPBOX, $mes);
        $porDia = Uso::porDia(Uso::MAPBOX, $mes);
        $rutasPorDia = Uso::porDia(Uso::RUTAS, $mes);

        // A este ritmo, cuántas cargas habrá al terminar el mes (solo tiene sentido mirando el mes en curso)
        $proyeccion = $esteMes && now()->day > 0 ? (int) round($cargas / now()->day * now()->daysInMonth) : null;

        return [
            // Los interruptores son del administrador; caja mira el uso
            'puedeCambiar' => Permisos::puede(Permisos::CAMBIAR_AJUSTES),
            'esteMes' => $esteMes,
            'hoy' => $esteMes ? now()->day : null,
            'nombres' => [
                'actual' => ucfirst(now()->locale('es')->isoFormat('MMMM')),
                'anterior' => ucfirst(now()->subMonthNoOverflow()->locale('es')->isoFormat('MMMM')),
            ],
            'cargas' => $cargas,
            'gratis' => Uso::MAPBOX_GRATIS,
            'corte' => Uso::CORTE_MAPBOX,
            'porcentaje' => (int) min(100, round($cargas * 100 / Uso::MAPBOX_GRATIS)),
            'cargasHoy' => Uso::hoy(Uso::MAPBOX),
            'porDia' => $porDia,
            'proyeccion' => $proyeccion,
            'hayClave' => Uso::hayClave(),
            'encendido' => Uso::encendido(),
            'cortado' => Uso::cortado(),
            'giro' => Uso::giroActivo(),
            'rutasHoy' => Uso::hoy(Uso::RUTAS),
            'rutasMes' => array_sum($rutasPorDia),
            'rutasPorDia' => $rutasPorDia,
            'rutasLimite' => Uso::RUTAS_POR_DIA,
            'rutasActivas' => RutaPorCalle::activa(),
        ];
    }
}
