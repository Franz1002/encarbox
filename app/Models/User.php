<?php

namespace App\Models;

use App\Services\BitacoraCuentas;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements FilamentUser
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasRoles;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        // Su propio celular, en E.164 (+591…): lo verá el cliente en el seguimiento de su paquete
        'celular',
        'password',
        'activo',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'activo' => 'boolean',
            'superusuario' => 'boolean',
            // Lo que marcó la última vez al registrar (App\Support\OpcionesRegistro)
            'opciones_registro' => 'array',
            'preferencias_avisos' => 'array',
        ];
    }

    /**
     * El superusuario (la cuenta de Franz) solo lo cambia él mismo. Lo cuida Usuarios (UserResource) y,
     * por si algún día otra pantalla llega a esta cuenta, también el modelo: con alguien más en la sesión,
     * cualquier cambio a esa cuenta se rechaza. La marca de superusuario no se cambia desde el panel:
     * se pone y se quita en el servidor (`php artisan usuario:superusuario`), donde no hay sesión.
     */
    protected static function booted(): void
    {
        static::updating(function (User $usuario): void {
            $quien = auth()->user();

            if ($quien !== null && ($usuario->isDirty('superusuario') || ($usuario->getOriginal('superusuario') && ! $quien->is($usuario)))) {
                throw new AuthorizationException('La cuenta del superusuario solo la cambia él mismo.');
            }
        });

        // Lo que cambió de la cuenta queda en la bitácora, venga de donde venga (Usuarios, Mi cuenta, un comando)
        static::updated(fn (User $usuario) => BitacoraCuentas::cambiada($usuario));

        static::deleting(function (User $usuario): void {
            if ($usuario->superusuario && auth()->user() !== null) {
                throw new AuthorizationException('La cuenta del superusuario no se puede borrar.');
            }
        });
    }

    /** ¿Esta cuenta es de un superusuario que no es quien está mirando? Entonces no la puede cambiar. */
    public function protegidaPara(?User $quien): bool
    {
        return (bool) $this->superusuario && ! ($quien?->is($this) ?? false);
    }

    /** Solo las cuentas activas pueden entrar al panel. */
    public function canAccessPanel(Panel $panel): bool
    {
        return (bool) $this->activo;
    }
}