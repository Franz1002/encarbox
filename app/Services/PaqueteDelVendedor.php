<?php

namespace App\Services;

use App\Models\Package;
use App\Models\Vendedor;
use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;
use App\Support\Domicilio;
use App\Support\Telefono;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Un paquete visto por su vendedora (22 de diciembre, a pedido de Franz: que le sea más fácil hacer el seguimiento). Al
 * tocarlo en su página se abre su camino con fechas y lo que puede hacer: recordarle a su cliente, compartir el
 * seguimiento o consultarnos por él.
 *
 * Lo que eligió Franz: «Recordarle a mi cliente» abre el WhatsApp de la vendedora en el chat de su cliente, solo mientras
 * el paquete lo espera en la oficina (2A). El celular no se escribe en la página, pero va en ese enlace: por eso está
 * solo en el detalle de esos paquetes y no en la lista. Y se le dice si a su cliente le llegó nuestro aviso (3A), no si lo
 * leyó. Sin montos, como toda su página.
 */
final class PaqueteDelVendedor
{
    /**
     * Cuánto se espera un aviso antes de decir que no llegó: con un recibo de 100 paquetes, la cola del hosting los manda
     * de a poco.
     */
    public const MINUTOS_PARA_AVISAR = 60;

    /** Los avisos que no le llegaron: ella tiene que avisarle. */
    private const SIN_AVISO = ['no_llego', 'baja'];

    /** El de ese número, solo si es suyo. De cualquier fecha: también uno que ya no está en la lista. */
    public static function buscar(Vendedor $vendedor, string $codigo): ?Package
    {
        $codigo = SeguimientoPaquete::codigo($codigo);

        return $codigo !== null
            ? $vendedor->paquetes()->with(['sucursal:id,nombre', 'sucursalOrigen:id,nombre'])->where('codigo', $codigo)->first()
            : null;
    }

    /** Lo más que se escribe en el buscador, y cuántos resultados se muestran. */
    public const LARGO_BUSQUEDA = 60;

    public const MAXIMO_BUSQUEDA = 50;

    /**
     * Busca en todos sus paquetes, de cualquier mes (22 de diciembre, a pedido de Franz: antes, solo en los recientes o en
     * un mes elegido). Por el nombre, el número, el celular de su cliente o qué es, sin importar mayúsculas, acentos ni
     * guiones; con varias palabras, los que tienen todas («ana zapatillas»). El celular se busca con 4 cifras o más, y no
     * se muestra.
     *
     * Se compara aquí y no en la base: así es igual en las dos (la de las pruebas distingue los acentos), y son solo los
     * suyos.
     *
     * @return array{paquetes: Collection<int, Package>, total: int}|null null si es muy corto para buscar
     */
    public static function buscarEnTodo(Vendedor $vendedor, string $texto): ?array
    {
        $texto = mb_substr(trim($texto), 0, self::LARGO_BUSQUEDA);
        // Un celular escrito con espacios o con el código («700 00 001», «+591 70000001») es un solo número
        $palabras = preg_match('/^[\d\s+()-]+$/', $texto) === 1 ? [$texto] : (preg_split('/\s+/u', $texto) ?: []);
        $palabras = array_values(array_filter(array_map(self::compacto(...), $palabras), fn (string $p): bool => $p !== ''));

        if (strlen(implode('', $palabras)) < 2) {
            return null;
        }

        $ids = $vendedor->paquetes()
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->toBase()
            ->get(['id', 'codigo', 'destinatario_nombre', 'destinatario_telefono', 'descripcion'])
            ->filter(function (object $p) use ($palabras): bool {
                $donde = self::compacto($p->destinatario_nombre) . '|' . self::compacto($p->codigo) . '|' . self::compacto($p->descripcion);
                $celular = self::compacto($p->destinatario_telefono);

                foreach ($palabras as $palabra) {
                    if (! str_contains($donde, $palabra) && ! (preg_match('/^\d{4,}$/', $palabra) === 1 && str_contains($celular, $palabra))) {
                        return false;
                    }
                }

                return true;
            })
            ->pluck('id');

        return [
            'paquetes' => $vendedor->paquetes()
                ->whereKey($ids->take(self::MAXIMO_BUSQUEDA)->all())
                ->with('sucursal:id,nombre')
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get(),
            'total' => $ids->count(),
        ];
    }

    /** En minúsculas, sin acentos y solo letras y números, como el buscador de la página (public/js/vendedor-pagina.js). */
    private static function compacto(?string $texto): string
    {
        return (string) preg_replace('/[^a-z0-9]+/', '', Str::lower(Str::ascii((string) $texto)));
    }

    /** Lo que filtra la página mientras el sistema busca: el nombre y el número. Sin el celular, que no va en la lista. */
    public static function textoDeLaLista(Package $p): string
    {
        return Str::lower(Str::ascii($p->destinatario_nombre . ' ' . $p->codigo));
    }

    /** En qué filtro de «Mis paquetes» va. Lo que pasó el plazo de custodia («otro»), solo en «Todos» y «Por atender». */
    public static function filtro(Package $p): string
    {
        return match (true) {
            $p->estado === 'pendiente' => $p->domicilio ? 'domicilio' : 'oficina',
            $p->estado === 'entregado' => 'entregado',
            $p->estado === 'devuelto' => 'devuelto',
            $p->enCamino() => 'camino',
            EnvioAOtroLugar::enviado($p) => 'enviado',
            default => 'otro',
        };
    }

    /**
     * Cómo le fue al aviso de cada uno de esos paquetes: «llego», «enviado» (salió, y su celular todavía no lo recibe),
     * «esperando» (recién se registró), «no_llego» o «baja» (pidió no recibir avisos). Los que no llevan aviso no están.
     *
     * @return array<int, array{estado: string, cuando: ?CarbonInterface}>
     */
    public static function avisos(Collection $paquetes): array
    {
        $paquetes = $paquetes->reject(fn (Package $p): bool => $p->enCamino() || (bool) $p->devolucion_vendedora);

        if ($paquetes->isEmpty()) {
            return [];
        }

        // El último de cada uno: si el del PDF falló y salió el de solo texto, le llegó
        $ultimos = WhatsappMensaje::query()
            ->whereIn('package_id', $paquetes->pluck('id')->all())
            ->where('direccion', 'saliente')
            ->whereIn('plantilla', AvisoDestinatario::plantillas())
            ->orderBy('id')
            ->get(['id', 'package_id', 'estado', 'created_at'])
            ->keyBy('package_id');
        $bajas = WhatsappBaja::query()
            ->whereIn('telefono', $paquetes->map(fn (Package $p): string => (string) Telefono::paraWhatsapp($p->destinatario_telefono))->unique()->all())
            ->pluck('telefono')
            ->flip();

        return $paquetes
            ->mapWithKeys(function (Package $p) use ($ultimos, $bajas): array {
                $ultimo = $ultimos->get($p->getKey());

                // El de cuando esperaba en otra sucursal decía otra dirección: no cuenta (App\Jobs\EnviarAvisoWhatsapp)
                if ($ultimo !== null && $p->llego_at !== null && $ultimo->created_at->lt($p->llego_at)) {
                    $ultimo = null;
                }

                $pedido = $p->aviso_pedido_at !== null ? Carbon::parse($p->aviso_pedido_at) : null;
                $estado = match (true) {
                    $ultimo !== null && $ultimo->estado !== 'failed' => in_array($ultimo->estado, ['delivered', 'read'], true) ? 'llego' : 'enviado',
                    // La oficina ya le escribió o lo llamó (AvisoDestinatario::cerrarAviso)
                    $p->aviso_cerrado_at !== null => null,
                    $bajas->has((string) Telefono::paraWhatsapp($p->destinatario_telefono)) => 'baja',
                    $ultimo !== null => 'no_llego',
                    $pedido === null => null,
                    default => $pedido->lt(now()->subMinutes(self::MINUTOS_PARA_AVISAR)) ? 'no_llego' : 'esperando',
                };

                return [$p->getKey() => $estado !== null ? ['estado' => $estado, 'cuando' => $ultimo?->created_at] : null];
            })
            ->filter()
            ->all();
    }

    /** ¿Espera en la oficina a que su cliente venga? Lo que va a domicilio lo coordinamos nosotros. */
    public static function esperaASuCliente(Package $p): bool
    {
        return $p->estado === 'pendiente' && (! $p->domicilio || $p->domicilio_estado === 'no_estaba');
    }

    /** Su cliente no se enteró: nuestro aviso no le llegó y el paquete lo está esperando. */
    public static function faltaAvisarle(Package $p, ?array $aviso): bool
    {
        return self::esperaASuCliente($p) && in_array($aviso['estado'] ?? null, self::SIN_AVISO, true);
    }

    /** «Por atender»: los que piden algo de ella (el mismo ámbar de su estado) o cuyo cliente no se enteró. */
    public static function porAtender(Package $p, ?array $aviso): bool
    {
        return in_array($p->estado, ['pendiente', 'abandonado'], true)
            && (EnlaceVendedor::estado($p)[2] === 'aviso' || self::faltaAvisarle($p, $aviso));
    }

    /**
     * Su camino, en orden: qué pasó, cuándo y en qué está («hecho», «ahora», «aviso», que pide algo, o «falta»).
     *
     * @return array<int, array{titulo: string, detalle: ?string, estado: string}>
     */
    public static function pasos(Package $p): array
    {
        $paso = fn (string $titulo, ?string $detalle, string $estado = 'hecho'): array => compact('titulo', 'detalle', 'estado');
        $origen = trim((string) $p->sucursalOrigen?->nombre);
        $pasos = [$paso('Lo recibimos' . ($origen !== '' ? " en {$origen}" : ''), self::cuando($p->created_at))];

        if ($p->llego_at !== null) {
            $pasos[] = $paso('Llegó a nuestra oficina de ' . $p->sucursal?->nombre, self::cuando($p->llego_at));
        }

        $aviso = self::avisos(collect([$p]))[$p->getKey()] ?? null;
        $espera = $p->estado === 'pendiente';

        if ($aviso !== null) {
            $cuando = $aviso['cuando'] !== null ? self::cuando($aviso['cuando']) : null;
            $pasos[] = match ($aviso['estado']) {
                'llego' => $paso('Le avisamos a su cliente', $cuando),
                'enviado' => $paso('Le enviamos el aviso a su cliente', $cuando . '. Su celular todavía no lo recibe.'),
                'esperando' => $paso('Le estamos avisando a su cliente', null, 'ahora'),
                'baja' => $paso('Su cliente no recibe nuestros avisos', 'Pidió no recibir mensajes de este WhatsApp.' . ($espera ? ' Avísele usted.' : ''), $espera ? 'aviso' : 'hecho'),
                default => $paso('No le llegó nuestro aviso', $espera ? 'Avísele usted y, si su celular está mal, escríbanos para corregirlo.' : null, $espera ? 'aviso' : 'hecho'),
            };
        }

        if ($p->domicilio && $p->domicilio_pagado_at !== null) {
            $pasos[] = $paso('Pidió la entrega a domicilio', 'Confirmada el ' . self::cuando(Carbon::parse($p->domicilio_pagado_at)));
        }

        // Si después se le volvió a llevar, o lo recogió en la oficina
        if ($p->domicilio_no_estaba_at !== null && ! ($espera && $p->domicilio_estado === 'no_estaba')) {
            $pasos[] = $paso('Fuimos a entregarlo y no estaba', self::cuando($p->domicilio_no_estaba_at));
        }

        [$titulo, $detalle, $tono] = EnlaceVendedor::estado($p);
        $terminado = in_array($p->estado, ['entregado', 'devuelto', 'enviado'], true);
        $pasos[] = $paso($titulo, $detalle, match (true) {
            $terminado => 'hecho',
            $tono === 'aviso' => 'aviso',
            default => 'ahora',
        });

        if (! $terminado && $p->estado !== 'abandonado') {
            $pasos[] = $paso('Entregado', null, 'falta');
        }

        return $pasos;
    }

    /**
     * «Recordarle a mi cliente»: el WhatsApp de ella, en el chat de su cliente y con el mensaje escrito. Null si no lo
     * espera en la oficina o su celular no sirve.
     */
    public static function recordarle(Vendedor $vendedor, Package $p): ?string
    {
        $numero = self::esperaASuCliente($p) ? Telefono::paraWhatsapp($p->destinatario_telefono) : null;

        return $numero !== null ? 'https://wa.me/' . $numero . '?text=' . rawurlencode(self::mensajeParaSuCliente($vendedor, $p)) : null;
    }

    /** Lo que ella le escribe a su cliente, de «usted», con la dirección de la oficina donde está. */
    public static function mensajeParaSuCliente(Vendedor $vendedor, Package $p): string
    {
        return Sucursales::conDatosDe($p->sucursal_id !== null ? (int) $p->sucursal_id : null, fn (): string => 'Hola, ' . trim((string) $p->destinatario_nombre) . '. '
            . 'Le escribe ' . trim((string) $vendedor->nombre) . '. Su paquete lo espera en la oficina de Encarbox: '
            . config('encarbox.sitio.direccion') . ".\n\n"
            . 'Su número de paquete es ' . $p->codigo . '. Con ese número y su celular puede recogerlo ' . PaquetesSinRecoger::horario() . ".\n\n"
            . 'Puede ver cómo va aquí: ' . SeguimientoPaquete::enlace($p));
    }

    /** «Compartir seguimiento»: lo que se manda, a quien ella elija. Null si el paquete ya terminó. */
    public static function paraCompartir(Vendedor $vendedor, Package $p): ?string
    {
        return in_array($p->estado, ['pendiente', Package::EN_CAMINO], true)
            ? 'Hola. Puede ver cómo va su paquete de ' . trim((string) $vendedor->nombre) . ' en Encarbox aquí: ' . SeguimientoPaquete::enlace($p)
                . "\nSu número es {$p->codigo}. La página le pide los últimos 4 dígitos de su celular."
            : null;
    }

    /** «Consultar por este paquete»: el WhatsApp de la oficina, con el número ya escrito. */
    public static function consultarnos(Vendedor $vendedor, Package $p): string
    {
        return 'https://wa.me/' . config('encarbox.sitio.whatsapp') . '?text='
            . rawurlencode('Hola, soy ' . trim((string) $vendedor->nombre) . ". Consulto por el paquete {$p->codigo}, de " . trim((string) $p->destinatario_nombre) . '.');
    }

    /** «22 de diciembre, 10:30» (con el año si no es el de ahora). */
    private static function cuando(CarbonInterface $fecha): string
    {
        return Domicilio::fechaLegible($fecha) . ($fecha->year !== now()->year ? ' de ' . $fecha->year : '') . ', ' . $fecha->format('H:i');
    }
}
