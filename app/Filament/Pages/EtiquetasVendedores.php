<?php

namespace App\Filament\Pages;

use App\Http\Controllers\EtiquetasVendedoresController;
use App\Support\Permisos;
use Filament\Pages\Page;

/**
 * Vendedores → Etiquetas en blanco (27 de noviembre, a pedido de Franz): etiquetas de 6 × 3 cm para regalarles a los
 * vendedores. Las llenan con lapicero (para quién es, su celular y qué es), las pegan en sus paquetes en su casa y la
 * oficina solo pasa a recogerlos. Aquí se ven como salen y se imprimen en una hoja adhesiva de la impresora de tinta,
 * carta, oficio o A4 (el PDF lo arma EtiquetasVendedoresController). La usan quienes ven Vendedores.
 */
class EtiquetasVendedores extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-tag';

    protected static ?string $navigationLabel = 'Etiquetas en blanco';

    protected static ?string $navigationParentItem = 'Vendedores';

    // Después de «Solicitudes», que aparece recién con la primera
    protected static ?int $navigationSort = 50;

    protected static ?string $title = 'Etiquetas en blanco';

    protected static ?string $slug = 'vendedores/etiquetas';

    protected static string $view = 'filament.pages.etiquetas-vendedores';

    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::REGISTRAR);
    }

    /** Un botón por hoja: su nombre, cuántas etiquetas salen, su medida en cm y la dirección del PDF. */
    protected function getViewData(): array
    {
        $cm = fn (float $mm): string => str_replace('.', ',', rtrim(rtrim(number_format($mm / 10, 1, '.', ''), '0'), '.'));

        return [
            'papeles' => collect(EtiquetasVendedoresController::PAPELES)
                ->map(fn (array $papel, string $clave): array => [
                    'nombre' => $papel['nombre'],
                    'cuantas' => EtiquetasVendedoresController::cuantas($clave),
                    'medida' => $cm($papel['ancho']) . ' × ' . $cm($papel['alto']) . ' cm',
                    'url' => route('filament.admin.vendedores.etiquetas', ['papel' => $clave]),
                ])
                ->all(),
        ];
    }
}
