<?php

namespace App\Services;

use App\Filament\Resources\CalificacionResource;
use App\Models\Calificacion;
use App\Models\Package;
use App\Models\User;
use App\Services\Avisos\AvisosPanel;
use App\Support\Permisos;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Throwable;

/**
 * «¿Cómo le fue?» (3 de diciembre, a pedido de Franz): en el seguimiento de su paquete entregado, el cliente lo califica
 * de 1 a 5 estrellas, con un comentario si quiere. Lo eligió Franz (la opción recomendada):
 *
 * - Una sola vez por paquete, y solo quien puede ver ese paquete en la web (acertó su número y los 4 dígitos).
 * - Después de calificar, con las estrellas que sean, se le ofrece la reseña en Google (pedírsela solo a los contentos va
 *   contra las reglas de Google). Con 1 o 2, además, llega a la campana de los administradores.
 * - Los administradores las ven en Reportes → Calificaciones.
 *
 * El gracias por WhatsApp al entregar un domicilio (App\Jobs\AgradecerEntrega) lleva el enlace.
 */
final class Calificaciones
{
    public const AVISO = 'calificacion_mala';

    /** Desde cuántas estrellas se le dice «Nos alegra que le haya ido bien». La reseña en Google se ofrece a todos. */
    public const BUENA = 4;

    /** Hasta cuántas estrellas llega a la campana. */
    public const PARA_AVISAR = 2;

    public static function puedeCalificar(Package $paquete): bool
    {
        return $paquete->estado === 'entregado';
    }

    public static function de(Package $paquete): ?Calificacion
    {
        return Calificacion::query()->where('package_id', $paquete->id)->first();
    }

    /** Guarda la calificación. Null si ya tenía una (la de antes queda: se califica una sola vez). */
    public static function guardar(Package $paquete, int $estrellas, ?string $comentario): ?Calificacion
    {
        $comentario = trim((string) preg_replace('/\s+/u', ' ', (string) $comentario));

        try {
            $calificacion = Calificacion::create([
                'package_id' => $paquete->id,
                'codigo' => (string) $paquete->codigo,
                'estrellas' => max(1, min(5, $estrellas)),
                'comentario' => $comentario !== '' ? Str::limit($comentario, 495) : null,
                'entrega' => $paquete->domicilio ? 'domicilio' : 'oficina',
                'entregado_por' => $paquete->entregado_por,
            ]);
        } catch (QueryException) {
            // Ya había una: dos envíos a la vez, o el mismo formulario mandado otra vez
            return null;
        }

        if ($calificacion->estrellas <= self::PARA_AVISAR) {
            self::avisar($calificacion, $paquete);
        }

        return $calificacion;
    }

    /** El aviso de una mala calificación, para la campana de los administradores. Se apaga cuando la ven. */
    private static function avisar(Calificacion $calificacion, Package $paquete): void
    {
        try {
            $administradores = User::query()->where('activo', true)->get()
                ->filter(fn (User $u): bool => Permisos::puede(Permisos::VER_REPORTES, $u))
                ->values();

            if ($administradores->isEmpty()) {
                return;
            }

            $nombre = trim((string) (preg_split('/\s+/u', trim((string) $paquete->destinatario_nombre))[0] ?? ''));

            AvisosPanel::publicar(
                $administradores,
                'Calificación de ' . $calificacion->estrellas . ' ' . ($calificacion->estrellas === 1 ? 'estrella' : 'estrellas'),
                ($nombre !== '' ? $nombre . ' (' . $paquete->codigo . ')' : $paquete->codigo)
                    . ($calificacion->comentario ? ': «' . Str::limit($calificacion->comentario, 140) . '»' : ' no dejó comentario.'),
                'heroicon-o-star',
                'danger',
                CalificacionResource::getUrl('index'),
                ['tipo' => self::AVISO, 'calificacion' => $calificacion->id],
            );
        } catch (Throwable $e) {
            report($e);
        }
    }
}
