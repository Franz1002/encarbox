<?php

namespace App\Filament\Pages;

use App\Services\CapturaEtiquetas;
use App\Support\Permisos;
use Filament\Pages\Page;

/**
 * «Ayudar a registrar» (Registrar entre varios, 2 de diciembre, a pedido de Franz: con 50 paquetes de una vendedora, que
 * otros ayuden desde su celular). Muestra los registros abiertos en una PC con «Capturar con celulares», y con un toque
 * se entra a la pantalla de la cámara de ese registro, para mandarle paquetes con una foto o escritos a mano. Lo eligió
 * Franz en vez de escanear el QR (que sigue sirviendo). Se pone al día sola cada 5 segundos (no cuenta como uso de la
 * sesión). La usan quienes registran (Permisos::REGISTRAR). En el celular, la barra de abajo la ofrece cuando alguien
 * está registrando (App\Support\BarraMovil).
 */
class AyudarARegistrar extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    protected static ?string $navigationLabel = 'Ayudar a registrar';

    protected static ?string $navigationParentItem = 'Paquetes';

    // Al final de las secciones de Paquetes
    protected static ?int $navigationSort = 90;

    protected static ?string $title = 'Ayudar a registrar';

    protected static ?string $slug = 'ayudar-a-registrar';

    protected static string $view = 'filament.pages.ayudar-a-registrar';

    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::REGISTRAR);
    }

    /** En verde, cuántos registros de otras personas esperan ayuda ahora mismo. */
    public static function getNavigationBadge(): ?string
    {
        $cuantos = CapturaEtiquetas::cuantosParaAyudar(auth()->user());

        return $cuantos > 0 ? (string) $cuantos : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'success';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Alguien está registrando con celulares: puedes ayudar desde el tuyo';
    }

    protected function getViewData(): array
    {
        $usuario = auth()->user();

        return [
            'registros' => $usuario !== null ? CapturaEtiquetas::paraAyudar($usuario) : [],
        ];
    }
}
