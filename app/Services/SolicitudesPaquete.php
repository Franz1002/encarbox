<?php

namespace App\Services;

use App\Filament\Pages\Casilleros;
use App\Models\Bitacora;
use App\Models\Package;
use App\Models\SolicitudPaquete;
use App\Models\User;
use App\Models\Vendedor;
use App\Services\Avisos\AvisosPanel;
use App\Services\Avisos\AvisosVendedor;
use App\Support\Permisos;
use App\Support\Telefono;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Lo que una vendedora le pide a la oficina sobre un paquete suyo, desde su página (22 de diciembre, la cuarta de las
 * mejoras que eligió Franz): «El celular está mal» y «Quiero que me lo devuelvan». Llega a la campana de quienes atienden y
 * a la fila del paquete, y la oficina responde.
 *
 * **Nada cambia hasta que la oficina lo confirma**: con el celular se entrega el paquete, y quien consiga el enlace de una
 * vendedora podría pedir que se cambie por el suyo. Lo que eligió Franz: con una devolución pedida, Entregar avisa pero
 * deja entregar (1A), y responden administradores y caja (2A). Aceptar una devolución le dice que puede pasar por él; se le
 * devuelve con «Devolver al remitente», como siempre.
 */
final class SolicitudesPaquete
{
    public const AVISO = 'solicitud_paquete';

    public const LARGO = 160;

    /** Días que la vendedora sigue viendo la respuesta. */
    private const DIAS_RESPUESTA = 7;

    // ── La vendedora ─────────────────────────────────────────────────────────────────────────────────────

    /** ¿Puede pedir que se corrija el celular? Mientras el paquete no se entregó. */
    public static function puedePedirCelular(Package $p): bool
    {
        return in_array($p->estado, ['pendiente', Package::EN_CAMINO], true) && ! $p->devolucion_vendedora;
    }

    /** ¿Puede pedir que se lo devuelvan? Mientras espera en la oficina; uno que va a domicilio ya lo pagó su cliente. */
    public static function puedePedirDevolucion(Package $p): bool
    {
        return PaqueteDelVendedor::esperaASuCliente($p) && ! $p->devolucion_vendedora;
    }

    /**
     * Pide algo. Si ya había pedido lo mismo y nadie lo atendió, vale lo nuevo.
     *
     * @throws InvalidArgumentException con lo que le falta, de «usted»
     */
    public static function pedir(Vendedor $vendedor, Package $p, string $tipo, ?string $celular = null, ?string $nota = null): SolicitudPaquete
    {
        $nota = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $nota)), 0, self::LARGO);
        $telefono = null;

        if ($tipo === SolicitudPaquete::CELULAR) {
            if (! self::puedePedirCelular($p)) {
                throw new InvalidArgumentException('Este paquete ya no espera: escríbanos por WhatsApp.');
            }

            $telefono = Telefono::normalizar(trim((string) $celular));

            if ($telefono === null) {
                throw new InvalidArgumentException('El celular no es válido: en Bolivia, 8 dígitos (71234567); de otro país, con su código (+54…).');
            }

            if ($telefono === Telefono::normalizar($p->destinatario_telefono)) {
                throw new InvalidArgumentException('Ese es el celular que ya tenemos anotado.');
            }
        } elseif ($tipo !== SolicitudPaquete::DEVOLVER || ! self::puedePedirDevolucion($p)) {
            throw new InvalidArgumentException('Este paquete ya no se puede devolver desde aquí: escríbanos por WhatsApp.');
        }

        $solicitud = DB::transaction(function () use ($vendedor, $p, $tipo, $telefono, $nota): SolicitudPaquete {
            // De a una: con dos toques seguidos no quedan dos
            Package::withoutGlobalScope(Package::FILTRO_SUCURSAL)->whereKey($p->getKey())->lockForUpdate()->first(['id']);

            return SolicitudPaquete::query()->updateOrCreate(
                ['package_id' => $p->getKey(), 'tipo' => $tipo, 'estado' => 'pendiente'],
                ['vendedor_id' => $vendedor->getKey(), 'celular' => $telefono, 'nota' => $nota !== '' ? $nota : null],
            );
        });

        $p->unsetRelation('solicitudes');

        if ($solicitud->wasRecentlyCreated || $solicitud->wasChanged()) {
            self::avisarALaOficina($vendedor, $p, $solicitud);
        }

        return $solicitud;
    }

    /** Ya no lo quiere: lo que nadie atendió, o una devolución aceptada que todavía no pasó a recoger. */
    public static function cancelar(Vendedor $vendedor, Package $p, string $tipo): bool
    {
        $abierta = self::abierta($p, $tipo) ?? ($tipo === SolicitudPaquete::DEVOLVER ? self::devolucionAceptada($p) : null);

        if ($abierta === null || (int) $abierta->vendedor_id !== (int) $vendedor->getKey()) {
            return false;
        }

        $hecho = SolicitudPaquete::query()->whereKey($abierta->getKey())->where('estado', $abierta->estado)->update(['estado' => 'cancelada', 'updated_at' => now()]) > 0;
        $p->unsetRelation('solicitudes');

        if ($hecho) {
            self::quitarAviso($abierta);
        }

        return $hecho;
    }

    /**
     * Cómo va lo que pidió, para su página: «pendiente», «aceptada» o «rechazada» (unos días), o null si no hay nada que
     * decirle.
     */
    public static function comoVa(Package $p, string $tipo): ?SolicitudPaquete
    {
        if (($abierta = self::abierta($p, $tipo)) !== null) {
            return $abierta;
        }

        $ultima = $p->solicitudes->where('tipo', $tipo)->last();

        return match (true) {
            $ultima === null, ! in_array($p->estado, ['pendiente', Package::EN_CAMINO], true) => null,
            $ultima->estado === 'aceptada' && $tipo === SolicitudPaquete::DEVOLVER => $ultima,
            in_array($ultima->estado, ['aceptada', 'rechazada'], true) && $ultima->atendida_at?->gte(now()->subDays(self::DIAS_RESPUESTA)) => $ultima,
            default => null,
        };
    }

    // ── La oficina ───────────────────────────────────────────────────────────────────────────────────────

    /** Administradores y caja (2A), los que ya registran, corrigen y devuelven. */
    public static function puedeAtender(?User $quien = null): bool
    {
        return Permisos::puede(Permisos::REGISTRAR, $quien);
    }

    /** Lo que pidió y nadie atendió todavía. Si mientras tanto se corrigió con «Editar», o ya se entregó, no queda nada. */
    public static function abierta(Package $p, string $tipo): ?SolicitudPaquete
    {
        $solicitud = $p->solicitudes->where('tipo', $tipo)->where('estado', 'pendiente')->last();

        return $solicitud !== null && match ($tipo) {
            SolicitudPaquete::CELULAR => self::puedePedirCelular($p) && Telefono::normalizar($p->destinatario_telefono) !== $solicitud->celular,
            default => $p->estado === 'pendiente',
        } ? $solicitud : null;
    }

    /** Se le dijo que sí y todavía no pasó por él. */
    public static function devolucionAceptada(Package $p): ?SolicitudPaquete
    {
        $ultima = $p->solicitudes->where('tipo', SolicitudPaquete::DEVOLVER)->last();

        return $p->estado === 'pendiente' && $ultima?->estado === 'aceptada' ? $ultima : null;
    }

    /** ¿Pidió que se lo devuelvan? Para avisarlo antes de entregarlo (1A). */
    public static function pideDevolucion(Package $p): bool
    {
        return self::abierta($p, SolicitudPaquete::DEVOLVER) !== null || self::devolucionAceptada($p) !== null;
    }

    /** Los paquetes con algo sin responder, para el filtro de la lista. */
    public static function filtrar(Builder $paquetes): Builder
    {
        return $paquetes->whereIn('estado', ['pendiente', Package::EN_CAMINO])
            ->whereHas('solicitudes', fn (Builder $q) => $q->where('solicitudes_paquete.estado', 'pendiente')
                ->where(fn (Builder $q) => $q->where('tipo', SolicitudPaquete::DEVOLVER)->orWhereColumn('celular', '!=', 'packages.destinatario_telefono')));
    }

    /**
     * Le responde. Con «sí», el celular se cambia aquí mismo; una devolución queda aceptada hasta que pase por él. Falso si
     * otra persona ya le respondió, la canceló o el paquete ya no espera.
     *
     * @throws InvalidArgumentException si dice que no sin decir por qué
     */
    public static function responder(SolicitudPaquete $solicitud, User $quien, bool $si, ?string $respuesta = null): bool
    {
        abort_unless(self::puedeAtender($quien), 403);
        $respuesta = mb_substr(trim((string) $respuesta), 0, self::LARGO);

        if (! $si && mb_strlen($respuesta) < 3) {
            throw new InvalidArgumentException('Escríbele por qué no.');
        }

        $hecho = DB::transaction(function () use ($solicitud, $quien, $si, $respuesta): bool {
            $paquete = Package::withoutGlobalScope(Package::FILTRO_SUCURSAL)->whereKey($solicitud->package_id)->lockForUpdate()->first();

            if ($paquete === null || self::abierta($paquete, $solicitud->tipo)?->is($solicitud) !== true) {
                return false;
            }

            $solicitud->update([
                'estado' => $si ? 'aceptada' : 'rechazada',
                'respuesta' => $respuesta !== '' ? $respuesta : null,
                'atendida_por' => $quien->getKey(),
                'atendida_at' => now(),
            ]);

            if ($si && $solicitud->tipo === SolicitudPaquete::CELULAR) {
                $paquete->update(['destinatario_telefono' => $solicitud->celular]);
                // Con el de antes y el de ahora, como al editarlo
                BitacoraPaquetes::editado($paquete);
            }

            Bitacora::anotar('paquetes', ($si ? 'Aceptó' : 'Rechazó') . ' lo que pidió la vendedora: ' . $paquete->codigo, $paquete, array_values(array_filter([
                Bitacora::dato('Pidió', $solicitud->tipo === SolicitudPaquete::CELULAR ? 'Corregir el celular del destinatario' : 'Que se lo devuelvan'),
                $respuesta !== '' ? Bitacora::dato('Se le respondió', $respuesta) : null,
            ])));

            return true;
        });

        if ($hecho) {
            AvisosVendedor::alResponder($solicitud);
        }

        return $hecho;
    }

    // ── La campana ───────────────────────────────────────────────────────────────────────────────────────

    /** Qué pide, en corto, para la fila del paquete. */
    public static function enLaFila(Package $p): array
    {
        return array_values(array_filter([
            self::abierta($p, SolicitudPaquete::CELULAR) !== null ? 'La vendedora dice que el celular está mal' : null,
            self::abierta($p, SolicitudPaquete::DEVOLVER) !== null ? 'La vendedora pide que se lo devuelvan' : null,
            self::devolucionAceptada($p) !== null ? 'Se le devuelve a la vendedora: va a pasar por él' : null,
        ]));
    }

    /** ¿El aviso de la campana todavía espera a alguien? (AvisosPanel::apagarResueltos) */
    public static function sigueValiendo(array $aviso): bool
    {
        $solicitud = SolicitudPaquete::query()->find((int) ($aviso['solicitud'] ?? 0));

        return $solicitud?->paquete !== null && self::abierta($solicitud->paquete, $solicitud->tipo)?->is($solicitud) === true;
    }

    private static function avisarALaOficina(Vendedor $vendedor, Package $p, SolicitudPaquete $solicitud): void
    {
        try {
            // El de antes, si nadie lo vio: vale lo nuevo
            self::quitarAviso($solicitud);

            $quien = Casilleros::nombreCorto((string) $p->destinatario_nombre) . " ({$p->codigo})";
            $celular = $solicitud->tipo === SolicitudPaquete::CELULAR;

            AvisosPanel::publicar(
                // Los de la sucursal donde está, y los de todas
                Permisos::quienesPueden(Permisos::REGISTRAR)
                    ->where(fn (Builder $q) => $q->whereNull('sucursal_id')->when($p->sucursal_id !== null, fn (Builder $q) => $q->orWhere('sucursal_id', $p->sucursal_id)))
                    ->get(),
                trim((string) $vendedor->nombre) . ($celular ? ': un celular está mal' : ' pide un paquete de vuelta'),
                ($celular ? "El de {$quien}. Míralo y corrígelo en Paquetes." : "El de {$quien}. Respóndele en Paquetes.")
                    . ($solicitud->nota !== null ? " «{$solicitud->nota}»" : ''),
                $celular ? 'heroicon-o-device-phone-mobile' : 'heroicon-o-arrow-uturn-left',
                'warning',
                route('filament.admin.resources.packages.index', ['tableSearch' => $p->codigo], false),
                ['tipo' => self::AVISO, 'solicitud' => (int) $solicitud->getKey()],
            );
        } catch (Throwable $e) {
            // El aviso es un extra: lo que pidió ya quedó guardado y se ve en la fila del paquete
            report($e);
        }
    }

    private static function quitarAviso(SolicitudPaquete $solicitud): void
    {
        try {
            AvisosPanel::borrar(AvisosPanel::sinVerDe(self::AVISO)
                ->filter(fn ($n): bool => (int) (AvisosPanel::aviso($n)['solicitud'] ?? 0) === (int) $solicitud->getKey()));
        } catch (Throwable $e) {
            report($e);
        }
    }
}
