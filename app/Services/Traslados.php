<?php

namespace App\Services;

use App\Jobs\EnviarAvisoWhatsapp;
use App\Models\Bitacora;
use App\Models\Package;
use App\Models\User;
use App\Services\Avisos\AvisosVendedor;
use App\Support\Permisos;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * El traslado entre oficinas (V4, paso 6, 21 de diciembre, a pedido de Franz): un paquete que se deja en Cochabamba para
 * recogerlo en Quillacollo, o al revés.
 *
 * Lo que eligió: al registrar, cada paquete dice «¿Dónde lo recoge?» (1A); sin hoja de traslado, queda «En camino» al
 * registrarlo (2B); si paga el remitente, se elige a qué caja entra la plata (3); y la vendedora lee «En camino a
 * Quillacollo» en su página (4A).
 *
 * El paquete ya es de la oficina donde se recoge (sucursal_id), con un casillero de ahí reservado e impreso en su talón;
 * de dónde salió queda en sucursal_origen_id. Mientras viaja (estado «en_camino») no se entrega, no se cobra y no se avisa:
 * casi todo el sistema mira lo «pendiente». Al recibirlo pasa a pendiente, el almacenaje empieza a contar (llego_at) y
 * recién ahí sale el aviso al destinatario.
 *
 * Desde el 22 de diciembre también se manda uno que ya espera en la oficina (mandar): su almacenaje no vuelve a empezar.
 */
final class Traslados
{
    /**
     * Las otras sucursales a las que puede ir un paquete que se deja en $origen: las que están atendiendo.
     *
     * @return array<int, string> id => nombre
     */
    public static function destinos(?int $origen): array
    {
        return array_diff_key(Sucursales::activas(), [(int) $origen => true]);
    }

    /** Adónde viaja, si de verdad es otra sucursal que atiende; null si se queda en $origen (o si lo pedido no sirve). */
    public static function destino(mixed $pedido, ?int $origen): ?int
    {
        return is_numeric($pedido) && array_key_exists((int) $pedido, self::destinos($origen)) ? (int) $pedido : null;
    }

    /** ¿Se muestra la pantalla? Con más de una sucursal, o si algo quedó en camino al apagar una. */
    public static function hay(): bool
    {
        return Sucursales::hayVarias() || Package::query()->where('estado', Package::EN_CAMINO)->exists();
    }

    /** Lo que viene en camino a la oficina que se mira (el general en «Todas», a cualquiera). */
    public static function porLlegar(): Builder
    {
        $oficina = Sucursales::filtro();

        return Package::query()
            ->where('estado', Package::EN_CAMINO)
            ->when($oficina !== null, fn (Builder $q) => $q->where('sucursal_id', $oficina))
            ->orderBy('id');
    }

    /** Lo que la oficina que se mira mandó a otra y todavía no llegó. Mirando «Todas», nada: ya está en lo de arriba. */
    public static function enviados(): Builder
    {
        return Package::query()
            ->where('estado', Package::EN_CAMINO)
            ->where('sucursal_origen_id', Sucursales::filtro())
            ->orderBy('id');
    }

    /** ¿Esta persona lo recibe? Quien registra, en la oficina adonde va (el general en «Todas», cualquiera). */
    public static function puedeRecibir(Package $paquete): bool
    {
        return $paquete->enCamino() && Permisos::puede(Permisos::REGISTRAR)
            && in_array(Sucursales::filtro(), [null, (int) $paquete->sucursal_id], true);
    }

    /** ¿Esta persona puede dejarlo donde se registró? Quien registra, en la oficina de donde salió. */
    public static function puedeQuedarse(Package $paquete): bool
    {
        return $paquete->enCamino() && $paquete->sucursal_origen_id !== null && Permisos::puede(Permisos::REGISTRAR)
            && in_array(Sucursales::filtro(), [null, (int) $paquete->sucursal_origen_id], true);
    }

    /**
     * ¿Esta persona puede mandarlo a otra sucursal? Quien registra, uno que espera en su oficina y tiene adónde ir. No uno a
     * domicilio (primero se le quita), ni uno al que hay que devolverle un domicilio: esa plata está en la caja de aquí. Ni
     * una devolución a la vendedora.
     */
    public static function puedeMandar(Package $paquete): bool
    {
        return $paquete->estado === 'pendiente' && ! $paquete->domicilio && ! $paquete->devolucion_vendedora
            && Permisos::puede(Permisos::REGISTRAR)
            && in_array(Sucursales::filtro(), [null, (int) $paquete->sucursal_id], true)
            && self::destinos((int) $paquete->sucursal_id) !== []
            && DevolucionDomicilio::pendiente($paquete) === null;
    }

    /**
     * El cliente prefiere recogerlo en otra sucursal y ya esperaba aquí: queda en camino, con un casillero de allá
     * reservado. El almacenaje sigue desde antes y lo cobra la otra oficina (lo eligió Franz); al recibirlo le llega otra
     * vez el aviso, con la dirección de allá, y los 7 días de «Escribirle» empiezan de nuevo. Devuelve el casillero de allá.
     */
    public static function mandar(Package $paquete, int $destino, User $quien): ?string
    {
        $paquete->refresh();
        $origen = (int) $paquete->sucursal_id;

        if (! self::puedeMandar($paquete)) {
            throw new InvalidArgumentException('Este paquete ya no espera en la oficina, o pasó a domicilio.');
        }

        if (self::destino($destino, $origen) === null) {
            throw new InvalidArgumentException('Elige una sucursal de la lista.');
        }

        $antes = $paquete->ubicacion;

        $casillero = Casilleros::enFilaDe([$origen, $destino], function () use ($paquete, $origen, $destino): ?string {
            $casillero = Sucursales::conOficina($destino, fn (): ?string => Casilleros::armados() ? Casilleros::sugerirPara($paquete) : null);

            // Revisa y cambia en una sola consulta: si justo lo entregaron o pidió domicilio, no se manda
            $cambiados = Sucursales::conOficina($origen, fn (): int => Package::query()->whereKey($paquete->getKey())
                ->where('estado', 'pendiente')
                ->where('domicilio', false)
                ->where('sucursal_id', $origen)
                ->update([
                    'estado' => Package::EN_CAMINO,
                    'sucursal_id' => $destino,
                    'sucursal_origen_id' => $origen,
                    'ubicacion' => $casillero,
                    'almacenaje_desde' => $paquete->almacenajeDesde(),
                    'salio_at' => now(),
                    'llego_at' => null,
                    'recibido_por' => null,
                    // Si había tocado «Quiero domicilio» sin terminar, se pide de nuevo desde allá
                    'domicilio_estado' => null,
                    'recordatorio_at' => null,
                    'recordatorio_por' => null,
                ]));

            if ($cambiados === 0) {
                throw new InvalidArgumentException('Este paquete ya no espera en la oficina, o pasó a domicilio.');
            }

            return $casillero;
        });

        $paquete->refresh();

        Bitacora::anotar('paquetes', 'Mandó el paquete ' . $paquete->codigo . ' a ' . Sucursales::nombreDe($destino), $paquete, [
            Bitacora::cambio('Dónde se recoge', Sucursales::nombreDe($origen), Sucursales::nombreDe($destino)),
            Bitacora::cambio('Casillero', $antes, $casillero),
        ]);

        return $casillero;
    }

    /**
     * Llegaron: esperan en su casillero, el almacenaje empieza a contar y sale el aviso a cada destinatario. Cada uno se
     * revisa y se cambia en una sola consulta: si dos personas lo reciben a la vez, cuenta y avisa una sola vez. Los que
     * esta persona no puede recibir se dejan como están.
     *
     * @param  array<int, int|string>  $ids
     * @return Collection<int, Package> los que se recibieron
     */
    public static function recibir(array $ids, User $quien): Collection
    {
        $recibidos = self::porLlegar()->whereKey(array_map('intval', $ids))->with('sucursalOrigen:id,nombre')->get()
            ->filter(fn (Package $p): bool => self::puedeRecibir($p) && Package::query()
                ->whereKey($p->getKey())
                ->where('estado', Package::EN_CAMINO)
                ->update(['estado' => 'pendiente', 'llego_at' => now(), 'recibido_por' => $quien->getKey()]) === 1)
            ->each(fn (Package $p) => $p->refresh())
            ->values();

        if ($recibidos->isEmpty()) {
            return $recibidos;
        }

        Bitacora::anotar('paquetes', $recibidos->count() === 1
            ? 'Recibió el paquete ' . $recibidos->first()->codigo . ' de otra sucursal'
            : 'Recibió ' . $recibidos->count() . ' paquetes de otra sucursal', $recibidos->count() === 1 ? $recibidos->first() : null, [
                Bitacora::dato('Salieron de', $recibidos->map(fn (Package $p): ?string => $p->sucursalOrigen?->nombre)->filter()->unique()->implode(', ')),
                Bitacora::dato('Paquetes', $recibidos->pluck('codigo')->implode(', ')),
            ]);

        $recibidos->each(fn (Package $p) => self::avisar($p));
        // Y a quien los dejó, en el celular, si activó los avisos de su página
        AvisosVendedor::alLlegar($recibidos);

        return $recibidos;
    }

    /**
     * Al final se queda donde se registró (se marcó por error, o el cliente cambió de idea antes de que saliera): vuelve a
     * ser de esa oficina, con un casillero de ahí, y sale el aviso como al registrar. El almacenaje cuenta desde el
     * registro. Devuelve el casillero nuevo, para guardarlo y corregir su talón (null sin el mueble armado). Uno que ya
     * esperaba aquí cuando lo mandaron (mandar) ya tuvo su aviso, y no se le manda otro.
     */
    public static function quedarse(Package $paquete, User $quien): ?string
    {
        if (! self::puedeQuedarse($paquete)) {
            throw new InvalidArgumentException('Este paquete ya no está en camino.');
        }

        $origen = (int) $paquete->sucursal_origen_id;
        $iba = Sucursales::nombreDe((int) $paquete->sucursal_id);
        $yaEsperaba = $paquete->salio_at !== null;

        $casillero = Casilleros::enFilaDe([$origen], fn (): ?string => Sucursales::conOficina($origen, function () use ($paquete, $origen): ?string {
            $casillero = Casilleros::armados() ? Casilleros::sugerirPara($paquete) : null;

            $cambiados = Package::query()->whereKey($paquete->getKey())->where('estado', Package::EN_CAMINO)->update([
                'estado' => 'pendiente',
                'sucursal_id' => $origen,
                'sucursal_origen_id' => null,
                'salio_at' => null,
                'ubicacion' => $casillero ?? $paquete->ubicacion,
            ]);

            if ($cambiados === 0) {
                throw new InvalidArgumentException('Este paquete ya no está en camino.');
            }

            return $casillero;
        }));

        $antes = $paquete->ubicacion;
        $paquete->refresh();

        Bitacora::anotar('paquetes', 'El paquete ' . $paquete->codigo . ' ya no viaja: se queda en ' . Sucursales::nombreDe($origen), $paquete, [
            Bitacora::cambio('Dónde se recoge', $iba, Sucursales::nombreDe($origen)),
            Bitacora::cambio('Casillero', $antes, $paquete->ubicacion),
        ]);

        if (! $yaEsperaba) {
            self::avisar($paquete);
        }

        return $casillero;
    }

    /** El aviso al destinatario, por la cola, como al registrar (EnviarAvisoWhatsapp vuelve a mirar que siga esperando). */
    private static function avisar(Package $paquete): void
    {
        if (! config('encarbox.whatsapp_api_enabled') || blank($paquete->destinatario_telefono)) {
            return;
        }

        AvisoDestinatario::pedir($paquete);
        EnviarAvisoWhatsapp::dispatch($paquete->getKey());
    }

    /** «En camino a Quillacollo», para el personal, la vendedora y el cliente. */
    public static function enCaminoA(Package $paquete): string
    {
        $nombre = trim((string) $paquete->sucursal?->nombre);

        return $nombre !== '' ? 'En camino a ' . $nombre : 'En camino a nuestra oficina';
    }
}
