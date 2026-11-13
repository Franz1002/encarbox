<?php

namespace App\Filament\Resources\PackageResource\Pages;

use App\Filament\Pages\MapaDomicilios;
use App\Filament\Resources\PackageResource;
use App\Support\VistaPaquetes;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;

/**
 * La lista de paquetes. Esta página muestra todos; las secciones del menú (Retiro en oficina,
 * A domicilio, En ruta y Entregados) son clases hijas que solo cambian la constante VISTA.
 */
class ListPackages extends ListRecords
{
    protected static string $resource = PackageResource::class;

    /** La sección que muestra la página: una clave de App\Support\VistaPaquetes. */
    public const VISTA = VistaPaquetes::TODOS;

    public function table(Table $table): Table
    {
        return PackageResource::tabla($table, static::VISTA);
    }

    public function getTitle(): string|Htmlable
    {
        return VistaPaquetes::dato(static::VISTA, 'titulo');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return VistaPaquetes::dato(static::VISTA, 'ayuda');
    }

    /** Lo que dice la ruta de arriba: "Paquetes > Entregados". */
    public function getBreadcrumb(): ?string
    {
        return VistaPaquetes::dato(static::VISTA, 'etiqueta');
    }

    protected function getHeaderActions(): array
    {
        return [
            // Los domicilios se cobran, se programan y se asignan en el mapa: de aquí se llega con un clic
            Actions\Action::make('mapa')
                ->label('Mapa de domicilios')
                ->icon('heroicon-o-map-pin')
                ->color('gray')
                ->url(MapaDomicilios::getUrl())
                ->visible(in_array(static::VISTA, [VistaPaquetes::DOMICILIO, VistaPaquetes::EN_RUTA], true)),

            Actions\CreateAction::make(),
        ];
    }
}
