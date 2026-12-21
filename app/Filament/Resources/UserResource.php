<?php

namespace App\Filament\Resources;

use App\Filament\Resources\UserResource\Pages;
use App\Models\User;
use App\Services\BloqueoCuentas;
use App\Services\Sucursales;
use App\Support\Permisos;
use App\Support\Telefono;
use Closure;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

class UserResource extends Resource
{
    protected static ?string $model = User::class;
    protected static ?string $modelLabel = 'Usuario';
    protected static ?string $pluralModelLabel = 'Usuarios';
    protected static ?string $navigationLabel = 'Usuarios';
    protected static ?string $navigationIcon = 'heroicon-o-users';
    protected static ?string $navigationGroup = 'Administración';
    protected static ?int $navigationSort = 90;

    /** Los roles con su nombre para el personal. Qué puede cada uno: App\Support\Permisos. */
    public const ROLES = Permisos::ROLES;

    /** En la lista de sucursales de una cuenta, «Todas»: se guarda vacía (el administrador general). */
    public const TODAS = 'todas';

    // Solo el administrador gestiona usuarios; las cuentas no se borran, se desactivan
    public static function canViewAny(): bool
    {
        return Permisos::puede(Permisos::USUARIOS);
    }

    public static function canCreate(): bool
    {
        return static::canViewAny();
    }

    // La cuenta del superusuario solo la cambia él mismo: ningún otro administrador entra a editarla
    public static function canEdit(Model $record): bool
    {
        return static::canViewAny() && ! ($record instanceof User && $record->protegidaPara(auth()->user()));
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Cuenta')
                ->schema([
                    Forms\Components\TextInput::make('name')
                        ->label('Nombre completo')
                        ->helperText('Nombre real: aparece en los tickets ("Atendido por") y en los registros')
                        ->required()
                        ->maxLength(120),

                    Forms\Components\TextInput::make('email')
                        ->label('Correo (para iniciar sesión)')
                        ->email()
                        ->required()
                        ->maxLength(120)
                        ->unique(ignoreRecord: true),

                    // Cada cuenta, su propio número (17 de noviembre). Se guarda como en los paquetes (+591…) y se
                    // muestra con los 8 dígitos. Se compara ya normalizado: "70000001" y "+591 7000 0001" son el mismo
                    Telefono::conPais(Forms\Components\TextInput::make('celular'))
                        ->label('Celular')
                        ->required()
                        ->maxLength(20)
                        ->formatStateUsing(fn (?string $state): ?string => filled($state) ? Telefono::corto($state) : null)
                        ->dehydrateStateUsing(fn (?string $state): ?string => Telefono::normalizar($state))
                        ->rule(Telefono::regla())
                        ->rule(fn (?Model $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                            $numero = Telefono::normalizar((string) $value);

                            if ($numero !== null && User::query()->where('celular', $numero)->when($record, fn ($q) => $q->whereKeyNot($record->getKey()))->exists()) {
                                $fail('Ese celular ya es de otra cuenta: cada persona tiene el suyo.');
                            }
                        })
                        ->validationMessages([
                            'required' => 'Escribe el celular de esta persona.',
                            'max' => 'Ese número es demasiado largo.',
                        ])
                        ->helperText('Su propio número. El cliente verá el de quien le lleva el paquete.'),

                    Forms\Components\TextInput::make('password')
                        ->label('Contraseña')
                        ->password()
                        ->revealable()
                        ->minLength(8)
                        ->required(fn (string $operation) => $operation === 'create')
                        ->dehydrated(fn ($state) => filled($state))
                        ->helperText(fn (string $operation) => $operation === 'edit'
                            ? 'Déjala vacía para no cambiarla'
                            : 'Mínimo 8 caracteres. Cada persona la cambia luego en "Mi cuenta".'),

                    Forms\Components\Select::make('rol')
                        ->label('Rol')
                        ->options(self::ROLES)
                        ->required()
                        ->dehydrated(false)
                        ->afterStateHydrated(function ($component, $record) {
                            $component->state($record?->roles->first()?->name ?? 'cajero');
                        })
                        ->disabled(fn (?Model $record) => $record?->getKey() === auth()->id())
                        ->helperText('Administrador: todo. Caja: registra y entrega en la oficina, cobra los domicilios y ve la caja; las zonas, el QR y los costos solo los mira. Repartidor: solo Mi ruta y sus entregas a domicilio.'),

                    // La sucursal de la cuenta (V4, parte 4a, 21 de diciembre). «Todas» es el administrador general: solo
                    // un administrador. Caja y los repartidores, siempre una. Nadie cambia la suya (como el rol): un
                    // general que se pone una sucursal perdería Usuarios en ese momento
                    Forms\Components\Select::make('sucursal_id')
                        ->label('Sucursal')
                        ->options(fn (): array => [self::TODAS => 'Todas (administrador general)'] + Sucursales::opciones())
                        ->default(fn (): ?int => \App\Models\Sucursal::query()->where('principal', true)->value('id'))
                        ->required()
                        ->native(true)
                        ->formatStateUsing(fn (mixed $state, string $operation): mixed => $operation === 'edit' && $state === null ? self::TODAS : $state)
                        ->dehydrateStateUsing(fn (mixed $state): ?int => $state === self::TODAS || blank($state) ? null : (int) $state)
                        ->rule(fn (Forms\Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get): void {
                            if ($value === self::TODAS && $get('rol') !== Permisos::ADMIN) {
                                $fail('Caja y los repartidores son de una sucursal: elige cuál.');
                            } elseif ($value !== self::TODAS && ! array_key_exists((int) $value, Sucursales::opciones())) {
                                $fail('Elige una sucursal de la lista.');
                            }
                        })
                        ->validationMessages(['required' => 'Elige la sucursal de esta persona.'])
                        ->disabled(fn (?Model $record) => $record?->getKey() === auth()->id())
                        ->helperText('Dónde trabaja. Un administrador de una sucursal hace todo lo de esa sucursal, pero no ve Usuarios ni cambia los ajustes de la empresa. «Todas» es el administrador general.'),

                    Forms\Components\Toggle::make('activo')
                        ->label('Cuenta activa')
                        ->default(true)
                        ->disabled(fn (?Model $record) => $record?->getKey() === auth()->id())
                        ->helperText('Si se desactiva, la persona ya no puede entrar, pero su historial se conserva.'),
                ])
                ->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return static::tabla($table);
    }

    /**
     * La lista de usuarios. En el celular la tabla no entra: con $tarjetas cada cuenta es una tarjeta,
     * como en Paquetes, con la misma búsqueda y las mismas acciones. Lo decide ListUsers, según la pantalla.
     */
    public static function tabla(Table $table, bool $tarjetas = false): Table
    {
        $tabla = $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->label('Nombre')
                    ->description(fn (User $record): ?string => collect([
                        $record->superusuario ? 'Superusuario: solo él cambia su cuenta' : null,
                        // 5 contraseñas equivocadas: la quita el superusuario o se va sola (App\Services\BloqueoCuentas)
                        BloqueoCuentas::texto($record->email),
                    ])->filter()->implode('. ') ?: null)
                    ->searchable(),

                Tables\Columns\TextColumn::make('email')
                    ->label('Correo')
                    ->searchable(),

                Tables\Columns\TextColumn::make('celular')
                    ->label('Celular')
                    ->formatStateUsing(fn (?string $state): string => Telefono::corto($state))
                    ->placeholder('Falta')
                    ->searchable(),

                Tables\Columns\TextColumn::make('roles.name')
                    ->label('Rol')
                    ->badge()
                    ->formatStateUsing(fn ($state) => self::ROLES[$state] ?? $state),

                Tables\Columns\TextColumn::make('sucursal.nombre')
                    ->label('Sucursal')
                    ->placeholder('Todas'),

                Tables\Columns\IconColumn::make('activo')
                    ->label('Activa')
                    ->boolean(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Creado')
                    ->dateTime('d/m/Y')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->actions([
                // Primero: solo aparece en una cuenta bloqueada, y así no queda fuera de la vista en pantallas angostas
                static::quitarBloqueo(),
                Tables\Actions\EditAction::make(),
                static::alternar(),
            ])
            ->defaultSort('name');

        // En el celular: una tarjeta por cuenta. "Editar" va a todo el ancho y "Desactivar", en los tres puntos
        return $tarjetas
            ? $tabla
                ->columns(static::tarjeta())
                ->contentGrid(['default' => 1])
                ->recordClasses('eb-tarjeta')
                ->actions([
                    Tables\Actions\EditAction::make(),
                    Tables\Actions\ActionGroup::make([static::alternar(), static::quitarBloqueo()]),
                ])
            : $tabla;
    }

    /** Activar o desactivar una cuenta. Nadie se desactiva a sí mismo, y al superusuario no lo desactiva nadie. */
    protected static function alternar(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('alternar')
            ->label(fn (User $record) => $record->activo ? 'Desactivar' : 'Activar')
            ->icon(fn (User $record) => $record->activo ? 'heroicon-o-lock-closed' : 'heroicon-o-lock-open')
            ->color('gray')
            ->visible(fn (User $record) => $record->id !== auth()->id() && ! $record->superusuario && ! $record->protegidaPara(auth()->user()))
            ->requiresConfirmation()
            ->action(function (User $record): void {
                // Lo mismo que esconde el botón, por si el pedido llega igual
                if ($record->id === auth()->id() || $record->superusuario || $record->protegidaPara(auth()->user())) {
                    return;
                }

                $record->update(['activo' => ! $record->activo]);
            });
    }

    /**
     * Quitar el bloqueo por contraseñas equivocadas antes de los 5 minutos. Solo el superusuario
     * (la tabla de permisos: "Bitácora y quitar bloqueos"), y la persona tiene que haberle avisado.
     */
    protected static function quitarBloqueo(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('quitarBloqueo')
            ->label('Quitar bloqueo')
            ->icon('heroicon-o-lock-open')
            ->color('warning')
            ->visible(fn (User $record): bool => (bool) auth()->user()?->superusuario && BloqueoCuentas::hasta($record->email) !== null)
            ->requiresConfirmation()
            ->modalHeading('Quitar el bloqueo')
            ->modalDescription(fn (User $record): string => 'La cuenta de ' . $record->name . ' se bloqueó por contraseñas equivocadas. Quítalo solo si esa persona te avisó que fue ella.')
            ->modalSubmitActionLabel('Quitar bloqueo')
            ->action(function (User $record): void {
                // Lo mismo que esconde el botón, por si el pedido llega igual
                if (! auth()->user()?->superusuario) {
                    return;
                }

                BloqueoCuentas::quitar($record->email);

                Notification::make()->title('Bloqueo quitado')->body($record->name . ' ya puede iniciar sesión.')->success()->send();
            });
    }

    /**
     * Una cuenta en el celular. Es una sola columna con su propia vista
     * (resources/views/filament/tables/tarjeta-usuario.blade.php); el estilo es el de las tarjetas de
     * Paquetes, en public/css/app-movil.css. Se busca por nombre y por correo, como en la tabla.
     */
    protected static function tarjeta(): array
    {
        return [
            Tables\Columns\Layout\Stack::make([
                Tables\Columns\ViewColumn::make('tarjeta')
                    ->view('filament.tables.tarjeta-usuario')
                    ->state(fn (User $record): array => [
                        'nombre' => $record->name,
                        'correo' => $record->email,
                        'celular' => filled($record->celular) ? Telefono::corto($record->celular) : null,
                        'rol' => self::ROLES[$record->roles->first()?->name] ?? 'Sin rol',
                        'sucursal' => $record->sucursal?->nombre ?? 'Todas las sucursales',
                        'activo' => (bool) $record->activo,
                        'superusuario' => (bool) $record->superusuario,
                        'bloqueo' => BloqueoCuentas::texto($record->email),
                    ])
                    ->searchable(['name', 'email', 'celular']),
            ]),
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListUsers::route('/'),
            'create' => Pages\CreateUser::route('/create'),
            'edit' => Pages\EditUser::route('/{record}/edit'),
        ];
    }
}