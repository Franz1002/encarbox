<?php

namespace App\Filament\Pages\Auth;

use App\Models\Acceso;
use App\Models\User;
use App\Services\BitacoraCuentas;
use App\Services\BloqueoCuentas;
use App\Services\SesionInactiva;
use App\Support\Demo;
use Filament\Facades\Filament;
use Filament\Http\Responses\Auth\Contracts\LoginResponse;
use Filament\Notifications\Notification;
use Filament\Pages\Auth\Login;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * El inicio de sesión del panel, con el bloqueo por contraseñas equivocadas (App\Services\BloqueoCuentas):
 * 5 intentos fallidos bloquean la cuenta 5 minutos. Todo lo demás es el de Filament, que además deja
 * solo 5 intentos por minuto desde una misma conexión.
 *
 * No tiene "Recordarme": la sesión se cierra a los 30 minutos sin uso (App\Services\SesionInactiva), y con
 * "Recordarme" volvía a abrirse sola al día siguiente.
 *
 * Cada intento queda en el registro de accesos (App\Models\Acceso): las entradas, las contraseñas
 * equivocadas, los intentos con la cuenta bloqueada y los frenados por demasiados intentos.
 */
class IniciarSesion extends Login
{
    public function mount(): void
    {
        parent::mount();

        // Llegó aquí porque su sesión se cerró por no usarla (SesionInactiva::urlInicio)
        if (request()->boolean('inactiva') && ! Filament::auth()->check()) {
            Notification::make()
                ->title('Tu sesión se cerró')
                ->body('Pasaron ' . SesionInactiva::MINUTOS . ' minutos sin usar el sistema. Por seguridad, vuelve a entrar.')
                ->warning()
                ->persistent()
                ->send();
        }
    }

    /** El formulario de Filament sin "Recordarme". */
    protected function getForms(): array
    {
        return [
            'form' => $this->form(
                $this->makeForm()
                    ->schema([
                        $this->getEmailFormComponent(),
                        $this->getPasswordFormComponent(),
                    ])
                    ->statePath('data'),
            ),
        ];
    }

    /**
     * La demo (App\Support\Demo): entra con la cuenta de ese rol, sin contraseña. Fuera de la demo no existe (404),
     * aunque alguien lo llame armando el pedido a mano.
     */
    public function entrarComo(string $rol): ?LoginResponse
    {
        abort_unless(Demo::activo(), 404);

        $usuario = Demo::cuenta($rol);

        if ($usuario === null) {
            Notification::make()
                ->title('La demo todavía no tiene sus datos')
                ->body('Falta cargarlos en el servidor con «php artisan demo:reiniciar».')
                ->danger()
                ->send();

            return null;
        }

        Filament::auth()->login($usuario);
        session()->regenerate();
        Acceso::anotar('ingreso', $usuario, null, 'Demo: entró como ' . Demo::ROLES[$rol]);

        return app(LoginResponse::class);
    }

    public function authenticate(): ?LoginResponse
    {
        $correo = $this->correo();

        // Bloqueada: no entra ni con la contraseña correcta. No se gasta un intento más
        if ($correo !== '' && ($hasta = BloqueoCuentas::hasta($correo)) !== null) {
            Acceso::anotar('bloqueada', null, $correo, 'Bloqueada hasta las ' . $hasta->format('H:i'));
            $this->avisarBloqueo($hasta);
        }

        // Si al entrar Laravel vuelve a cifrar la contraseña, no es un cambio de contraseña (BitacoraCuentas::alEntrar)
        $respuesta = BitacoraCuentas::alEntrar(fn () => parent::authenticate());

        // Filament devuelve null solo cuando frena por demasiados intentos desde esta conexión (5 por minuto)
        if ($respuesta === null) {
            Acceso::anotar('demasiados', null, $correo !== '' ? $correo : null);

            return null;
        }

        // Entró: los fallos de antes ya no cuentan
        $usuario = Filament::auth()->user();
        Acceso::anotar('ingreso', $usuario instanceof User ? $usuario : null);

        if ($correo !== '') {
            BloqueoCuentas::entro($correo);
        }

        return $respuesta;
    }

    /**
     * Filament llega aquí cuando el correo y la contraseña no coinciden (o la cuenta está desactivada).
     * Se anota el fallo; al quinto, la cuenta queda bloqueada. Cuando quedan pocos intentos, se avisa.
     */
    protected function throwFailureValidationException(): never
    {
        $correo = $this->correo();

        // Al registro de accesos; con la cuenta bien escrita pero desactivada, Filament también llega aquí
        $cuenta = $correo !== '' ? User::query()->whereRaw('LOWER(email) = ?', [$correo])->first() : null;
        Acceso::anotar('fallido', $cuenta, $correo, $cuenta !== null && ! $cuenta->activo ? 'La cuenta está desactivada' : null);

        if ($correo !== '' && ($hasta = BloqueoCuentas::fallo($correo)) !== null) {
            $this->avisarBloqueo($hasta);
        }

        $mensaje = __('filament-panels::pages/auth/login.messages.failed');
        $quedan = BloqueoCuentas::quedan($correo);

        if ($correo !== '' && $quedan <= 2) {
            $mensaje .= ' ' . ($quedan === 1 ? 'Te queda 1 intento' : "Te quedan {$quedan} intentos")
                . ' antes de que la cuenta se bloquee por ' . BloqueoCuentas::MINUTOS . ' minutos.';
        }

        throw ValidationException::withMessages(['data.email' => $mensaje]);
    }

    private function avisarBloqueo(Carbon $hasta): never
    {
        throw ValidationException::withMessages([
            'data.email' => 'Por seguridad, esta cuenta quedó bloqueada hasta las ' . $hasta->format('H:i')
                . ' por demasiados intentos fallidos. Si necesitas entrar antes, avísale al administrador principal: solo él puede quitar el bloqueo.',
        ]);
    }

    private function correo(): string
    {
        return mb_strtolower(trim((string) ($this->data['email'] ?? '')));
    }
}
