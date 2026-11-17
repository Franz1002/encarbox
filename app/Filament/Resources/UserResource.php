<?php

namespace App\Filament\Resources;

use App\Filament\Resources\UserResource\Pages;
use App\Models\User;
use App\Support\Permisos;
use Filament\Forms;
use Filament\Forms\Form;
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
                    ->description(fn (User $record): ?string => $record->superusuario ? 'Superusuario: solo él cambia su cuenta' : null)
                    ->searchable(),

                Tables\Columns\TextColumn::make('email')
                    ->label('Correo')
                    ->searchable(),

                Tables\Columns\TextColumn::make('roles.name')
                    ->label('Rol')
                    ->badge()
                    ->formatStateUsing(fn ($state) => self::ROLES[$state] ?? $state),

                Tables\Columns\IconColumn::make('activo')
                    ->label('Activa')
                    ->boolean(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Creado')
                    ->dateTime('d/m/Y')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->actions([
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
                    Tables\Actions\ActionGroup::make([static::alternar()]),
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
            ->visible(fn (User $record) => $record->id !== auth()->id() && ! $record->superusuario)
            ->requiresConfirmation()
            ->action(function (User $record): void {
                // Lo mismo que esconde el botón, por si el pedido llega igual
                if ($record->id === auth()->id() || $record->superusuario) {
                    return;
                }

                $record->update(['activo' => ! $record->activo]);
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
                        'rol' => self::ROLES[$record->roles->first()?->name] ?? 'Sin rol',
                        'activo' => (bool) $record->activo,
                        'superusuario' => (bool) $record->superusuario,
                    ])
                    ->searchable(['name', 'email']),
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