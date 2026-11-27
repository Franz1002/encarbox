<?php

namespace App\Services;

use App\Filament\Resources\VendedorResource;
use App\Models\Recojo;
use App\Models\Vendedor;
use App\Services\Avisos\AvisosPanel;
use App\Support\Permisos;
use App\Support\Telefono;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

/**
 * «Pedir recojo» desde el enlace del vendedor (27 de noviembre, a pedido de Franz). Lo que eligió, con las opciones
 * recomendadas: el vendedor dice el día, si prefiere en la mañana o en la tarde, cuántos paquetes son, dónde (su
 * ubicación con el GPS del celular o el enlace de Google Maps, y la dirección escrita) y una nota; queda como un recojo
 * más (App\Services\Recojos), todavía sin repartidor, y llega a la campana; la oficina elige quién va con «Cambiar
 * recojo» y se lo confirma por WhatsApp. Con menos de 10 pedidos lo puede pedir igual: el sitio dice que con menos se
 * coordina, y la oficina ve cuántos son. Lo puede cambiar o cancelar él mientras nadie está asignado; después, por
 * WhatsApp.
 *
 * Y Franz eligió que nunca sea para el mismo día: desde mañana, hasta 7 días, de lunes a sábado, para que la ruta se
 * arme con tiempo.
 *
 * El enlace es la llave, como en el resto de su página (App\Services\EnlaceVendedor): quien lo tiene es el vendedor.
 */
final class PedirRecojo
{
    /** Los tipos de sus avisos en la campana (App\Services\Avisos\AvisosPanel). */
    public const AVISO = 'recojo_pedido';

    public const AVISO_CANCELADO = 'recojo_cancelado';

    /** Hasta cuántos días adelante puede elegir. */
    public const DIAS_ADELANTE = 7;

    /** Un número de paquetes que no es un error de tipeo. */
    public const MAX_PAQUETES = 500;

    /** Cómo lo dice la página, de «usted»: clave => texto. La que no es ninguna de las dos es «a cualquier hora». */
    public const FRANJAS = ['manana' => 'En la mañana', 'tarde' => 'En la tarde', '' => 'A cualquier hora'];

    /**
     * Los días que puede elegir: desde mañana, hasta 7 días adelante, de lunes a sábado (como las entregas).
     *
     * @return array<string, string> "2026-11-28" => "Mañana, sábado 28 de noviembre"
     */
    public static function dias(?CarbonInterface $desde = null): array
    {
        $hoy = Carbon::instance($desde ?? now())->startOfDay();
        $dias = [];

        for ($n = 1; $n <= self::DIAS_ADELANTE; $n++) {
            $dia = $hoy->copy()->addDays($n);

            if ($dia->isSunday()) {
                continue;
            }

            $nombre = $dia->locale('es')->isoFormat('dddd D [de] MMMM');
            $dias[$dia->toDateString()] = $n === 1 ? 'Mañana, ' . $nombre : Str::ucfirst($nombre);
        }

        return $dias;
    }

    /** ¿Ese recojo lo puede cambiar o cancelar el vendedor? Lo pidió él y todavía nadie va. */
    public static function puedeCambiar(?Recojo $recojo): bool
    {
        return $recojo !== null
            && $recojo->estado === 'pendiente'
            && $recojo->pedido_at !== null
            && $recojo->repartidor_id === null;
    }

    /**
     * Revisa lo que mandó y lo deja limpio. Los errores van por campo, de «usted».
     *
     * @param  array<string, mixed>  $entrada
     * @return array{0: array{fecha: string, franja: ?string, paquetes: int, ubicacion: ?array{lat: float, lng: float}, direccion: ?string, nota: ?string}|null, 1: array<string, string>}
     */
    public static function revisar(Vendedor $vendedor, array $entrada): array
    {
        $errores = [];
        $fecha = trim((string) ($entrada['fecha'] ?? ''));
        $franja = trim((string) ($entrada['franja'] ?? ''));
        $paquetes = trim((string) ($entrada['paquetes'] ?? ''));
        $direccion = self::limpio($entrada['direccion'] ?? '', 300);
        $nota = self::limpio($entrada['nota'] ?? '', 300);
        $enlace = trim((string) ($entrada['enlace_mapa'] ?? ''));

        if (! array_key_exists($fecha, self::dias())) {
            $errores['fecha'] = $fecha === '' ? 'Elija el día.' : 'Elija uno de los días de la lista: desde mañana, de lunes a sábado.';
        }

        if (! array_key_exists($franja, self::FRANJAS)) {
            $errores['franja'] = 'Elija en la mañana, en la tarde o a cualquier hora.';
        }

        if ($paquetes === '') {
            $errores['paquetes'] = 'Díganos cuántos paquetes son.';
        } elseif (! ctype_digit($paquetes) || (int) $paquetes < 1 || (int) $paquetes > self::MAX_PAQUETES) {
            $errores['paquetes'] = 'Escriba cuántos paquetes son, con números (de 1 a ' . self::MAX_PAQUETES . ').';
        }

        // Dónde: lo del GPS del celular, o el enlace de Google Maps que pegó
        $ubicacion = null;
        $lat = $entrada['lat'] ?? null;
        $lng = $entrada['lng'] ?? null;

        if (is_numeric($lat) && is_numeric($lng)) {
            if (Recojos::enCochabamba((float) $lat, (float) $lng)) {
                $ubicacion = ['lat' => round((float) $lat, 7), 'lng' => round((float) $lng, 7)];
            } else {
                $errores['ubicacion'] = 'Su ubicación queda fuera de Cochabamba. Pegue el enlace de Google Maps del lugar o escriba la dirección.';
            }
        } elseif ($enlace !== '') {
            $ubicacion = Recojos::ubicacionDe(mb_substr($enlace, 0, 2000));

            if ($ubicacion === null) {
                $errores['enlace_mapa'] = 'Ese enlace no trae la ubicación (o queda fuera de Cochabamba). En Google Maps, toque «Compartir» y copie el enlace completo, o escriba la dirección.';
            }
        }

        if (mb_strlen($direccion) > 255) {
            $errores['direccion'] = 'La dirección puede tener hasta 255 letras.';
        }

        if (mb_strlen($nota) > 200) {
            $errores['nota'] = 'La nota puede tener hasta 200 letras.';
        }

        // Algo de dónde: lo de ahora, o lo que ya tenemos guardado de antes
        if (! isset($errores['ubicacion']) && ! isset($errores['enlace_mapa']) && $ubicacion === null && $direccion === ''
            && ! $vendedor->tieneUbicacion() && blank($vendedor->direccion)) {
            $errores['ubicacion'] = 'Díganos dónde pasamos: use su ubicación actual, pegue el enlace de Google Maps o escriba la dirección.';
        }

        if ($errores !== []) {
            return [null, $errores];
        }

        return [[
            'fecha' => $fecha,
            'franja' => $franja !== '' ? $franja : null,
            'paquetes' => (int) $paquetes,
            'ubicacion' => $ubicacion,
            'direccion' => $direccion !== '' ? $direccion : null,
            'nota' => $nota !== '' ? $nota : null,
        ], []];
    }

    /**
     * Pide el recojo, o cambia el que pidió si todavía nadie va. Con uno ya programado por la oficina (o con alguien
     * asignado), no: se le dice que escriba por WhatsApp.
     *
     * @param  array<string, mixed>  $entrada
     * @return array{0: ?Recojo, 1: array<string, string>, 2: bool} el recojo, los errores y si es nuevo
     */
    public static function pedir(Vendedor $vendedor, array $entrada): array
    {
        [$datos, $errores] = self::revisar($vendedor, $entrada);

        if ($datos === null) {
            return [null, $errores, false];
        }

        $resultado = [null, ['general' => 'No pudimos guardar su pedido. Inténtelo de nuevo en un momento.'], false];

        // En fila con los demás pedidos de este vendedor: dos toques a la vez no dejan dos recojos
        self::enFila($vendedor, function () use ($vendedor, $datos, &$resultado): void {
            $pendiente = Recojos::pendiente($vendedor);

            if ($pendiente !== null && ! self::puedeCambiar($pendiente)) {
                $resultado = [null, ['general' => 'Ya tiene un recojo programado para el ' . self::dia($pendiente)
                    . '. Si necesita cambiarlo, escríbanos por WhatsApp.'], false];

                return;
            }

            $columnas = [
                'fecha' => $datos['fecha'],
                'franja' => $datos['franja'],
                'paquetes' => $datos['paquetes'],
                'nota' => $datos['nota'],
            ];

            if ($pendiente !== null) {
                // Solo si sigue sin nadie: si la oficina lo programó mientras tanto, no se pisa
                $cambiados = Recojo::query()
                    ->whereKey($pendiente->getKey())
                    ->where('estado', 'pendiente')
                    ->whereNull('repartidor_id')
                    ->whereNotNull('pedido_at')
                    ->update($columnas + ['updated_at' => now()]);

                if ($cambiados === 0) {
                    $resultado = [null, ['general' => 'La oficina ya programó su recojo. Si necesita cambiarlo, escríbanos por WhatsApp.'], false];

                    return;
                }

                $recojo = $pendiente->refresh();
            } else {
                $recojo = new Recojo(['vendedor_id' => $vendedor->getKey()]);
                $recojo->forceFill($columnas + ['pedido_at' => now()])->save();
            }

            Recojos::guardarUbicacion($vendedor, $datos['ubicacion'], $datos['direccion']);
            $resultado = [$recojo, [], $pendiente === null];
        });

        if ($resultado[0] !== null) {
            self::avisar($vendedor, $resultado[0], $resultado[2]);
        }

        return $resultado;
    }

    /** Cancela el que pidió, si todavía nadie va. Revisa y cambia en una sola consulta: null si salió bien; si no, por qué. */
    public static function cancelar(Vendedor $vendedor): ?string
    {
        $pendiente = Recojos::pendiente($vendedor);

        if ($pendiente === null) {
            return 'No tiene un recojo pedido.';
        }

        $cambiados = Recojo::query()
            ->whereKey($pendiente->getKey())
            ->where('estado', 'pendiente')
            ->whereNull('repartidor_id')
            ->whereNotNull('pedido_at')
            ->update(['estado' => 'cancelado', 'updated_at' => now()]);

        if ($cambiados === 0) {
            return 'La oficina ya programó su recojo. Si necesita cancelarlo, escríbanos por WhatsApp.';
        }

        self::avisarCancelado($vendedor, $pendiente->refresh());

        return null;
    }

    /**
     * Lo de su página: el recojo pendiente (si hay), si lo puede cambiar, y el último recogido de los últimos 2 días.
     *
     * @return array{pendiente: ?Recojo, cambiar: bool, recogido: ?Recojo}
     */
    public static function paraSuPagina(Vendedor $vendedor): array
    {
        $pendiente = $vendedor->recojoPendiente()->with('repartidor:id,name')->first();

        return [
            'pendiente' => $pendiente,
            'cambiar' => self::puedeCambiar($pendiente),
            'recogido' => $pendiente === null
                ? $vendedor->recojos()->where('estado', 'recogido')->where('recogido_at', '>=', now()->subDays(2)->startOfDay())->latest('recogido_at')->first()
                : null,
        ];
    }

    /** «sábado 28 de noviembre», para dentro de una oración. */
    public static function dia(Recojo $recojo): string
    {
        return Carbon::parse($recojo->fecha)->locale('es')->isoFormat('dddd D [de] MMMM');
    }

    /** «en la mañana», «en la tarde» o null (a cualquier hora), para dentro de una oración. */
    public static function franja(?string $franja): ?string
    {
        return in_array($franja, ['manana', 'tarde'], true) ? Str::lcfirst(self::FRANJAS[$franja]) : null;
    }

    /** «12 paquetes» o «1 paquete». */
    public static function cuantos(?int $paquetes): ?string
    {
        return $paquetes > 0 ? ($paquetes === 1 ? '1 paquete' : $paquetes . ' paquetes') : null;
    }

    /**
     * Lo que pidió el vendedor, para el personal, en una línea: «Lo pidió el vendedor · en la tarde · 12 paquetes». Null en
     * un recojo que programó la oficina.
     */
    public static function detalle(Recojo $recojo): ?string
    {
        if ($recojo->pedido_at === null) {
            return null;
        }

        return implode(' · ', array_filter(['Lo pidió el vendedor', self::franja($recojo->franja), self::cuantos($recojo->paquetes)]));
    }

    /**
     * La nota del recojo para quien va (en el mapa y en Mi ruta), con lo que pidió el vendedor adelante: «En la tarde ·
     * 12 paquetes · Tocar el timbre de arriba». En uno que programó la oficina, solo su nota.
     */
    public static function paraQuienVa(Recojo $recojo): ?string
    {
        $partes = array_filter([
            in_array($recojo->franja, ['manana', 'tarde'], true) ? self::FRANJAS[$recojo->franja] : null,
            self::cuantos($recojo->paquetes),
            filled($recojo->nota) ? $recojo->nota : null,
        ]);

        return $partes !== [] ? implode(' · ', $partes) : null;
    }

    /**
     * El mensaje para confirmarle el recojo desde el WhatsApp de la oficina (wa.me, gratis), de «usted»: «Hola, Tienda
     * Sol. Le escribimos de Encarbox: pasamos a recoger sus pedidos el sábado 28 de noviembre, en la tarde. ¡Gracias!».
     */
    public static function mensajeConfirmacion(Recojo $recojo): string
    {
        $vendedor = $recojo->vendedor;
        $franja = self::franja($recojo->franja);

        return 'Hola, ' . trim((string) $vendedor->nombre) . '. Le escribimos de Encarbox: pasamos a recoger sus pedidos el '
            . self::dia($recojo) . ($franja ? ', ' . $franja : '') . '. ¡Gracias!';
    }

    /** El enlace que abre el WhatsApp de la oficina con la confirmación ya escrita. Null sin un celular que sirva. */
    public static function enlaceConfirmacion(Recojo $recojo): ?string
    {
        $numero = Telefono::paraWhatsapp($recojo->vendedor?->telefono);

        return $numero !== null ? 'https://wa.me/' . $numero . '?text=' . rawurlencode(self::mensajeConfirmacion($recojo)) : null;
    }

    /**
     * ¿Su aviso de la campana sigue haciendo falta? El del pedido, mientras siga pendiente y sin nadie asignado. El de la
     * cancelación es solo para saberlo: sigue hasta que alguien lo ve.
     */
    public static function sigueValiendo(array $aviso): bool
    {
        if (($aviso['tipo'] ?? null) === self::AVISO_CANCELADO) {
            return true;
        }

        $id = (int) ($aviso['recojo'] ?? 0);

        return $id > 0 && Recojo::query()->whereKey($id)->where('estado', 'pendiente')->whereNull('repartidor_id')->exists();
    }

    /**
     * La campana de quienes registran (administradores y caja): «Tienda Sol pidió un recojo» o «… cambió su recojo». Si
     * lo cambió, el aviso de antes (sin ver) se va: el nuevo dice lo de ahora.
     */
    private static function avisar(Vendedor $vendedor, Recojo $recojo, bool $nuevo): void
    {
        try {
            if (! $nuevo) {
                AvisosPanel::borrar(AvisosPanel::sinVerDe(self::AVISO)
                    ->filter(fn ($n): bool => (int) (AvisosPanel::aviso($n)['recojo'] ?? 0) === (int) $recojo->getKey()));
            }

            $franja = self::franja($recojo->franja);

            AvisosPanel::publicar(
                Permisos::quienesPueden(Permisos::REGISTRAR)->get(),
                trim((string) $vendedor->nombre) . ($nuevo ? ' pidió un recojo' : ' cambió su recojo'),
                ($nuevo ? 'Para el ' : 'Ahora es para el ') . self::dia($recojo) . ($franja ? ', ' . $franja : '')
                    . ': ' . self::cuantos($recojo->paquetes) . '. Elige quién va con «Elegir quién va», en Vendedores, y confírmaselo por WhatsApp.',
                'heroicon-o-truck',
                'info',
                self::url($vendedor),
                ['tipo' => self::AVISO, 'recojo' => $recojo->getKey()],
            );
        } catch (Throwable $e) {
            // El aviso es un extra: el recojo ya quedó guardado y se ve en Vendedores
            report($e);
        }
    }

    private static function avisarCancelado(Vendedor $vendedor, Recojo $recojo): void
    {
        try {
            // El aviso del pedido ya no hace falta
            AvisosPanel::borrar(AvisosPanel::sinVerDe(self::AVISO)
                ->filter(fn ($n): bool => (int) (AvisosPanel::aviso($n)['recojo'] ?? 0) === (int) $recojo->getKey()));

            AvisosPanel::publicar(
                Permisos::quienesPueden(Permisos::REGISTRAR)->get(),
                trim((string) $vendedor->nombre) . ' canceló su recojo',
                'Era para el ' . self::dia($recojo) . '. No hace falta hacer nada: ya salió de Vendedores y del mapa.',
                'heroicon-o-truck',
                'gray',
                self::url($vendedor),
                ['tipo' => self::AVISO_CANCELADO, 'recojo' => $recojo->getKey()],
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Vendedores, con su celular en el buscador: queda su fila sola, a la vista. */
    private static function url(Vendedor $vendedor): string
    {
        return VendedorResource::getUrl('index', ['tableSearch' => Telefono::corto($vendedor->telefono)]);
    }

    /**
     * Hace $hacer en fila con los demás pedidos de este vendedor (un candado de la caché, como Casilleros::enFila). Si la
     * espera pasa de 5 segundos, o la caché no sabe de candados o falla, lo hace igual.
     */
    private static function enFila(Vendedor $vendedor, callable $hacer): void
    {
        $candado = null;

        try {
            if (Cache::getStore() instanceof LockProvider) {
                $candado = Cache::lock('pedir-recojo-' . $vendedor->getKey(), 10);
                $candado->block(5);
            }
        } catch (Throwable) {
            $candado = null;
        }

        try {
            $hacer();
        } finally {
            try {
                $candado?->release();
            } catch (Throwable) {
                // Se suelta solo a los 10 segundos
            }
        }
    }

    /** Sin saltos de línea ni espacios de más. */
    private static function limpio(mixed $texto, int $largo): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $texto)), 0, $largo);
    }
}
