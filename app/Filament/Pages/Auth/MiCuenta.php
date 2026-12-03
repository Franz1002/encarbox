<?php

namespace App\Filament\Pages\Auth;

use App\Support\Demo;
use App\Filament\Resources\UserResource;
use App\Models\SuscripcionAvisos;
use App\Services\Avisos\AvisosCelular;
use App\Services\Avisos\AvisosImpresora;
use App\Services\Avisos\AvisosPanel;
use App\Support\Permisos;
use App\Support\PreferenciasAvisos;
use App\Support\Pantalla;
use App\Support\Telefono;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\View;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Auth\EditProfile;
use Illuminate\Support\Facades\Hash;

/**
 * "Mi cuenta": cada persona ve sus datos, cambia su propia contraseña y, quienes cobran, activan los avisos al celular.
 *
 * El nombre y el correo no se cambian aquí. El nombre sale en los tickets ("Atendido por") y en
 * los registros de entrega, así que lo pone un administrador en Usuarios. Para cambiar la
 * contraseña se pide la actual: el celular puede haber quedado desbloqueado en otras manos.
 */
class MiCuenta extends EditProfile
{
    /** La dirección queda en español, como las demás: /admin/mi-cuenta */
    protected static ?string $slug = 'mi-cuenta';

    /**
     * Qué avisos quiere esta persona (App\Support\PreferenciasAvisos), con las casillas de "Qué avisos quieres": se
     * guardan al tocarlas, sin botón.
     *
     * @var array{campana: array<string, bool>, celular: array<string, bool>, sonido: bool}
     */
    public array $preferencias = [];

    public function mount(): void
    {
        parent::mount();

        $this->preferencias = PreferenciasAvisos::de($this->getUser());
    }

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

                // Los avisos al celular (App\Services\Avisos\AvisosCelular): cada persona los activa en cada equipo
                // donde los quiera. Solo quienes cobran: al repartidor no le llegan
                Section::make(fn (): string => 'Avisos en ' . self::esteEquipo())
                    ->compact()
                    ->visible(fn (): bool => AvisosCelular::puedeRecibir($this->getUser()))
                    ->schema([
                        View::make('filament.cuenta.avisos')
                            ->viewData(fn (): array => [
                                'equipo' => self::esteEquipo(),
                                'equipos' => SuscripcionAvisos::query()
                                    ->where('user_id', $this->getUser()->getKey())
                                    ->orderByDesc('updated_at')
                                    ->get(),
                            ]),
                    ]),

                // Qué avisos quiere (desde el 23 de noviembre): por grupos, la campana y el celular por separado, y si la
                // campana suena. Solo quienes tienen campana (administradores y caja)
                Section::make('Qué avisos quieres')
                    ->compact()
                    ->visible(fn (): bool => AvisosPanel::puedeVer($this->getUser()))
                    ->schema([
                        View::make('filament.cuenta.preferencias-avisos')
                            ->viewData(fn (): array => ['grupos' => $this->gruposQueVe(), 'celular' => AvisosCelular::puedeRecibir($this->getUser())]),
                    ]),

                Section::make('Cambiar contraseña')
                    ->compact()
                    // En la demo, la cuenta la usan todos los que entran con ese botón (App\Support\Demo)
                    ->visible(fn (): bool => ! $this->esDemo())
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

    /**
     * Los grupos de avisos que le pueden llegar a esta persona, con su nombre y qué trae cada uno: los de domicilios a
     * quien cobra, los mensajes a quien atiende Conversaciones y los de la impresora a quien la ve.
     *
     * @return array<string, array{nombre: string, que: string, alCelular: bool}>
     */
    private function gruposQueVe(): array
    {
        $usuario = $this->getUser();

        return array_filter([
            'domicilios' => Permisos::puede(Permisos::COBRAR, $usuario)
                ? ['nombre' => 'Domicilios y cobros', 'que' => 'Pedidos de entrega, comprobantes, cobros por vencer y vencidos.', 'alCelular' => true]
                : null,
            'mensajes' => Permisos::puede(Permisos::CONVERSACIONES, $usuario)
                ? ['nombre' => 'Mensajes de clientes', 'que' => 'Lo que escriben los clientes al WhatsApp del sistema y el sistema no atiende solo.', 'alCelular' => true]
                : null,
            'impresora' => AvisosImpresora::puedeVer($usuario)
                ? ['nombre' => 'Impresora', 'que' => 'Desconectada, trabada o un ticket que no salió.', 'alCelular' => false]
                : null,
            'vendedores' => Permisos::puede(Permisos::REGISTRAR, $usuario)
                ? ['nombre' => 'Vendedores', 'que' => 'Quien pide ser vendedor desde el sitio web, y los recojos que piden los vendedores.', 'alCelular' => false]
                : null,
            'calificaciones' => Permisos::puede(Permisos::VER_REPORTES, $usuario)
                ? ['nombre' => 'Calificaciones', 'que' => 'Un cliente que calificó con 1 o 2 estrellas.', 'alCelular' => false]
                : null,
            'sistema' => Permisos::esSuperusuario($usuario)
                ? ['nombre' => 'Errores del sistema', 'que' => 'Algo que falló en el sistema (Seguridad → Errores).', 'alCelular' => false]
                : null,
        ]);
    }

    /**
     * Una casilla de "Qué avisos quieres": se guarda en el momento. Solo lo de esta persona, y solo las casillas que
     * existen (lo que llegue armado a mano desde el navegador se ignora).
     */
    public function updatedPreferencias(): void
    {
        $usuario = $this->getUser();

        if (! AvisosPanel::puedeVer($usuario)) {
            $this->preferencias = PreferenciasAvisos::de($usuario);

            return;
        }

        PreferenciasAvisos::guardar($usuario, $this->preferencias);
        $this->preferencias = PreferenciasAvisos::de($usuario->refresh());

        Notification::make()->success()->title('Guardado')->duration(2500)->send();
    }

    /** "Quitar" en la lista de equipos con avisos: uno que ya no se usa (o que se perdió). Solo los propios. */
    public function quitarEquipo(int $id): void
    {
        $quitado = SuscripcionAvisos::query()
            ->whereKey($id)
            ->where('user_id', $this->getUser()->getKey())
            ->delete();

        if ($quitado > 0) {
            Notification::make()->success()->title('Listo: ese equipo ya no recibe avisos.')->send();
        }
    }

    /** "este celular" o "esta computadora", según la pantalla (App\Support\Pantalla): es para el texto, nada más. */
    private static function esteEquipo(): string
    {
        return Pantalla::esCelular() ? 'este celular' : 'esta computadora';
    }

    public function save(): void
    {
        // Lo mismo que esconde la sección, por si el pedido llega igual
        abort_if($this->esDemo(), 403);

        parent::save();

        // El formulario queda en blanco después de guardar (los otros dos campos los limpia la página base)
        $this->data['actual'] = null;
    }

    /** Aquí solo se cambia la contraseña: no hay nada que cancelar. */
    protected function getFormActions(): array
    {
        if ($this->esDemo()) {
            return [];
        }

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

    /** ¿Es una de las cuentas de la demo? Su contraseña no se cambia: la usan todos los que entran. */
    private function esDemo(): bool
    {
        return Demo::activo() && Demo::esCuentaDemo($this->getUser());
    }

    private function rol(): string
    {
        $rol = $this->getUser()->roles->first()?->name;

        return UserResource::ROLES[$rol] ?? 'Sin rol';
    }
}
