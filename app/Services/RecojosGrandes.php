<?php

namespace App\Services;

use App\Filament\Resources\PackageResource;
use App\Jobs\EnviarComprobanteRemitente;
use App\Models\Package;
use App\Models\RecojoGrande;
use App\Models\User;
use App\Models\Vendedor;
use App\Services\Avisos\AvisosVendedor;
use App\Support\Telefono;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Recojo grande (5 de diciembre, a pedido de Franz): un vendedor trae muchos paquetes (100) y registrarlos en un solo
 * formulario es largo y arriesgado. Lo que eligió Franz, en una pantalla aparte (Paquetes → Recojo grande):
 *
 * - se anota quién los trae y cuántos dice que son;
 * - se registran por tandas de 1, 5 o 10 con el formulario de siempre (casillero, tarifa, cámara…), con un contador
 *   «35 de 100»; cada tanda imprime solo sus talones y avisa a sus destinatarios, como un registro normal;
 * - todos van en un mismo recibo (lo pone el primer paquete);
 * - al terminar sale el comprobante del remitente, impreso y, si se elige, por WhatsApp, con todos sus paquetes.
 *   Recién entonces queda anotado como vendedor y le llega «Recibimos sus paquetes».
 */
class RecojosGrandes
{
    /** Los tamaños de tanda que se ofrecen. */
    public const TANDAS = [1, 5, 10];

    /** Lo más que se puede anunciar (y lo más grande de una tanda que llega por la dirección). */
    public const MAXIMO = 500;

    public static function abrir(string $nombre, string $telefono, int $anunciados, User $quien): RecojoGrande
    {
        $nombre = trim($nombre);
        $telefono = Telefono::normalizar($telefono);

        if ($nombre === '' || $telefono === null) {
            throw new InvalidArgumentException('Escribe el nombre y el celular de quien los trae.');
        }

        if ($anunciados < 1 || $anunciados > self::MAXIMO) {
            throw new InvalidArgumentException('Escribe cuántos paquetes trae, de 1 a ' . self::MAXIMO . '.');
        }

        return RecojoGrande::create([
            'remitente_nombre' => $nombre,
            'remitente_telefono' => $telefono,
            'anunciados' => $anunciados,
            'creado_por' => $quien->getKey(),
        ]);
    }

    /** Los recojos que siguen abiertos, el más viejo primero. */
    public static function abiertos(): Collection
    {
        return RecojoGrande::where('estado', 'abierto')->orderBy('id')->get();
    }

    /** Los paquetes que ya se registraron en el recojo. */
    public static function paquetes(RecojoGrande $recojo): Collection
    {
        return filled($recojo->lote)
            ? Package::where('lote', $recojo->lote)->orderBy('id')->get()
            : collect();
    }

    public static function registrados(RecojoGrande $recojo): int
    {
        return filled($recojo->lote) ? Package::where('lote', $recojo->lote)->count() : 0;
    }

    public static function bultos(RecojoGrande $recojo): int
    {
        return filled($recojo->lote) ? (int) Package::where('lote', $recojo->lote)->sum('bultos') : 0;
    }

    /** «35 de 100», o «102 de 100» si trajo más de lo que dijo. */
    public static function cuenta(RecojoGrande $recojo): string
    {
        return self::registrados($recojo) . ' de ' . $recojo->anunciados;
    }

    /**
     * El recibo de una tanda que se está guardando: bloquea la fila del recojo hasta el final de la transacción (si
     * dos personas registran tandas a la vez, la segunda espera y usa el mismo recibo). Null si el recojo todavía no
     * tiene paquetes: el primero de la tanda pone el suyo, con `ponerRecibo`. Llamar dentro de una transacción.
     */
    public static function reciboParaTanda(int $recojoId): ?string
    {
        $recojo = RecojoGrande::whereKey($recojoId)->lockForUpdate()->first();

        if ($recojo === null || ! $recojo->abierto()) {
            throw new InvalidArgumentException('Ese recojo ya se terminó. Vuelve a «Recojo grande».');
        }

        return $recojo->lote;
    }

    public static function ponerRecibo(int $recojoId, string $lote): void
    {
        RecojoGrande::whereKey($recojoId)->whereNull('lote')->update(['lote' => $lote]);
    }

    /**
     * Terminar: el comprobante del remitente con todos sus paquetes (impreso y, si se pide, por WhatsApp), el remitente
     * anotado como vendedor y «Recibimos sus paquetes». Revisa y cambia en una sola consulta: si dos tocan a la vez,
     * sale una sola vez. Devuelve false si ya estaba terminado.
     */
    public static function terminar(RecojoGrande $recojo, User $quien, bool $imprimir, bool $porWhatsapp): bool
    {
        if (self::registrados($recojo) === 0) {
            throw new InvalidArgumentException('Todavía no hay paquetes: si no va, usa «Cancelar».');
        }

        $porWhatsapp = $porWhatsapp && PackageResource::comprobantePorWhatsappDisponible();

        $cambiado = RecojoGrande::whereKey($recojo->getKey())->where('estado', 'abierto')->update([
            'estado' => 'terminado',
            'terminado_por' => $quien->getKey(),
            'terminado_at' => now(),
            'comprobante_whatsapp' => $porWhatsapp,
        ]);
        $recojo->refresh();

        if ($cambiado === 0) {
            return false;
        }

        $primero = Package::where('lote', $recojo->lote)->orderBy('id')->first();

        // Nada de esto frena el cierre: el recojo ya quedó terminado y sus paquetes guardados
        if ($imprimir && config('encarbox.imprimir_al_registrar')) {
            try {
                TicketTermico::imprimir(TicketTermico::paquetesDelRecibo($primero), conTalones: false, conRecibo: true);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        try {
            Vendedor::delPaquete($primero);
        } catch (\Throwable $e) {
            report($e);
        }

        AvisosVendedor::alRegistrar($primero);

        if ($porWhatsapp && filled($primero->remitente_telefono)) {
            ComprobanteRemitente::pedir($primero);
            EnviarComprobanteRemitente::dispatch($primero->id);
        }

        return true;
    }

    /** Cancelar un recojo sin paquetes (se anotó por error o no vino). Con paquetes, se termina. */
    public static function cancelar(RecojoGrande $recojo): void
    {
        DB::transaction(function () use ($recojo): void {
            $fila = RecojoGrande::whereKey($recojo->getKey())->lockForUpdate()->first();

            if ($fila === null || ! $fila->abierto()) {
                return;
            }

            if (filled($fila->lote) && Package::where('lote', $fila->lote)->exists()) {
                throw new InvalidArgumentException('Ya tiene paquetes registrados: termínalo para darle su comprobante.');
            }

            $fila->forceFill(['estado' => 'cancelado'])->save();
        });

        $recojo->refresh();
    }
}
