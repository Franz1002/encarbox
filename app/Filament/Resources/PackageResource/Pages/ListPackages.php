<?php

namespace App\Filament\Resources\PackageResource\Pages;

use App\Filament\Pages\MapaDomicilios;
use App\Filament\Resources\PackageResource;
use App\Models\Package;
use App\Services\PaquetesSinRecoger;
use App\Services\PlazoCustodia;
use App\Services\Promociones;
use App\Support\Pantalla;
use App\Support\VistaPaquetes;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Livewire\Attributes\Locked;

/**
 * La lista de paquetes. Esta página muestra todos; las secciones del menú (Retiro en oficina,
 * A domicilio, En ruta y Entregados) son clases hijas que solo cambian la constante VISTA.
 */
class ListPackages extends ListRecords
{
    protected static string $resource = PackageResource::class;

    /** La sección que muestra la página: una clave de App\Support\VistaPaquetes. */
    public const VISTA = VistaPaquetes::TODOS;

    /**
     * En el celular la lista se muestra como tarjetas (ver App\Support\Pantalla). Se decide una vez,
     * al abrir la página, y queda así mientras siga abierta: si la persona gira el celular, la lista
     * no cambia de forma a medio usar.
     */
    #[Locked]
    public ?bool $comoTarjetas = null;

    public function table(Table $table): Table
    {
        return PackageResource::tabla($table, static::VISTA, $this->comoTarjetas());
    }

    protected function comoTarjetas(): bool
    {
        return $this->comoTarjetas ??= Pantalla::esCelular();
    }

    /**
     * Con tarjetas, la página lleva una marca para su estilo (css/app-movil.css): la caja de la tabla
     * se disuelve y quedan el buscador y las tarjetas sueltas, también cuando la búsqueda no encuentra nada.
     */
    public function getExtraBodyAttributes(): array
    {
        return $this->comoTarjetas() ? ['class' => 'eb-paquetes-tarjetas'] : [];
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

            // En "Retiro en oficina", mientras falte escribirle a alguien que lleva 7 días sin recoger
            // (App\Services\PaquetesSinRecoger): pone el filtro "7 días o más", y así los que tienen el botón
            // "Escribirle" quedan juntos, aunque la lista sea larga. El número es el mismo rojo del menú
            Actions\Action::make('sin_recoger')
                ->label(PaquetesSinRecoger::DIAS . ' días o más')
                ->icon('heroicon-o-chat-bubble-left-right')
                ->color('gray')
                ->badge(fn (): int => PaquetesSinRecoger::cuantos())
                ->badgeColor('danger')
                ->tooltip('Los que llevan ' . PaquetesSinRecoger::DIAS . ' días o más sin recoger: a los que tienen el botón "Escribirle" les falta el mensaje')
                ->url(fn (): string => static::getUrl(['tableFilters' => ['sin_recoger' => ['isActive' => true]]]))
                ->visible(fn (): bool => static::VISTA === VistaPaquetes::OFICINA
                    && ! ($this->tableFilters['sin_recoger']['isActive'] ?? false)
                    && PaquetesSinRecoger::cuantos() > 0),

            // En "Retiro en oficina", mientras falte avisarle al remitente de un paquete que cumplió los 30 días
            // (App\Services\PlazoCustodia): pone el filtro "30 días o más", con los que tienen «Avisar al remitente»
            Actions\Action::make('plazo')
                ->label(PlazoCustodia::dias() . ' días o más')
                ->icon('heroicon-o-archive-box')
                ->color('gray')
                ->badge(fn (): int => PlazoCustodia::porAvisar(Package::query())->count())
                ->badgeColor('danger')
                ->tooltip('Los que cumplieron ' . PlazoCustodia::dias() . ' días sin que los recojan: a los que tienen «Avisar al remitente» les falta el aviso al vendedor')
                ->url(fn (): string => static::getUrl(['tableFilters' => ['vencidos' => ['isActive' => true]]]))
                ->visible(fn (): bool => static::VISTA === VistaPaquetes::OFICINA
                    && ! ($this->tableFilters['vencidos']['isActive'] ?? false)
                    && PlazoCustodia::porAvisar(Package::query())->exists()),

            // En "Retiro en oficina", con una promoción encendida (App\Services\Promociones): pone el filtro de los que
            // todavía no se les ofreció, con «Ofrecer promoción» en cada uno. El número es cuántos faltan
            Actions\Action::make('promocion')
                ->label(fn (): string => 'Ofrecer «' . (Promociones::activa()?->nombre ?? 'promoción') . '»')
                ->icon('heroicon-o-megaphone')
                ->color('gray')
                ->badge(fn (): int => Promociones::cuantosFaltan())
                ->badgeColor('success')
                ->tooltip('Los que esperan en la oficina y todavía no se les ofreció la promoción encendida')
                ->url(fn (): string => static::getUrl(['tableFilters' => ['sin_ofrecer' => ['isActive' => true]]]))
                ->visible(fn (): bool => static::VISTA === VistaPaquetes::OFICINA
                    && ! ($this->tableFilters['sin_ofrecer']['isActive'] ?? false)
                    && Promociones::cuantosFaltan() > 0),

            Actions\CreateAction::make(),
        ];
    }
}
