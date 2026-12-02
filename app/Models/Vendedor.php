<?php

namespace App\Models;

use App\Support\Telefono;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * Un vendedor: un remitente, reconocido por su celular (parte 5 del plan; lo aprobó Franz el 18 de noviembre).
 * Tiene un enlace privado y fijo, encarbox.org/v/…, donde ve cómo van los paquetes que dejó en los últimos 30 días
 * (App\Services\EnlaceVendedor). Se anota solo al registrar sus paquetes (anotar()) y su nombre es el último con
 * el que se registró. Los vendedores no entran al sistema: el enlace es todo lo que tienen.
 */
class Vendedor extends Model
{
    protected $table = 'vendedores';

    protected $fillable = ['telefono', 'nombre'];

    // El enlace es la llave de su página: no viaja a la pantalla del panel ni a ningún JSON
    protected $hidden = ['enlace'];

    protected function casts(): array
    {
        return [
            'enlace_enviado_at' => 'datetime',
            // Quién usa la app de su página (EnlaceVendedor::app): los anota la ruta vendedor.app, no un formulario
            'app_instalada_at' => 'datetime',
            'app_abierta_at' => 'datetime',
            // Su logo (App\Services\LogoVendedor): cuándo se subió. La versión (`logo`) y quién (`logo_por`) los
            // guarda el servicio, no un formulario
            'logo_at' => 'datetime',
            // Dónde se le recoge (App\Services\Recojos): se guarda una sola vez y no es obligatoria
            'lat' => 'decimal:7',
            'lng' => 'decimal:7',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Vendedor $vendedor) {
            $vendedor->enlace ??= self::nuevoEnlace();
        });
    }

    /** Sus paquetes. Los dos guardan el celular igual (+591…, App\Support\Telefono), así se encuentran por él. */
    public function paquetes(): HasMany
    {
        return $this->hasMany(Package::class, 'remitente_telefono', 'telefono');
    }

    public function enviadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'enlace_enviado_por');
    }

    /** Quién subió su logo desde el panel. Sin nadie, con logo, lo subió él desde su página (App\Services\LogoVendedor). */
    public function logoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'logo_por');
    }

    /** Los pedidos que anotó en su página antes de traerlos (App\Services\PedidosVendedor). */
    public function pedidos(): HasMany
    {
        return $this->hasMany(PedidoVendedor::class);
    }

    /** Los celulares donde activó los avisos de su página (App\Services\Avisos\AvisosVendedor). */
    public function suscripcionesAvisos(): HasMany
    {
        return $this->hasMany(SuscripcionVendedor::class);
    }

    public function recojos(): HasMany
    {
        return $this->hasMany(Recojo::class);
    }

    /** El recojo que falta hacer, si hay: un vendedor tiene como mucho uno (App\Services\Recojos). */
    public function recojoPendiente(): HasOne
    {
        return $this->hasOne(Recojo::class)->where('estado', 'pendiente');
    }

    /** ¿Ya sabemos dónde recogerle? */
    public function tieneUbicacion(): bool
    {
        return $this->lat !== null && $this->lng !== null;
    }

    /**
     * Anota al vendedor de ese celular, o le pone al día el nombre (el último con el que se registró).
     * Null si el celular no es válido: un remitente sin celular no tiene enlace.
     */
    public static function anotar(?string $telefono, ?string $nombre): ?self
    {
        $telefono = Telefono::normalizar($telefono);

        if ($telefono === null) {
            return null;
        }

        $nombre = mb_substr(trim((string) $nombre), 0, 255);
        $vendedor = self::query()->firstOrCreate(['telefono' => $telefono], ['nombre' => $nombre !== '' ? $nombre : 'Sin nombre']);

        if ($nombre !== '' && $vendedor->nombre !== $nombre) {
            $vendedor->update(['nombre' => $nombre]);
        }

        return $vendedor;
    }

    /** El vendedor que dejó este paquete (y lo anota, si todavía no estaba). */
    public static function delPaquete(Package $paquete): ?self
    {
        return self::anotar($paquete->remitente_telefono, $paquete->remitente_nombre);
    }

    /** La dirección de su página: https://encarbox.org/v/… */
    public function url(): string
    {
        return route('vendedor', ['enlace' => $this->enlace]);
    }

    /**
     * Un enlace nuevo: el de antes deja de funcionar, también el del QR de los comprobantes ya impresos. Hay que
     * volver a enviárselo, así que se borra que ya se le envió. Y los celulares con los avisos de su página dejan de
     * recibirlos: quien tenga el enlace de antes ya no es él (los vuelve a activar con el nuevo).
     */
    public function cambiarEnlace(): void
    {
        $this->forceFill([
            'enlace' => self::nuevoEnlace(),
            'enlace_enviado_at' => null,
            'enlace_enviado_por' => null,
        ])->save();

        $this->suscripcionesAvisos()->delete();
    }

    /** 20 letras y números al azar: nadie llega a la página de un vendedor probando enlaces. */
    public static function nuevoEnlace(): string
    {
        do {
            $enlace = Str::random(20);
        } while (self::query()->where('enlace', $enlace)->exists());

        return $enlace;
    }
}
