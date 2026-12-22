<?php

namespace App\Filament\Pages;

use App\Filament\Resources\MovimientoResource;
use App\Services\CajaAhora as Caja;
use App\Services\ResultadoDelMes;
use App\Services\Sucursales;
use App\Support\Permisos;
use Filament\Pages\Page;
use Livewire\Attributes\Url;

/**
 * Reportes → «Resultado del mes» (22 de diciembre, a pedido de Franz): cuánto entró, cuánto se gastó y cuánto quedó. La
 * cuenta es de App\Services\ResultadoDelMes. Solo administradores, como los otros reportes: el de una sucursal ve la
 * suya, y el general, la que elige arriba o todas.
 */
class ResultadoMes extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-scale';

    protected static ?string $navigationLabel = 'Resultado del mes';

    protected static ?string $navigationGroup = 'Reportes';

    protected static ?int $navigationSort = 0;

    protected static ?string $title = 'Resultado del mes';

    protected static ?string $slug = 'resultado-del-mes';

    protected static string $view = 'filament.pages.resultado-mes';

    /** El mes que se mira ('2026-12'); vacío o uno que no se ofrece, el de ahora. */
    #[Url]
    public ?string $mes = null;

    public function mount(): void
    {
        // El de ahora, ya puesto: sin esto la lista de meses se vería en blanco
        $this->mes = ResultadoDelMes::elegido($this->mes)->format('Y-m');
    }

    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::VER_REPORTES);
    }

    public function getSubheading(): ?string
    {
        return 'Cuánto entró, cuánto se gastó y cuánto quedó, según el libro de caja.';
    }

    protected function getViewData(): array
    {
        // También en cada actualización: la página pudo quedar abierta desde antes de que le cambien el rol
        abort_unless(static::canAccess(), 403);

        $mes = ResultadoDelMes::elegido($this->mes);
        $filtro = Sucursales::filtro();

        return [
            'r' => ResultadoDelMes::de($mes),
            'elegido' => $mes->format('Y-m'),
            'meses' => ResultadoDelMes::meses(),
            'sucursales' => ResultadoDelMes::porSucursal($mes),
            'anteriores' => ResultadoDelMes::anteriores(),
            'aqui' => Sucursales::hayVarias() ? ($filtro !== null ? Sucursales::nombreDe($filtro) : 'Todas las sucursales') : null,
            'bs' => fn (float $monto): string => Caja::bs($monto),
            'libro' => MovimientoResource::getUrl(),
        ];
    }
}
