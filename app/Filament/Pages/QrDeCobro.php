<?php

namespace App\Filament\Pages;

use App\Services\QrCobro;
use App\Support\Permisos;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Section;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Domicilios > QR de cobro: aquí se sube y se reemplaza el QR con el que pagan los clientes.
 */
class QrDeCobro extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-qr-code';

    protected static ?string $navigationLabel = 'QR de cobro';
    protected static ?string $navigationGroup = 'Configuración';

    protected static ?int $navigationSort = 5;

    protected static ?string $title = 'QR de cobro';

    protected static ?string $slug = 'qr-cobro';

    protected static string $view = 'filament.pages.qr-de-cobro';

    public ?array $data = [];

    /** Estado del QR para el aviso del menú: se consulta una sola vez por página. */
    private static ?array $estadoMenu = null;

    /** Lo miran administradores y caja (para mostrárselo a un cliente); subirlo o cambiarlo, solo el administrador. */
    public static function canAccess(): bool
    {
        return Permisos::puede(Permisos::VER_AJUSTES);
    }

    /** Un "!" en el menú cuando falta el QR, ya venció o está por vencer. */
    public static function getNavigationBadge(): ?string
    {
        return self::estadoMenu()['nivel'] === 'vigente' ? null : '!';
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return self::estadoMenu()['nivel'] === 'por_vencer' ? 'warning' : 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return self::estadoMenu()['texto'];
    }

    /** Si no se puede leer el estado del QR, el menú sigue funcionando sin el aviso. */
    private static function estadoMenu(): array
    {
        return self::$estadoMenu ??= rescue(
            fn (): array => QrCobro::estado(),
            ['nivel' => 'vigente', 'texto' => null],
            false,
        );
    }

    public function mount(): void
    {
        $this->form->fill(['vence' => QrCobro::datos()['vence'] ?? null]);
    }

    protected function getViewData(): array
    {
        return [
            'qr' => QrCobro::datos(),
            'estado' => QrCobro::estado(),
            'subido' => QrCobro::textoSubido(),
            'url' => QrCobro::url(),
            'descarga' => QrCobro::url(descargar: true),
            // Caja lo mira (para mostrárselo a un cliente); subirlo o cambiarlo es del administrador
            'puedeCambiar' => Permisos::puede(Permisos::CAMBIAR_AJUSTES),
        ];
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Section::make(fn (): string => QrCobro::existe() ? 'Reemplazar el QR' : 'Subir el QR')
                    ->visible(fn (): bool => Permisos::puede(Permisos::CAMBIAR_AJUSTES))
                    ->description('Sube la imagen tal como la da el banco, o una captura donde el QR se vea completo.')
                    ->schema([
                        FileUpload::make('archivo')
                            ->label('Imagen del QR')
                            ->helperText('PNG o JPG, de hasta ' . QrCobro::MAX_MB . ' MB.')
                            ->markAsRequired(fn (): bool => ! QrCobro::existe())
                            ->storeFiles(false)
                            // Esta revisión va primero para que el aviso salga en claro y en español
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if ($value instanceof UploadedFile && ($problema = QrCobro::problema($value))) {
                                    $fail($problema);
                                }
                            })
                            ->acceptedFileTypes(array_keys(QrCobro::TIPOS))
                            ->maxSize(QrCobro::MAX_MB * 1000),

                        DatePicker::make('vence')
                            ->label('Válido hasta')
                            ->helperText('Opcional. Si el banco le pone fecha de vencimiento al QR, anótala: el sistema avisa una semana antes. Al reemplazar el QR, revisa esta fecha.')
                            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                // Si lo escrito no es una fecha, eso ya lo avisa el propio campo
                                $pasada = filled($value) && rescue(fn (): bool => Carbon::parse($value)->startOfDay()->lt(today()), false, false);

                                if ($pasada) {
                                    $fail('Esa fecha ya pasó. Pon la del QR vigente o deja el campo vacío.');
                                }
                            }),
                    ]),
            ])
            ->statePath('data');
    }

    protected function getFormActions(): array
    {
        if (! Permisos::puede(Permisos::CAMBIAR_AJUSTES)) {
            return [];
        }

        return [
            Action::make('guardar')
                ->label('Guardar')
                ->submit('guardar'),
        ];
    }

    public function guardar(): void
    {
        if (! Permisos::puede(Permisos::CAMBIAR_AJUSTES)) {
            Notification::make()->title('Solo un administrador puede cambiar esto')->warning()->send();

            return;
        }

        $datos = $this->form->getState();

        $archivo = $datos['archivo'] ?? null;
        $vence = filled($datos['vence'] ?? null) ? Carbon::parse($datos['vence'])->startOfDay() : null;
        $actual = QrCobro::datos();

        if ($archivo instanceof UploadedFile) {
            try {
                QrCobro::guardar($archivo, $vence, auth()->user()?->name);
            } catch (InvalidArgumentException | RuntimeException $e) {
                Notification::make()->title('No se pudo guardar el QR')->body($e->getMessage())->danger()->send();

                return;
            }

            Notification::make()
                ->title('QR guardado')
                ->body('Desde ahora es el que se usa para cobrar los domicilios.')
                ->success()
                ->send();
        } elseif ($actual === null) {
            throw ValidationException::withMessages(['data.archivo' => 'Elige la imagen del QR.']);
        } elseif ($vence?->toDateString() === $actual['vence']) {
            Notification::make()->title('No hay cambios para guardar')->info()->send();

            return;
        } else {
            QrCobro::cambiarVencimiento($vence);

            Notification::make()
                ->title($vence ? 'Fecha de vencimiento guardada' : 'El QR quedó sin fecha de vencimiento')
                ->success()
                ->send();
        }

        // Se vuelve a cargar la página para que el aviso "!" del menú quede al día
        $this->redirect(static::getUrl());
    }
}
