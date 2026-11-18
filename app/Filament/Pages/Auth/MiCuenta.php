<?php

namespace App\Filament\Pages\Auth;

use App\Filament\Resources\UserResource;
use App\Support\Telefono;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Auth\EditProfile;
use Illuminate\Support\Facades\Hash;

/**
 * "Mi cuenta": cada persona ve sus datos y cambia su propia contraseña.
 *
 * El nombre y el correo no se cambian aquí. El nombre sale en los tickets ("Atendido por") y en
 * los registros de entrega, así que lo pone un administrador en Usuarios. Para cambiar la
 * contraseña se pide la actual: el celular puede haber quedado desbloqueado en otras manos.
 */
class MiCuenta extends EditProfile
{
    /** La dirección queda en español, como las demás: /admin/mi-cuenta */
    protected static ?string $slug = 'mi-cuenta';

    public static function getLabel(): string
    {
        return 'Mi cuenta';
    }

    public function form(Form $form): Form
    {
        return $form
            // En el panel los campos van uno debajo del otro, con su etiqueta arriba: se lee mejor en el celular
            ->inlineLabel(false)
            ->schema([
                // En el celular ocupa poco: el nombre y el rol en una fila y el correo debajo.
                // Lo que se viene a hacer aquí es cambiar la contraseña, y tiene que quedar a la vista
                Section::make('Tus datos')
                    ->description(fn (): string => $this->getUser()->hasRole('admin')
                        ? 'Tu nombre, tu correo y tu celular se cambian en Administración → Usuarios.'
                        : 'Si hay que corregir tu nombre, tu correo o tu celular, pídeselo a un administrador.')
                    ->compact()
                    ->schema([
                        Placeholder::make('nombre')
                            ->label('Nombre')
                            ->content(fn (): string => (string) $this->getUser()->name),
                        Placeholder::make('rol')
                            ->label('Rol')
                            ->content(fn (): string => $this->rol()),
                        Placeholder::make('correo')
                            ->label('Correo (para iniciar sesión)')
                            ->content(fn (): string => (string) $this->getUser()->email)
                            ->columnSpan(['default' => 2, 'sm' => 1]),
                        Placeholder::make('celular')
                            ->label('Celular')
                            ->content(fn (): string => filled($this->getUser()->celular)
                                ? Telefono::corto($this->getUser()->celular)
                                : 'Falta: pídeselo a un administrador')
                            ->columnSpan(['default' => 2, 'sm' => 1]),
                    ])
                    ->columns(['default' => 2, 'sm' => 3]),

                Section::make('Cambiar contraseña')
                    ->compact()
                    ->schema([
                        TextInput::make('actual')
                            ->label('Contraseña actual')
                            ->password()
                            ->revealable()
                            ->autocomplete('current-password')
                            ->required()
                            ->currentPassword()
                            ->dehydrated(false)
                            ->validationMessages([
                                'required' => 'Escribe tu contraseña actual.',
                                'current_password' => 'Esa no es tu contraseña actual.',
                            ]),
                        TextInput::make('password')
                            ->label('Contraseña nueva')
                            ->password()
                            ->revealable()
                            ->autocomplete('new-password')
                            ->required()
                            ->minLength(8)
                            ->maxLength(120)
                            ->different('actual')
                            ->helperText('Mínimo 8 caracteres.')
                            // Se guarda cifrada, igual que la guarda Usuarios
                            ->dehydrateStateUsing(fn (string $state): string => Hash::make($state))
                            ->validationMessages([
                                'required' => 'Escribe la contraseña nueva.',
                                'min' => 'La contraseña nueva tiene que tener al menos 8 caracteres.',
                                'max' => 'La contraseña nueva es demasiado larga.',
                                'different' => 'La contraseña nueva tiene que ser distinta de la actual.',
                            ]),
                        TextInput::make('passwordConfirmation')
                            ->label('Repite la contraseña nueva')
                            ->password()
                            ->revealable()
                            ->autocomplete('new-password')
                            ->required()
                            ->same('password')
                            ->dehydrated(false)
                            ->validationMessages([
                                'required' => 'Repite la contraseña nueva.',
                                'same' => 'Las dos contraseñas nuevas no coinciden.',
                            ]),
                    ])
                    ->columns(['sm' => 3]),
            ]);
    }

    public function save(): void
    {
        parent::save();

        // El formulario queda en blanco después de guardar (los otros dos campos los limpia la página base)
        $this->data['actual'] = null;
    }

    /** Aquí solo se cambia la contraseña: no hay nada que cancelar. */
    protected function getFormActions(): array
    {
        return [
            $this->getSaveFormAction()->label('Cambiar contraseña'),
        ];
    }

    protected function getSavedNotification(): ?Notification
    {
        return Notification::make()
            ->success()
            ->title('Contraseña cambiada')
            ->body('La próxima vez que inicies sesión, entra con la nueva.');
    }

    private function rol(): string
    {
        $rol = $this->getUser()->roles->first()?->name;

        return UserResource::ROLES[$rol] ?? 'Sin rol';
    }
}
