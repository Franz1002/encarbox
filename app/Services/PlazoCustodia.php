<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\Package;
use App\Models\User;
use App\Models\Vendedor;
use App\Support\Domicilio;
use App\Support\NombreYApellido;
use App\Support\Telefono;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * El plazo de custodia (27 de noviembre, a pedido de Franz). El sitio promete «Guardamos cada paquete hasta 30 días.
 * Si se cumple el plazo y no logramos entregarlo, avisamos al remitente. Si en los 15 días siguientes nadie lo retira,
 * el paquete se considera abandonado» (config/encarbox.php: sitio.plazo_custodia_dias y plazo_abandono_dias).
 *
 * Lo que eligió Franz, con las opciones recomendadas:
 * - Un solo mensaje por vendedor con todos sus paquetes de "Retiro en oficina" que cumplieron 30 días, desde el WhatsApp
 *   de la oficina (wa.me, gratis, como «Escribirle» de los 7 días: App\Services\PaquetesSinRecoger). «Ya le escribí»
 *   los anota a todos (aviso_vendedor_at, aviso_vendedor_por).
 * - Se ofrece en Paquetes → Retiro en oficina (en la fila de cada paquete) y en Vendedores (con cuántos falta avisar).
 * - 15 días después del aviso, el paquete dice «Se puede dar por abandonado desde el …» y el administrador tiene «Dar
 *   por abandonado», con un «¿Seguro?» y en la bitácora. Nada pasa solo.
 */
final class PlazoCustodia
{
    /** Los días de custodia: a los cuántos se le avisa al remitente. */
    public static function dias(): int
    {
        return max(1, (int) config('encarbox.sitio.plazo_custodia_dias', 30));
    }

    /** Los días después del aviso para darlo por abandonado. */
    public static function diasAbandono(): int
    {
        return max(1, (int) config('encarbox.sitio.plazo_abandono_dias', 15));
    }

    /**
     * Lo registrado antes de este momento ya cumplió el plazo. Días del calendario, como la columna "Días" de la
     * lista y los 7 días: lo registrado el 27 de octubre, a la hora que sea, cumple 30 días el 26 de noviembre.
     */
    public static function limite(): Carbon
    {
        return now()->startOfDay()->subDays(self::dias() - 1);
    }

    /** Deja en la consulta los paquetes de "Retiro en oficina" que cumplieron el plazo, avisados o no. */
    public static function filtrar(Builder $consulta): Builder
    {
        return $consulta
            ->where('estado', 'pendiente')
            ->where('domicilio', false)
            // Una devolución a la vendedora tiene su propio aviso (App\Services\DevolucionesVendedora)
            ->where('devolucion_vendedora', false)
            // Como el almacenaje: también lo que esperó en otra sucursal antes de que lo mandaran (Package::almacenajeDesde)
            ->almacenajeDesdeAntesDe(self::limite());
    }

    /** Los que cumplieron el plazo y todavía no se le avisaron al remitente. */
    public static function porAvisar(Builder $consulta): Builder
    {
        return self::filtrar($consulta)->whereNull('aviso_vendedor_at');
    }

    /** ¿Cumplió el plazo esperando en la oficina? */
    public static function cumplio(Package $paquete): bool
    {
        return $paquete->estado === 'pendiente'
            && ! $paquete->domicilio
            && ! $paquete->devolucion_vendedora
            && $paquete->diasAlmacenaje() >= self::dias();
    }

    /** ¿Falta avisarle al remitente? */
    public static function faltaAvisar(Package $paquete): bool
    {
        return self::cumplio($paquete) && $paquete->aviso_vendedor_at === null;
    }

    /**
     * Los paquetes de ese remitente (por su celular, como se encuentran los de un vendedor) que falta avisarle, los
     * más viejos primero.
     *
     * @return Collection<int, Package>
     */
    public static function delRemitente(?string $telefono): Collection
    {
        $telefono = Telefono::normalizar($telefono) ?? trim((string) $telefono);

        if ($telefono === '') {
            return collect();
        }

        return self::porAvisar(Package::query())
            ->where('remitente_telefono', $telefono)
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
    }

    /** A cuántos vendedores falta avisarles (para el número del menú de Vendedores). */
    public static function vendedoresPorAvisar(): int
    {
        return (int) self::porAvisar(Package::query())->distinct()->count('remitente_telefono');
    }

    /**
     * El mensaje para el remitente, de "usted", con todos sus paquetes que cumplieron el plazo:
     * "Hola, Tienda Sol. Le escribimos de Encarbox. Estos paquetes que nos dejó cumplieron 30 días en nuestra oficina y
     * sus destinatarios todavía no los recogieron:
     * • María Fernández · ENB-K3A7UV · desde el 27 de octubre
     * Según nuestras condiciones, si en los próximos 15 días nadie los retira, se consideran abandonados. ¿Qué prefiere:
     * recogerlos usted, que se los llevemos a su cliente o que volvamos a contactarlo? Puede verlos en su enlace: … ¡Gracias!"
     * Un solo paquete va en singular. El enlace de su página va si ya es un vendedor anotado.
     *
     * @param  Collection<int, Package>  $paquetes
     */
    public static function mensaje(Collection $paquetes, ?Vendedor $vendedor = null): string
    {
        $primero = $paquetes->first();
        $nombre = trim((string) ($vendedor?->nombre ?? $primero?->remitente_nombre ?? ''));
        $uno = $paquetes->count() === 1;
        $dias = self::dias();

        $lineas = $paquetes->map(fn (Package $p): string => '• ' . NombreYApellido::de((string) $p->destinatario_nombre)
            . ' · ' . $p->codigo . ' · desde el ' . self::fecha($p->almacenajeDesde()))->implode("\n");

        return 'Hola' . ($nombre !== '' && $nombre !== 'Sin nombre' ? ", {$nombre}" : '') . '. Le escribimos de Encarbox. '
            . ($uno
                ? "Este paquete que nos dejó cumplió {$dias} días en nuestra oficina y su destinatario todavía no lo recogió:"
                : "Estos paquetes que nos dejó cumplieron {$dias} días en nuestra oficina y sus destinatarios todavía no los recogieron:")
            . "\n" . $lineas . "\n"
            . 'Según nuestras condiciones, si en los próximos ' . self::diasAbandono() . ' días nadie '
            . ($uno ? 'lo retira, se considera abandonado' : 'los retira, se consideran abandonados') . '. '
            . '¿Qué prefiere: ' . ($uno ? 'recogerlo usted, que se lo llevemos' : 'recogerlos usted, que se los llevemos')
            . ' a su cliente o que volvamos a contactarlo?'
            . ($vendedor !== null ? ' Puede ' . ($uno ? 'verlo' : 'verlos') . ' en su enlace: ' . $vendedor->url() : '')
            . ' ¡Gracias!';
    }

    /** El WhatsApp de la oficina con el mensaje ya escrito, al celular del remitente. Null si su celular no sirve. */
    public static function enlace(?string $telefono, string $mensaje): ?string
    {
        $numero = Telefono::paraWhatsapp($telefono);

        return $numero !== null ? 'https://wa.me/' . $numero . '?text=' . rawurlencode($mensaje) : null;
    }

    /**
     * "Ya le escribí": anota el aviso en esos paquetes, los que todavía no lo tenían y siguen esperando. Revisa y anota
     * en una sola consulta: si dos personas tocan a la vez, cada paquete queda anotado una sola vez. Devuelve cuántos
     * anotó.
     *
     * @param  array<int, int>  $ids
     */
    public static function anotar(array $ids, User $quien): int
    {
        if ($ids === []) {
            return 0;
        }

        return self::porAvisar(Package::query())
            ->whereKey($ids)
            ->update(['aviso_vendedor_at' => now(), 'aviso_vendedor_por' => $quien->getKey()]);
    }

    /** "Se le avisó al remitente el 26 de noviembre" (con la hora: "… a las 14:52"). Null si todavía no. */
    public static function avisado(Package $paquete, bool $conHora = false): ?string
    {
        if ($paquete->aviso_vendedor_at === null) {
            return null;
        }

        $cuando = Carbon::parse($paquete->aviso_vendedor_at);

        return 'Se le avisó al remitente el ' . self::fecha($cuando) . ($conHora ? ' a las ' . $cuando->format('H:i') : '');
    }

    /** Desde cuándo se puede dar por abandonado: 15 días después del aviso. Null sin aviso. */
    public static function abandonableDesde(Package $paquete): ?Carbon
    {
        return $paquete->aviso_vendedor_at !== null
            ? Carbon::parse($paquete->aviso_vendedor_at)->startOfDay()->addDays(self::diasAbandono())
            : null;
    }

    /** ¿Ya se puede dar por abandonado? Sigue esperando en la oficina y pasaron los 15 días del aviso. */
    public static function puedeAbandonarse(Package $paquete): bool
    {
        $desde = self::abandonableDesde($paquete);

        return $desde !== null
            && $paquete->estado === 'pendiente'
            && ! $paquete->domicilio
            && now()->gte($desde);
    }

    /** "Se puede dar por abandonado desde el 11 de diciembre" (o "Ya se puede…"). Null sin aviso o si ya no espera. */
    public static function textoAbandono(Package $paquete): ?string
    {
        $desde = self::abandonableDesde($paquete);

        if ($desde === null || $paquete->estado !== 'pendiente' || $paquete->domicilio) {
            return null;
        }

        return $desde->lte(today())
            ? 'Ya se puede dar por abandonado'
            : 'Se puede dar por abandonado desde el ' . self::fecha($desde);
    }

    /**
     * «Dar por abandonado» (solo el administrador): el paquete deja de esperar, libera su casillero y queda en la
     * bitácora. Revisa y cambia en una sola consulta: solo si sigue esperando y ya pasaron los 15 días del aviso. Si
     * otra persona lo entregó mientras tanto, no cambia nada y devuelve false.
     */
    public static function darPorAbandonado(Package $paquete, User $quien): bool
    {
        if (! self::puedeAbandonarse($paquete)) {
            return false;
        }

        $cambiados = Package::query()
            ->whereKey($paquete->getKey())
            ->where('estado', 'pendiente')
            ->where('domicilio', false)
            ->whereNotNull('aviso_vendedor_at')
            ->update(['estado' => 'abandonado', 'abandonado_at' => now(), 'abandonado_por' => $quien->getKey()]);

        if ($cambiados === 0) {
            return false;
        }

        Bitacora::anotar('paquetes', 'Dio por abandonado el paquete ' . $paquete->codigo, $paquete, [
            Bitacora::dato('Destinatario', $paquete->destinatario_nombre),
            Bitacora::dato('Remitente', trim($paquete->remitente_nombre . ' · ' . Telefono::corto($paquete->remitente_telefono), ' ·')),
            Bitacora::dato('Recibido', self::fecha($paquete->almacenajeDesde())),
            Bitacora::dato('Aviso al remitente', self::fecha(Carbon::parse($paquete->aviso_vendedor_at))),
            Bitacora::dato('Casillero', $paquete->ubicacion),
        ]);

        $paquete->refresh();

        return true;
    }

    /** "27 de octubre", y con el año cuando no es el de ahora. */
    public static function fecha(CarbonInterface $fecha): string
    {
        return Domicilio::fechaLegible($fecha) . ($fecha->isCurrentYear() ? '' : ' de ' . $fecha->year);
    }
}
