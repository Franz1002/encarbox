<?php

namespace App\Filament\Pages;

use App\Filament\Resources\PackageResource;
use App\Models\RecojoGrande as Recojo;
use App\Services\RecojosGrandes;
use App\Support\Domicilio;
use App\Support\OpcionesRegistro;
use App\Support\Permisos;
use App\Support\Telefono;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use InvalidArgumentException;

/**
 * Paquetes → Recojo grande (5 de diciembre, a pedido de Franz): un vendedor trae muchos paquetes (100). Se anota quién
 * los trae y cuántos son, y se registran por tandas de 1, 5 o 10 con el formulario de siempre, con un contador. Cada
 * tanda imprime solo sus talones y avisa a sus destinatarios; el comprobante del remitente sale al terminar, con todos.
 * Las reglas están en App\Services\RecojosGrandes. La usan quienes registran (Permisos::REGISTRAR), y cada acción lo
 * revisa en el servidor.
 */
class RecojoGrande extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-truck';

    protected static ?string $navigationLabel = 'Recojo grande';

    protected static ?string $navigationParentItem = 'Paquetes';

    protected static ?int $navigationSort = 85;

    protected static ?string $title = 'Recojo grande';

    protected static ?string $slug = 'recojo-grande';

    protected static string $view = 'filament.pages.recojo-grande';

    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::REGISTRAR);
    }

    /** Cuántos recojos siguen abiertos (que no se olvide terminar uno). */
    public static function getNavigationBadge(): ?string
    {
        $cuantos = Recojo::where('estado', 'abierto')->count();

        return $cuantos > 0 ? (string) $cuantos : null;
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'Recojos grandes sin terminar';
    }

    protected function getHeaderActions(): array
    {
        return [$this->nuevoAction()];
    }

    public function nuevoAction(): Action
    {
        return Action::make('nuevo')
            ->label('Nuevo recojo grande')
            ->icon('heroicon-o-plus')
            ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
            ->modalHeading('Nuevo recojo grande')
            ->modalDescription('Quién trae los paquetes y cuántos dice que son. Después se registran por tandas, todos en un mismo recibo.')
            ->modalSubmitActionLabel('Empezar')
            ->form([
                Forms\Components\TextInput::make('nombre')
                    ->label('Quién los trae (remitente)')
                    ->extraInputAttributes([
                        'data-eb-remitente' => route('filament.admin.registro.remitentes'),
                        'data-eb-celular' => 'telefono',
                        'autocomplete' => 'off',
                    ])
                    ->required()
                    ->maxLength(120),
                Telefono::conPais(Forms\Components\TextInput::make('telefono'))
                    ->label('Celular')
                    ->required()
                    ->rule(Telefono::regla())
                    ->helperText(Telefono::AYUDA),
                Forms\Components\TextInput::make('anunciados')
                    ->label('¿Cuántos paquetes trae?')
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(RecojosGrandes::MAXIMO)
                    ->required(),
            ])
            ->action(function (array $data): void {
                try {
                    RecojosGrandes::abrir($data['nombre'], $data['telefono'], (int) $data['anunciados'], auth()->user());
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Recojo anotado. Registra la primera tanda.')->success()->send();
            });
    }

    public function terminarAction(): Action
    {
        return Action::make('terminar')
            ->label('Terminar y dar el comprobante')
            ->icon('heroicon-o-check-circle')
            ->color('success')
            ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
            ->modalHeading(fn (array $arguments): string => 'Terminar el recojo de ' . ($this->recojoDe($arguments)?->remitente_nombre ?? ''))
            ->modalDescription(function (array $arguments): string {
                $recojo = $this->recojoDe($arguments);

                if ($recojo === null) {
                    return '';
                }

                $van = RecojosGrandes::registrados($recojo);
                $faltan = $recojo->anunciados - $van;

                return "Se registraron {$van} de {$recojo->anunciados}."
                    . ($faltan > 0 ? " Faltan {$faltan}: revisa si de verdad trajo menos." : '')
                    . ' El comprobante lleva todos los paquetes del recibo ' . $recojo->lote . '.';
            })
            ->modalSubmitActionLabel('Terminar')
            ->form([
                Forms\Components\Checkbox::make('imprimir')
                    ->label('Imprimir el comprobante en la oficina')
                    ->default(true)
                    ->visible(fn (): bool => PackageResource::seImprimeAlRegistrar()),
                Forms\Components\Checkbox::make('whatsapp')
                    ->label('Enviar el comprobante al remitente por WhatsApp')
                    ->helperText('Le llega el PDF del recibo con todos sus paquetes.')
                    ->default(fn (): bool => OpcionesRegistro::de(auth()->user())['whatsapp'])
                    ->visible(fn (): bool => PackageResource::comprobantePorWhatsappDisponible()),
            ])
            ->action(function (array $data, array $arguments): void {
                $recojo = $this->recojoDe($arguments);

                if ($recojo === null) {
                    return;
                }

                try {
                    $terminado = RecojosGrandes::terminar($recojo, auth()->user(), (bool) ($data['imprimir'] ?? false), (bool) ($data['whatsapp'] ?? false));
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title($e->getMessage())->warning()->send();

                    return;
                }

                $terminado
                    ? Notification::make()->title('Recojo terminado: ' . RecojosGrandes::registrados($recojo) . ' paquetes en el recibo ' . $recojo->lote)->success()->send()
                    : Notification::make()->title('Ese recojo ya estaba terminado')->warning()->send();
            });
    }

    public function cancelarAction(): Action
    {
        return Action::make('cancelar')
            ->label('Cancelar')
            ->icon('heroicon-o-x-mark')
            ->color('gray')
            ->link()
            ->requiresConfirmation()
            ->modalHeading('¿Cancelar este recojo?')
            ->modalDescription('Todavía no tiene paquetes. Queda como cancelado.')
            ->authorize(fn (): bool => Permisos::puede(Permisos::REGISTRAR))
            ->action(function (array $arguments): void {
                $recojo = $this->recojoDe($arguments);

                if ($recojo === null) {
                    return;
                }

                try {
                    RecojosGrandes::cancelar($recojo);
                } catch (InvalidArgumentException $e) {
                    Notification::make()->title($e->getMessage())->warning()->send();

                    return;
                }

                Notification::make()->title('Recojo cancelado')->success()->send();
            });
    }

    private function recojoDe(array $arguments): ?Recojo
    {
        return Recojo::find((int) ($arguments['recojo'] ?? 0));
    }

    protected function getViewData(): array
    {
        $abiertos = RecojosGrandes::abiertos()->map(function (Recojo $recojo): array {
            $paquetes = RecojosGrandes::paquetes($recojo);
            $van = $paquetes->count();

            return [
                'id' => $recojo->id,
                'nombre' => $recojo->remitente_nombre,
                'telefono' => Telefono::corto($recojo->remitente_telefono),
                'anunciados' => $recojo->anunciados,
                'van' => $van,
                'bultos' => (int) $paquetes->sum('bultos'),
                'porcentaje' => min(100, (int) round($van * 100 / max(1, $recojo->anunciados))),
                'lote' => $recojo->lote,
                'desde' => Domicilio::fechaLegible($recojo->created_at) . ' a las ' . $recojo->created_at->format('H:i'),
                'tandas' => collect(RecojosGrandes::TANDAS)->mapWithKeys(fn (int $n): array => [
                    $n => PackageResource::getUrl('create', ['recojo' => $recojo->id, 'tanda' => $n]),
                ])->all(),
                // Los últimos registrados, el más nuevo arriba
                'ultimos' => $paquetes->sortByDesc('id')->take(10)->map(fn ($p): array => [
                    'codigo' => $p->codigo,
                    'nombre' => $p->destinatario_nombre,
                    'lugar' => $p->ubicacion,
                ])->values()->all(),
            ];
        });

        $terminados = Recojo::where('estado', 'terminado')->latest('terminado_at')->take(5)->get()
            ->map(fn (Recojo $recojo): array => [
                'nombre' => $recojo->remitente_nombre,
                'van' => RecojosGrandes::registrados($recojo),
                'anunciados' => $recojo->anunciados,
                'lote' => $recojo->lote,
                'cuando' => $recojo->terminado_at ? Domicilio::fechaLegible($recojo->terminado_at) . ' a las ' . $recojo->terminado_at->format('H:i') : '',
            ]);

        return ['abiertos' => $abiertos, 'terminados' => $terminados];
    }
}
