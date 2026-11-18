<?php

namespace App\Filament\Pages\Auth;

use App\Services\BloqueoCuentas;
use App\Services\SesionInactiva;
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

    public function authenticate(): ?LoginResponse
    {
        $correo = $this->correo();

        // Bloqueada: no entra ni con la contraseña correcta. No se gasta un intento más
        if ($correo !== '' && ($hasta = BloqueoCuentas::hasta($correo)) !== null) {
            $this->avisarBloqueo($hasta);
        }

        $respuesta = parent::authenticate();

        // Entró: los fallos de antes ya no cuentan
        if ($respuesta !== null && $correo !== '') {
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
