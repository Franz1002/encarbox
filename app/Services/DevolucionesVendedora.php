<?php

namespace App\Services;

use App\Models\Package;
use App\Models\User;
use App\Support\Domicilio;
use App\Support\Telefono;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Devoluciones a la vendedora (5 de diciembre, a pedido de Franz): un cliente deja en la oficina un producto (no todo su
 * paquete) para devolvérselo a su vendedora. Se registra como un paquete más, con «Es una devolución» en Registrar:
 *
 * - quien lo deja va de remitente y la vendedora de destinataria (se busca entre los vendedores al escribir);
 * - no cuesta nada (tarifa Bs 0) y no sale ninguna plantilla de WhatsApp: ni el aviso a la vendedora ni el comprobante
 *   por WhatsApp al que lo deja. Se imprimen el talón y el comprobante, como siempre;
 * - espera en el lugar DEVOLUCIONES, fuera del mueble y del reparto automático de los casilleros;
 * - «Avisar a la vendedora», en Paquetes, abre el WhatsApp de la oficina con un mensaje corto que se puede cambiar antes
 *   de enviarlo (gratis: es wa.me), y «Ya le avisé» lo anota;
 * - la vendedora lo retira como cualquier paquete, con su número y su celular, sin pagar nada.
 *
 * No cuentan para los 7 días sin recoger ni para el plazo de custodia: el aviso es este.
 */
class DevolucionesVendedora
{
    /** El lugar donde esperan, en el talón y en el paquete. Cabe en las 12 letras de un otro lugar. */
    public const LUGAR = 'DEVOLUCIONES';

    /** Lo más largo que puede ser el mensaje que se escribe a mano. */
    public const LARGO_MAXIMO = 600;

    /** Las devoluciones que esperan en la oficina y todavía nadie le avisó a su vendedora. */
    public static function porAvisar(Builder $consulta): Builder
    {
        return $consulta->where('devolucion_vendedora', true)
            ->where('estado', 'pendiente')
            ->whereNull('devolucion_avisada_at');
    }

    public static function cuantasPorAvisar(): int
    {
        return self::porAvisar(Package::query())->count();
    }

    /** ¿Hay que avisarle a la vendedora? Una devolución que espera y nadie anotó el aviso. */
    public static function falta(Package $paquete): bool
    {
        return $paquete->devolucion_vendedora && $paquete->estado === 'pendiente' && $paquete->devolucion_avisada_at === null;
    }

    /**
     * El mensaje que viene escrito, de «usted» y corto: «Hola, Stiven Store. Le escribimos de Encarbox: su clienta
     * María Fernández nos dejó «Blusa talla M» para devolvérsela. Puede recogerla en nuestra oficina con el número
     * ENB-K3A7UV y su celular. ¡Gracias!». Con varios del mismo recibo, uno solo con todos.
     */
    public static function mensaje(Package $paquete): string
    {
        $delRecibo = filled($paquete->lote)
            ? Package::where('lote', $paquete->lote)->where('devolucion_vendedora', true)->where('estado', 'pendiente')->orderBy('id')->get()
            : collect([$paquete]);

        if ($delRecibo->isEmpty()) {
            $delRecibo = collect([$paquete]);
        }

        $quien = trim((string) $paquete->remitente_nombre);
        $cliente = $quien !== '' ? 'su cliente ' . $quien : 'un cliente suyo';
        $cosas = $delRecibo->map(fn (Package $p): string => '«' . Str::limit(trim((string) $p->descripcion), 60) . '»')->all();
        $codigos = $delRecibo->pluck('codigo')->all();
        $varios = count($codigos) > 1;

        return 'Hola, ' . trim((string) $paquete->destinatario_nombre) . '. Le escribimos de Encarbox: ' . $cliente
            . ' nos dejó ' . self::juntar($cosas) . ' para devolvérse' . ($varios ? 'los' : 'lo') . '. '
            . 'Puede recoger' . ($varios ? 'los' : 'lo') . ' en nuestra oficina ' . PaquetesSinRecoger::horario()
            . ', con ' . ($varios ? 'los números ' . self::juntar($codigos) : 'el número ' . $codigos[0]) . ' y su celular. ¡Gracias!';
    }

    /** El enlace que abre el WhatsApp de la oficina con el texto escrito. Null sin un celular que sirva. */
    public static function enlace(Package $paquete, ?string $texto = null): ?string
    {
        $numero = Telefono::paraWhatsapp($paquete->destinatario_telefono);

        return $numero !== null ? 'https://wa.me/' . $numero . '?text=' . rawurlencode($texto ?? self::mensaje($paquete)) : null;
    }

    /**
     * «Ya le avisé»: anota quién y cuándo, en la devolución y en las demás del mismo recibo que siguen esperando (el
     * mensaje las nombra a todas). Revisa y anota en una sola consulta: si dos tocan a la vez, queda la primera.
     */
    public static function anotarAviso(Package $paquete, User $quien): bool
    {
        $consulta = self::porAvisar(Package::query());

        if (filled($paquete->lote)) {
            $consulta->where('lote', $paquete->lote);
        } else {
            $consulta->whereKey($paquete->getKey());
        }

        $anotadas = $consulta->update(['devolucion_avisada_at' => now(), 'devolucion_avisada_por' => $quien->getKey()]);
        $paquete->refresh();

        return $anotadas > 0;
    }

    /** «Le avisó Ana el 5 de diciembre a las 14:52», o null si todavía no. */
    public static function avisado(Package $paquete): ?string
    {
        if ($paquete->devolucion_avisada_at === null) {
            return null;
        }

        $cuando = Carbon::parse($paquete->devolucion_avisada_at);
        $quien = \App\Models\User::find($paquete->devolucion_avisada_por)?->name;

        return ($quien ? "Le avisó {$quien}" : 'Se le avisó') . ' el ' . Domicilio::fechaLegible($cuando) . ' a las ' . $cuando->format('H:i');
    }

    /** «a», «a y b», «a, b y c». */
    private static function juntar(array $partes): string
    {
        $partes = array_values($partes);

        if (count($partes) <= 1) {
            return (string) ($partes[0] ?? '');
        }

        $ultima = array_pop($partes);

        return implode(', ', $partes) . ' y ' . $ultima;
    }
}
