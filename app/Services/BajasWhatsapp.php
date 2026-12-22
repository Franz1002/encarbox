<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;
use App\Support\Permisos;
use App\Support\Telefono;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Quienes tocaron «No deseo avisos» (whatsapp_bajas) y cómo se les quita (22 de diciembre, a pedido de Franz: a una
 * clienta le llegó otro paquete y no había cómo mandarle su código). El cliente sigue mandando: si lo vuelve a tocar,
 * vuelve a la lista. Se quita de a uno, con el motivo, y queda en la bitácora.
 */
final class BajasWhatsapp
{
    /** Los dos casos en que Franz lo quita. */
    public const MOTIVOS = [
        'otro_paquete' => 'Tiene otro paquete',
        'por_error' => 'Lo marcó por error',
    ];

    /** Administradores, como lo pidió Franz: es para él. */
    public static function puede(): bool
    {
        return Permisos::esAdmin();
    }

    /** Los paquetes que ese cliente tiene esperando en la oficina. @return Collection<int, Package> */
    public static function esperando(WhatsappBaja $baja): Collection
    {
        return self::enOficina()->whereIn('destinatario_telefono', self::escrito($baja->telefono))->orderBy('id')->get();
    }

    /**
     * De esos, a los que no les llegó el aviso, que es lo que trae el código. A uno que ya lo recibió no se le repite:
     * cada aviso tiene costo.
     *
     * @return Collection<int, Package>
     */
    public static function sinAviso(WhatsappBaja $baja): Collection
    {
        return self::esperando($baja)->reject(fn (Package $p): bool => WhatsappMensaje::query()
            ->where('package_id', $p->getKey())
            ->where('direccion', 'saliente')
            ->whereIn('plantilla', AvisoDestinatario::plantillas())
            ->where('estado', '!=', 'failed')
            // El de cuando esperaba en otra sucursal no cuenta (App\Jobs\EnviarAvisoWhatsapp)
            ->when($p->llego_at !== null, fn ($q) => $q->where('created_at', '>=', $p->llego_at))
            ->exists())->values();
    }

    /** Los números de la lista que tienen un paquete esperando: van primero. @return array<int, string> */
    public static function conPaquete(): array
    {
        $telefonos = WhatsappBaja::query()->pluck('telefono');

        return self::enOficina()
            ->whereIn('destinatario_telefono', $telefonos->flatMap(fn (string $t): array => self::escrito($t))->all())
            ->pluck('destinatario_telefono')
            ->map(fn (string $t): string => (string) Telefono::paraWhatsapp($t))
            ->unique()
            ->values()
            ->all();
    }

    /** Le vuelven a llegar los avisos. Falso si otra persona ya lo había quitado. */
    public static function quitar(WhatsappBaja $baja, string $motivo): bool
    {
        abort_unless(self::puede(), 403);

        if (! array_key_exists($motivo, self::MOTIVOS)) {
            throw new InvalidArgumentException('Elige el motivo.');
        }

        if (WhatsappBaja::query()->whereKey($baja->getKey())->delete() === 0) {
            return false;
        }

        Bitacora::anotar('paquetes', 'Quitó el «No deseo avisos» de un cliente', null, [
            Bitacora::dato('Celular', Telefono::corto('+' . $baja->telefono)),
            Bitacora::dato('Lo había pedido', $baja->created_at?->format('d/m/Y')),
            Bitacora::dato('Motivo', self::MOTIVOS[$motivo]),
        ]);

        return true;
    }

    /** Lo que espera en la oficina: el general, de todas las sucursales; el de una, solo lo suyo (el filtro de Package). */
    private static function enOficina(): Builder
    {
        return Package::query()
            ->when(Permisos::esAdminGeneral(), fn (Builder $q) => $q->withoutGlobalScope(Package::FILTRO_SUCURSAL))
            ->where('estado', 'pendiente');
    }

    /** Cómo puede estar escrito ese número en un paquete: con «+», sin él o, uno viejo, solo los 8 dígitos. */
    private static function escrito(string $telefono): array
    {
        return array_values(array_unique(['+' . $telefono, $telefono, preg_replace('/^591(\d{8})$/', '$1', $telefono)]));
    }
}
