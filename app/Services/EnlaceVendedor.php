<?php

namespace App\Services;

use App\Models\Package;
use App\Models\User;
use App\Models\Vendedor;
use App\Support\Domicilio;
use App\Support\Telefono;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * El enlace privado de cada vendedor (parte 5 del plan; lo aprobó Franz el 18 de noviembre): encarbox.org/v/…,
 * fijo, sin cuenta. Ahí ve sus paquetes de los últimos 30 días con el número, el nombre del destinatario, el
 * estado y la fecha. Sin montos ni celulares. Se lo envía el personal desde el WhatsApp de la oficina, a mano
 * (gratis), y va como QR en su comprobante impreso y en el PDF.
 */
final class EnlaceVendedor
{
    /** Cuántos días hacia atrás muestra la página. */
    public const DIAS = 30;

    /** Como mucho, cuántos paquetes: un vendedor con más, ve los más nuevos. */
    public const MAXIMO = 200;

    /** Desde cuántos días en la oficina se le sugiere al vendedor que se lo recuerde a su cliente. */
    public const DIAS_PARA_RECORDAR = 7;

    /**
     * Sus paquetes de los últimos 30 días, los más nuevos primero, y además los que todavía esperan aunque sean más
     * viejos (desde el 27 de noviembre): justo cuando cumplen el plazo de custodia es cuando más le importan.
     */
    public static function paquetes(Vendedor $vendedor): Collection
    {
        return $vendedor->paquetes()
            ->where(fn ($q) => $q->where('created_at', '>=', now()->subDays(self::DIAS)->startOfDay())
                ->orWhereIn('estado', ['pendiente', Package::EN_CAMINO]))
            ->with('sucursal:id,nombre')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAXIMO)
            ->get();
    }

    /** El mensaje ya escrito de «Pedir mi enlace»: con «enlace», para que el sistema lo reconozca (pidioSuEnlace). */
    public const MENSAJE_PEDIR = 'Hola, quiero el enlace de mi página de vendedor.';

    /** Cada cuántos minutos, como mucho, el sistema le vuelve a mandar su enlace al mismo número. */
    public const MINUTOS_ENTRE_ENVIOS = 10;

    /**
     * «Pedir mi enlace» (21 de diciembre, a pedido de Franz: cuando una vendedora lo perdía, había que mandárselo a mano).
     * Lo pide escribiendo al WhatsApp del sistema desde su celular: si el que escribe es una vendedora registrada y su
     * mensaje habla del enlace («enlace» o «link»), el sistema le contesta solo con él (ProcesadorWebhook). WhatsApp ya
     * prueba que escribe desde ese celular, así que nadie pide el enlace de otra; y como escribió ella, es gratis. Quien
     * no es vendedora recibe lo de siempre: la respuesta automática y su mensaje en la campana.
     */
    public static function pidioSuEnlace(string $telefono, ?string $texto): ?Vendedor
    {
        $texto = Str::lower(Str::ascii((string) $texto));

        if (! preg_match('/\b(enlace|link)/', $texto)) {
            return null;
        }

        $numero = Telefono::normalizar('+' . ltrim($telefono, '+'));

        return $numero !== null ? Vendedor::query()->where('telefono', $numero)->first() : null;
    }

    /** Lo que le contesta el sistema, con su enlace en el botón «Abrir mi página» (o escrito, si el botón no sale). */
    public static function mensajeAlPedirlo(Vendedor $vendedor, bool $conBoton = true): string
    {
        return 'Hola, ' . $vendedor->nombre . '. Esta es su página de Encarbox, donde ve cómo van los paquetes que nos deja'
            . ($conBoton ? '. Ábrala con el botón de abajo.' : ': ' . $vendedor->url())
            . "\n\nEs solo para usted: por favor, no la comparta.";
    }

    /** «Pedir mi enlace»: el WhatsApp del sistema con el mensaje ya escrito. */
    public static function urlPedirEnlace(): string
    {
        return 'https://wa.me/' . config('encarbox.sitio.whatsapp_sistema') . '?text=' . rawurlencode(self::MENSAJE_PEDIR);
    }

    /** Como mucho, cuántos paquetes de un mes anterior: uno con más ve los más nuevos de ese mes. */
    public const MAXIMO_MES = 500;

    /** Hasta cuántos meses hacia atrás ofrece «Ver meses anteriores». */
    public const MESES_ATRAS = 36;

    /**
     * Los meses que puede elegir en «Ver meses anteriores» (21 de diciembre, a pedido de Franz: pasados los 30 días, sus
     * entregados desaparecían y ya no podía seguirlos). Desde el mes de su primer paquete hasta este, los más nuevos
     * primero, como mucho MESES_ATRAS. Sin paquetes, ninguno.
     *
     * @return array<string, string> '2026-10' => 'octubre' (con el año cuando no es el de ahora: 'diciembre de 2025')
     */
    public static function meses(Vendedor $vendedor): array
    {
        $primero = $vendedor->paquetes()->min('created_at');

        if ($primero === null) {
            return [];
        }

        $desde = Carbon::parse($primero)->startOfMonth();
        $mes = now()->startOfMonth();
        $meses = [];

        while ($mes->greaterThanOrEqualTo($desde) && count($meses) < self::MESES_ATRAS) {
            $meses[$mes->format('Y-m')] = ResumenDelMes::nombreMes($mes);
            $mes = $mes->copy()->subMonth();
        }

        return $meses;
    }

    /**
     * El mes que eligió, si es uno de los que se ofrecen ('2026-10'); cualquier otra cosa en la dirección no elige nada
     * y la página muestra lo de siempre.
     */
    public static function mesElegido(Vendedor $vendedor, mixed $valor): ?Carbon
    {
        if (! is_string($valor) || ! preg_match('/^\d{4}-\d{2}$/', $valor) || ! array_key_exists($valor, self::meses($vendedor))) {
            return null;
        }

        return Carbon::createFromFormat('Y-m-d', $valor . '-01')->startOfDay();
    }

    /** Lo que nos dejó en ese mes (por el día en que lo recibimos), en cualquier estado, los más nuevos primero. */
    public static function paquetesDelMes(Vendedor $vendedor, CarbonInterface $mes): Collection
    {
        return $vendedor->paquetes()
            ->where('created_at', '>=', $mes->copy()->startOfMonth())
            ->where('created_at', '<', $mes->copy()->startOfMonth()->addMonth())
            ->with('sucursal:id,nombre')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::MAXIMO_MES)
            ->get();
    }

    /**
     * Cómo va un paquete, en palabras para el vendedor (de "usted"): estado, detalle y tono (oficina, camino,
     * entregado o aviso: el color en la página). No dice montos.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public static function estado(Package $p): array
    {
        if ($p->estado === 'entregado') {
            $cuando = $p->fecha_entrega !== null ? ', el ' . self::cuando($p->fecha_entrega) : '';

            return ['Entregado', ($p->domicilio ? 'A domicilio' : 'En la oficina') . $cuando . '.', 'entregado'];
        }

        if ($p->estado === 'abandonado') {
            return ['Pasó el plazo de custodia', 'Escríbanos para ver qué hacer con él.', 'aviso'];
        }

        // Su cliente canceló y se lo devolvimos (App\Services\DevolucionRemitente). El motivo no: lo sabe él
        if ($p->estado === 'devuelto') {
            $cuando = $p->devuelto_at !== null ? 'El ' . self::cuando($p->devuelto_at) . '.' : 'Ya lo tiene usted.';

            return ['Se lo devolvimos', $cuando, 'entregado'];
        }

        // Se despachó por flota a otro lugar (App\Services\EnvioAOtroLugar)
        if (EnvioAOtroLugar::enviado($p)) {
            return [EnvioAOtroLugar::etiqueta($p), EnvioAOtroLugar::resumen($p), 'entregado'];
        }

        // Viaja a la sucursal donde se recoge (App\Services\Traslados; Franz eligió 4A)
        if ($p->enCamino()) {
            return [Traslados::enCaminoA($p), 'Le avisaremos a su cliente cuando llegue.', 'camino'];
        }

        if ($p->domicilio) {
            return match ($p->domicilio_estado) {
                'en_ruta' => ['En camino', 'Lo está llevando nuestro repartidor.', 'camino'],
                'programado' => ['Entrega a domicilio', $p->domicilio_fecha !== null
                    ? 'Ya está pagada, para el ' . self::fecha(Carbon::parse($p->domicilio_fecha)) . '.'
                    : 'Ya está pagada.', 'camino'],
                'no_estaba' => ['No encontramos al destinatario', 'Volvió a nuestra oficina.', 'aviso'],
                // Pidiendo la ubicación, por cobrar, esperando el pago: lo coordinamos con el destinatario
                default => ['Coordinando la entrega a domicilio', 'Lo estamos coordinando con el destinatario.', 'oficina'],
            };
        }

        $dias = $p->diasAlmacenaje();
        // En cuál, si viajó: el vendedor lo dejó en otra
        $enLaOficina = 'En la oficina' . ($p->llego_at !== null && filled($p->sucursal?->nombre) ? ' de ' . $p->sucursal->nombre : '');

        // Cumplió el plazo de custodia y ya se le avisó (App\Services\PlazoCustodia): hasta cuándo se lo guardamos
        if ($p->aviso_vendedor_at !== null && ($hasta = PlazoCustodia::abandonableDesde($p)) !== null) {
            return ['Cumplió el plazo de custodia', "Lleva {$dias} días. Si nadie lo recoge hasta el "
                . self::fecha($hasta->copy()->subDay()) . ', se considera abandonado.', 'aviso'];
        }

        return $dias >= self::DIAS_PARA_RECORDAR
            ? [$enLaOficina, "Lleva {$dias} días: puede recordarle a su cliente que lo recoja.", 'aviso']
            : [$enLaOficina, 'Esperando que lo recojan.', 'oficina'];
    }

    /**
     * Lo de arriba de la página: cuántos esperan en la oficina, cuántos van a domicilio y cuántos se entregaron.
     *
     * @return array{oficina: int, domicilio: int, entregados: int, camino: int}
     */
    public static function resumen(Collection $paquetes): array
    {
        $pendientes = $paquetes->where('estado', 'pendiente');

        return [
            'oficina' => $pendientes->filter(fn (Package $p): bool => ! $p->domicilio)->count(),
            'domicilio' => $pendientes->filter(fn (Package $p): bool => (bool) $p->domicilio)->count(),
            'entregados' => $paquetes->where('estado', 'entregado')->count(),
            // Los que viajan a otra sucursal
            'camino' => $paquetes->where('estado', Package::EN_CAMINO)->count(),
        ];
    }

    /** Hasta cuántas letras entran debajo del ícono, en la pantalla de inicio de un celular. */
    public const LETRAS_ICONO = 12;

    /**
     * El nombre de su página instalada como una app (27 de noviembre, lo eligió Franz): el suyo, como lo tenemos anotado.
     * Debajo del ícono, corto, palabra por palabra hasta donde entra: «Tienda Sol» queda entero y «María Fernández»
     * queda «María». Si la primera palabra sola no entra, va entera y Android la corta con puntos. En la ventana de
     * instalar y en la lista de apps, entero: «Tienda Sol · Encarbox». Sin un nombre que sirva, «Encarbox».
     *
     * @return array{nombre: string, corto: string}
     */
    public static function nombreDeLaApp(Vendedor $vendedor): array
    {
        $nombre = trim((string) preg_replace('/\s+/u', ' ', (string) $vendedor->nombre));

        if ($nombre === '' || $nombre === 'Sin nombre') {
            return ['nombre' => 'Encarbox', 'corto' => 'Encarbox'];
        }

        $palabras = explode(' ', $nombre);
        $corto = array_shift($palabras);

        foreach ($palabras as $palabra) {
            if (mb_strlen($corto . ' ' . $palabra) > self::LETRAS_ICONO) {
                break;
            }

            $corto .= ' ' . $palabra;
        }

        return ['nombre' => $nombre . ' · Encarbox', 'corto' => $corto];
    }

    /** Lo que se le escribe al enviarle el enlace, de "usted". */
    public static function mensaje(Vendedor $vendedor): string
    {
        $nombre = trim((string) $vendedor->nombre);

        return 'Hola' . ($nombre !== '' && $nombre !== 'Sin nombre' ? ", {$nombre}" : '') . '. Le escribimos de Encarbox. '
            . 'En este enlace puede ver, cuando quiera, cómo van los paquetes que nos deja: ' . $vendedor->url()
            // Desde el 27 de noviembre: que sepa que puede tenerla como una app (el aviso de su página la instala)
            . ' Puede tener su página en el celular como una app: al abrirla, toque «Instalar».'
            . ' Es solo para usted: por favor, no lo comparta. ¡Gracias por confiar en nosotros!';
    }

    /** El WhatsApp de la oficina con el mensaje ya escrito (wa.me, gratis). Null si su celular no sirve. */
    public static function enlaceWhatsapp(Vendedor $vendedor): ?string
    {
        $numero = Telefono::paraWhatsapp($vendedor->telefono);

        return $numero !== null ? 'https://wa.me/' . $numero . '?text=' . rawurlencode(self::mensaje($vendedor)) : null;
    }

    /**
     * "Ya se lo envié": quién y cuándo. Se puede enviar de nuevo (lo perdió, cambió de celular): queda la última
     * vez. False si el vendedor ya no existe.
     */
    public static function anotarEnvio(Vendedor $vendedor, User $quien): bool
    {
        $anotados = Vendedor::query()
            ->whereKey($vendedor->getKey())
            ->update(['enlace_enviado_at' => now(), 'enlace_enviado_por' => $quien->getKey()]);

        $vendedor->refresh();

        return $anotados > 0;
    }

    /** "Se lo envió Ana el 18 de noviembre", o null si todavía no. */
    public static function enviado(Vendedor $vendedor, bool $conHora = false): ?string
    {
        if ($vendedor->enlace_enviado_at === null) {
            return null;
        }

        $cuando = Carbon::parse($vendedor->enlace_enviado_at);
        $fecha = 'el ' . self::fecha($cuando) . ($conHora ? ' a las ' . $cuando->format('H:i') : '');
        $quien = $vendedor->enviadoPor?->name;

        return filled($quien) ? "Se lo envió {$quien} {$fecha}" : "Se le envió {$fecha}";
    }

    /**
     * Si usa la app de su página, para Vendedores (27 de noviembre): «Usa la app · la abrió hoy», o «Instaló la app el
     * 27 de noviembre» si todavía no la abrió desde el ícono. Null si no la usa (o no se sabe: de antes no se anotaba).
     */
    public static function app(Vendedor $vendedor): ?string
    {
        $dia = function ($cuando): string {
            $cuando = Carbon::parse($cuando);

            return match (true) {
                $cuando->isToday() => 'hoy',
                $cuando->isYesterday() => 'ayer',
                default => 'el ' . self::fecha($cuando),
            };
        };

        if ($vendedor->app_abierta_at !== null) {
            return 'Usa la app · la abrió ' . $dia($vendedor->app_abierta_at);
        }

        return $vendedor->app_instalada_at !== null ? 'Instaló la app ' . $dia($vendedor->app_instalada_at) : null;
    }

    /** "18 de noviembre", y con el año cuando no es el de ahora. */
    public static function fecha(CarbonInterface $fecha): string
    {
        return Domicilio::fechaLegible($fecha) . ($fecha->isCurrentYear() ? '' : ' de ' . $fecha->year);
    }

    /** "18 de noviembre a las 10:30". */
    private static function cuando(mixed $fecha): string
    {
        $fecha = Carbon::parse($fecha);

        return self::fecha($fecha) . ' a las ' . $fecha->format('H:i');
    }
}
