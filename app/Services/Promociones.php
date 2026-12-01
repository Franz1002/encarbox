<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\Package;
use App\Models\Promocion;
use App\Models\PromocionOferta;
use App\Models\User;
use App\Support\Domicilio;
use App\Support\Telefono;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Las promociones del domicilio. Las pidió Franz el 30 de noviembre, con el paro del transporte: que se puedan
 * encender y apagar desde el sistema, y así tener varias guardadas y usar la que haga falta. Lo que eligió:
 *  - el descuento se configura en cada una: un porcentaje, Bs menos o un precio fijo;
 *  - mientras está encendida vale para todos los domicilios, y hay una sola encendida a la vez;
 *  - el sistema no le escribe solo al cliente: en Paquetes, «Ofrecer promoción» abre el WhatsApp de la oficina con
 *    el mensaje listo (gratis, como «Escribirle» a los 7 días), y «Ya le escribí» lo anota.
 *
 * Encendida, «Cobrar» (Mapa de domicilios) sugiere el precio con el descuento, con una casilla para no aplicarlo, y
 * el domicilio queda anotado con la promoción (packages.domicilio_promocion_id): así se sabe si funcionó. Al cliente
 * le llega solo el total, como siempre.
 */
final class Promociones
{
    /** Tipo de descuento => cómo se lo nombra en la pantalla. */
    public const TIPOS = [
        'porcentaje' => 'Porcentaje menos',
        'monto' => 'Bs menos',
        'precio' => 'Precio fijo',
    ];

    /**
     * El mensaje con el que viene una promoción nueva: se cambia al crearla. Desde el 1 de diciembre, el de la del paro
     * de transporte, como lo escribió Franz. Los precios no van escritos: {precios} sale del descuento que tenga la
     * promoción («Bs 10, 15 o 20»).
     */
    public const MENSAJE_INICIAL = 'Hola, {nombre}. Le escribimos de Encarbox: su paquete {paquete} lo espera en nuestra oficina. '
        . 'Como estos días no hay micros ni trufis, hasta el sábado 5 de diciembre se lo llevamos a su casa por {precios} '
        . 'según la distancia, más el almacenaje de su paquete. Para pedirlo, toque «Quiero domicilio» en el mensaje de '
        . 'Encarbox (69769192) con el que le avisamos de su paquete. ¡Gracias!';

    /**
     * La promoción encendida, o null. Se lee una vez por pedido: la lista de Paquetes la pregunta en cada fila.
     * Se guarda envuelta en un arreglo porque el contenedor no da por guardado un null.
     */
    public static function activa(): ?Promocion
    {
        $clave = self::class . '.activa';

        if (! app()->bound($clave)) {
            app()->instance($clave, ['promocion' => Promocion::query()->where('activa', true)->latest('activada_at')->first()]);
        }

        return app($clave)['promocion'];
    }

    /**
     * El precio del domicilio con la promoción. Un porcentaje se redondea a Bs 0,50 (el cambio de siempre); con
     * ninguna el precio queda negativo, ni sube: un precio fijo mayor que el del tramo deja el del tramo.
     */
    public static function precio(Promocion $promocion, float $normal): float
    {
        $valor = (float) $promocion->valor;

        $con = match ($promocion->tipo) {
            'porcentaje' => round($normal * (1 - min(100.0, max(0.0, $valor)) / 100) * 2) / 2,
            'monto' => $normal - $valor,
            'precio' => $valor,
            default => $normal,
        };

        return round(max(0.0, min($normal, $con)), 2);
    }

    /** El descuento en palabras: «30 % menos», «Bs 5 menos», «Precio fijo: Bs 10». */
    public static function descuento(Promocion $promocion): string
    {
        $valor = (float) $promocion->valor;

        return match ($promocion->tipo) {
            'porcentaje' => str_replace('.', ',', (string) round($valor, 2)) . ' % menos',
            'monto' => CobroDomicilio::bs($valor) . ' menos',
            'precio' => 'Precio fijo: ' . CobroDomicilio::bs($valor),
            default => '',
        };
    }

    /**
     * Cómo queda cada tramo de la tarifa con la promoción: «Hasta 4 km: Bs 15 → Bs 10». Para la pantalla de
     * Promociones, que lo muestra mientras se escribe el descuento.
     *
     * @return list<string>
     */
    public static function asiQueda(Promocion $promocion): array
    {
        return array_map(
            fn (array $t): string => 'Hasta ' . TarifaDomicilio::km($t['hasta_km']) . ' km: '
                . CobroDomicilio::bs($t['precio']) . ' → ' . CobroDomicilio::bs(self::precio($promocion, $t['precio'])),
            TarifaDomicilio::tramos(),
        );
    }

    /** El precio más bajo con la promoción: el {desde} del mensaje («desde Bs 10»). Null sin tramos. */
    public static function desde(Promocion $promocion): ?float
    {
        $precios = array_map(fn (array $t): float => self::precio($promocion, $t['precio']), TarifaDomicilio::tramos());

        return $precios !== [] ? min($precios) : null;
    }

    /**
     * Los precios de cada tramo con la promoción, para el {precios} del mensaje: «Bs 10, 15 o 20». Sin repetir: con un
     * precio fijo, todos los tramos cuestan lo mismo y queda «Bs 10». «u» antes de un número que se lee con «o» («Bs 3 u
     * 8», «u 11»). Vacío sin tramos.
     */
    public static function listaDePrecios(Promocion $promocion): string
    {
        // Como los escribe el sistema (Bs 10, Bs 12.50), sin el «Bs» de cada uno
        $precios = array_values(array_unique(array_map(
            fn (array $t): string => substr(CobroDomicilio::bs(self::precio($promocion, (float) $t['precio'])), 3),
            TarifaDomicilio::tramos(),
        )));

        if ($precios === []) {
            return '';
        }

        $ultimo = (string) array_pop($precios);

        if ($precios === []) {
            return 'Bs ' . $ultimo;
        }

        $o = preg_match('/^(8|11(\.|$))/', $ultimo) ? ' u ' : ' o ';

        return 'Bs ' . implode(', ', $precios) . $o . $ultimo;
    }

    /**
     * El mensaje para el cliente, con {nombre} (su primer nombre), {paquete}, {desde} (el precio más bajo con la
     * promoción), {precios} (los de cada tramo con la promoción) y {horario}.
     */
    public static function mensaje(Promocion $promocion, Package $paquete): string
    {
        $primerNombre = (string) (preg_split('/\s+/u', trim((string) $paquete->destinatario_nombre))[0] ?? '');
        $desde = self::desde($promocion);

        $texto = strtr((string) $promocion->mensaje, [
            '{nombre}' => $primerNombre,
            '{paquete}' => (string) $paquete->codigo,
            '{desde}' => $desde !== null ? CobroDomicilio::bs($desde) : '',
            '{precios}' => self::listaDePrecios($promocion),
            '{horario}' => PaquetesSinRecoger::horario(),
        ]);

        // Sin el nombre, «Hola, . Le escribimos…» queda «Hola. Le escribimos…», como en las respuestas rápidas. Los
        // saltos de línea que se escribieron se respetan
        return trim((string) preg_replace(['/,[ \t]*([.!?])/u', '/[ \t]{2,}/u'], ['$1', ' '], $texto));
    }

    /**
     * El enlace que abre WhatsApp con el mensaje ya escrito, desde el WhatsApp de quien lo toca (en el celular la
     * app, en la computadora WhatsApp Web). Null sin un celular que sirva.
     */
    public static function enlace(Promocion $promocion, Package $paquete): ?string
    {
        $numero = Telefono::paraWhatsapp($paquete->destinatario_telefono);

        return $numero !== null ? 'https://wa.me/' . $numero . '?text=' . rawurlencode(self::mensaje($promocion, $paquete)) : null;
    }

    /** ¿Espera en la oficina? Es a quien se le puede ofrecer: los de «Retiro en oficina». */
    public static function esperaEnOficina(Package $paquete): bool
    {
        return $paquete->estado === 'pendiente' && ! $paquete->domicilio;
    }

    /** Deja en la consulta los que esperan en la oficina y todavía no se les ofreció esta promoción. */
    public static function faltan(Builder $consulta, Promocion $promocion): Builder
    {
        return $consulta
            ->where('estado', 'pendiente')
            ->where('domicilio', false)
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('promocion_ofertas')
                ->whereColumn('promocion_ofertas.package_id', 'packages.id')
                ->where('promocion_ofertas.promocion_id', $promocion->getKey()));
    }

    /** A cuántos falta ofrecerles la promoción encendida: el número del botón de arriba en «Retiro en oficina». */
    public static function cuantosFaltan(): int
    {
        $promocion = self::activa();

        return $promocion !== null ? self::faltan(Package::query(), $promocion)->count() : 0;
    }

    /** ¿Hay que ofrecérsela? Hay una encendida, el paquete espera en la oficina y todavía no se le ofreció. */
    public static function falta(Package $paquete, ?Promocion $promocion = null): bool
    {
        $promocion ??= self::activa();

        return $promocion !== null
            && self::esperaEnOficina($paquete)
            && ! isset(self::ofrecidos($promocion)[$paquete->getKey()]);
    }

    /**
     * Anota que se le ofreció («Ya le escribí»): a este paquete y a los demás que su destinatario tiene esperando en
     * la oficina con el mismo celular, para no escribirle dos veces. Devuelve false si a este paquete ya se le había
     * ofrecido (si dos personas tocan a la vez, la tabla no deja repetir: cuenta la primera) o si ya no espera en la
     * oficina; en los dos casos no cambia nada.
     */
    public static function anotar(Package $paquete, Promocion $promocion, User $quien): bool
    {
        $paquete->refresh();

        if (! self::esperaEnOficina($paquete)) {
            return false;
        }

        $fila = fn (int $id): array => [
            'promocion_id' => $promocion->getKey(),
            'package_id' => $id,
            'user_id' => $quien->getKey(),
            'created_at' => now(),
        ];

        $anotado = PromocionOferta::query()->insertOrIgnore([$fila((int) $paquete->getKey())]) > 0;

        if ($anotado && filled($paquete->destinatario_telefono)) {
            $otros = Package::query()
                ->where('estado', 'pendiente')
                ->where('domicilio', false)
                ->where('destinatario_telefono', $paquete->destinatario_telefono)
                ->whereKeyNot($paquete->getKey())
                ->pluck('id');

            if ($otros->isNotEmpty()) {
                PromocionOferta::query()->insertOrIgnore($otros->map(fn ($id): array => $fila((int) $id))->all());
            }
        }

        self::olvidar();

        return $anotado;
    }

    /**
     * Quién se la ofreció y cuándo: «Le ofreció Ana «Sin micros» el 30 de noviembre» (con la hora: «… a las 14:05»).
     * Null si todavía no.
     */
    public static function ofrecida(Package $paquete, Promocion $promocion, bool $conHora = false): ?string
    {
        $oferta = self::ofrecidos($promocion)[(int) $paquete->getKey()] ?? null;

        if ($oferta === null) {
            return null;
        }

        $cuando = Carbon::parse($oferta['cuando']);
        $fecha = 'el ' . Domicilio::fechaLegible($cuando) . ($cuando->isCurrentYear() ? '' : ' de ' . $cuando->year)
            . ($conHora ? ' a las ' . $cuando->format('H:i') : '');

        return (filled($oferta['quien']) ? "Le ofreció {$oferta['quien']}" : 'Se le ofreció') . ' «' . $promocion->nombre . '» ' . $fecha;
    }

    /** Los otros paquetes que el mismo destinatario tiene esperando en la oficina (con el mismo celular). */
    public static function otrosEnOficina(Package $paquete): array
    {
        if (blank($paquete->destinatario_telefono)) {
            return [];
        }

        return Package::query()
            ->where('estado', 'pendiente')
            ->where('domicilio', false)
            ->where('destinatario_telefono', $paquete->destinatario_telefono)
            ->whereKeyNot($paquete->getKey())
            ->orderBy('id')
            ->pluck('codigo')
            ->all();
    }

    /**
     * Enciende una promoción y apaga la que estaba encendida: una a la vez. Las dos cosas quedan en la bitácora.
     * Quien llama revisa el permiso (Permisos::CAMBIAR_AJUSTES).
     */
    public static function encender(Promocion $promocion, ?User $quien = null): void
    {
        $quien ??= auth()->user();

        DB::transaction(function () use ($promocion, $quien): void {
            $encendidas = Promocion::query()->where('activa', true)->whereKeyNot($promocion->getKey())->get();

            foreach ($encendidas as $otra) {
                $otra->forceFill(['activa' => false])->save();
                Bitacora::anotar('ajustes', 'Apagó la promoción «' . $otra->nombre . '» al encender «' . $promocion->nombre . '»', $otra, [
                    Bitacora::cambio('Encendida', 'Sí', 'No'),
                ]);
            }

            $promocion->refresh();

            if (! $promocion->activa) {
                $promocion->forceFill(['activa' => true, 'activada_at' => now(), 'activada_por' => $quien?->getKey()])->save();
                Bitacora::anotar('ajustes', 'Encendió la promoción «' . $promocion->nombre . '»', $promocion, [
                    Bitacora::cambio('Encendida', 'No', 'Sí'),
                    Bitacora::dato('Descuento', self::descuento($promocion)),
                ]);
            }
        });

        self::olvidar();
    }

    /** Apaga una promoción: el sistema vuelve a cobrar como siempre. Queda en la bitácora. */
    public static function apagar(Promocion $promocion): void
    {
        $promocion->refresh();

        if ($promocion->activa) {
            $promocion->forceFill(['activa' => false])->save();
            Bitacora::anotar('ajustes', 'Apagó la promoción «' . $promocion->nombre . '»', $promocion, [
                Bitacora::cambio('Encendida', 'Sí', 'No'),
            ]);
        }

        self::olvidar();
    }

    /** El nombre de una promoción por su número (para la ficha del mapa), con todas leídas una vez por pedido. */
    public static function nombre(mixed $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }

        $clave = self::class . '.nombres';

        if (! app()->bound($clave)) {
            app()->instance($clave, Promocion::query()->pluck('nombre', 'id')->all());
        }

        return app($clave)[(int) $id] ?? null;
    }

    /**
     * Los paquetes a los que ya se les ofreció la promoción, con quién y cuándo, leídos una vez por pedido: la lista
     * de Paquetes pregunta en cada fila.
     *
     * @return array<int, array{quien: ?string, cuando: mixed}>
     */
    private static function ofrecidos(Promocion $promocion): array
    {
        $clave = self::class . '.ofrecidos.' . $promocion->getKey();

        if (! app()->bound($clave)) {
            $ofertas = PromocionOferta::query()
                ->leftJoin('users', 'users.id', '=', 'promocion_ofertas.user_id')
                ->where('promocion_ofertas.promocion_id', $promocion->getKey())
                ->get(['promocion_ofertas.package_id', 'promocion_ofertas.created_at', 'users.name']);

            app()->instance($clave, $ofertas->mapWithKeys(fn (PromocionOferta $o): array => [
                (int) $o->package_id => ['quien' => $o->name, 'cuando' => $o->created_at],
            ])->all());
        }

        return app($clave);
    }

    /** Olvida lo leído en este pedido, después de encender, apagar o anotar. */
    public static function olvidar(): void
    {
        app()->forgetInstance(self::class . '.activa');
        app()->forgetInstance(self::class . '.nombres');

        foreach (Promocion::query()->pluck('id') as $id) {
            app()->forgetInstance(self::class . '.ofrecidos.' . $id);
        }
    }
}
