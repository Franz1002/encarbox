<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Models\Bitacora;
use App\Models\Casillero;
use App\Models\Package;
use App\Models\User;
use App\Support\Telefono;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Los casilleros del mueble de la oficina (19 de noviembre de 2026, a pedido de Franz): filas con letras y columnas
 * con números ("B4"), y los "otros lugares" (PISO) para lo que no entra en ninguno. Lo que eligió Franz:
 *
 * - Al registrar, el casillero es automático: junto a otro paquete del mismo destinatario que espera en la
 *   oficina, si no junto al paquete anterior del mismo recibo, y si no el primero con lugar, en el orden de llenado.
 *   Se puede elegir otro de la lista.
 * - Lo que ocupa un paquete sale de su tarifa, que ya dice su tamaño: hasta Bs 3, 1 lugar; hasta Bs 5 (un
 *   contenedor), 2; más, el casillero entero. Con varios bultos cuenta lo que sea más: los bultos o su tamaño.
 * - Lo voluminoso va a un casillero vacío y, si no queda ninguno, a PISO. Un paquete nunca se parte.
 * - Los domicilios esperan en su casillero hasta salir, y su lugar los espera mientras van en ruta: si el cliente
 *   no estaba, vuelven al mismo casillero con el mismo talón.
 *
 * Nadie lleva la cuenta: lo que hay en cada casillero son los paquetes pendientes con ese casillero en
 * packages.ubicacion, contados cada vez (estado()). Por eso entregar, abandonar o cambiar de casillero un paquete
 * libera su lugar sin que nadie toque nada, y "Salir a ruta", que cambia muchos paquetes de una vez sin eventos, no
 * tiene que avisarle a nadie.
 *
 * "Está lleno", a mano: cuando un casillero ya no aguanta (algo pesado, uno grande cobrado a Bs 3), se marca. Se
 * guardan los paquetes que había adentro en ese momento (no los que iban en ruta) y la marca vale mientras sigan
 * todos ahí: apenas uno sale para siempre (se entrega, se abandona, se cambia de casillero, se borra), el casillero
 * vuelve a ofrecerse. Salir a ruta no la quita, ni cambiar la tarifa o los bultos.
 */
final class Casilleros
{
    /** El ajuste con la configuración (lugares, orden, tarifas, encendido). Qué casilleros hay lo dice la tabla. */
    public const AJUSTE = 'casilleros';

    /** El valor del registro cuando el casillero lo elige el sistema. */
    public const AUTOMATICO = 'auto';

    /** Lo que ocupa un paquete voluminoso: el casillero entero. */
    public const TODO = 'todo';

    public const MAX_FILAS = 26;

    public const MAX_COLUMNAS = 40;

    public const MAX_LUGARES = 20;

    /** El nombre de un otro lugar entra en el talón con letra grande: hasta 12 letras. */
    public const MAX_NOMBRE = 12;

    private const CANDADO = 'casilleros';

    // ── La configuración ──────────────────────────────────────────────────────────────────────────

    /**
     * La configuración de ahora: lo guardado en el ajuste y, lo que falte, lo de config/encarbox.php.
     *
     * @return array{encendido: bool, lugares: int, orden_filas: array<int, string>, columnas_desde: string, tarifas: array<int, array{hasta: float, lugares: int}>}
     */
    public static function config(): array
    {
        $guardado = Ajuste::obtener(self::claveAjuste());

        // Una sucursal que todavía no tiene los suyos empieza con los de la principal (V4, 4d; Franz eligió 1A: «por
        // defecto como está en Cochabamba, pero que se pueda cambiar»)
        if (! is_array($guardado) && self::claveAjuste() !== self::AJUSTE) {
            $guardado = Ajuste::obtener(self::AJUSTE);
        }

        return self::sanear(is_array($guardado) ? $guardado : []);
    }

    /**
     * Dónde se guardan los ajustes del mueble de esta oficina (V4, parte 4d): los de la principal siguen en
     * `casilleros`, como antes; los de otra sucursal, en `casilleros.<número>`.
     */
    public static function claveAjuste(): string
    {
        $sucursal = Sucursales::deLaOficina();

        return $sucursal === null || $sucursal === Sucursales::idPrincipal() ? self::AJUSTE : self::AJUSTE . '.' . $sucursal;
    }

    /**
     * La configuración bien escrita: los números dentro de sus topes, las filas como letras, las tarifas en orden.
     * Lo que falta sale de config/encarbox.php.
     */
    private static function sanear(array $guardado): array
    {
        $base = (array) config('encarbox.casilleros');

        $escalones = fn (mixed $tarifas): array => collect(is_array($tarifas) ? $tarifas : [])
            ->filter(fn ($t): bool => is_array($t) && is_numeric($t['hasta'] ?? null) && is_numeric($t['lugares'] ?? null))
            ->map(fn (array $t): array => [
                'hasta' => round((float) $t['hasta'], 2),
                'lugares' => max(1, min(self::MAX_LUGARES, (int) $t['lugares'])),
            ])
            ->sortBy('hasta')
            ->values()
            ->all();

        // Sin escalones todo ocuparía el casillero entero: si se perdieron, valen los de siempre
        $tarifas = $escalones($guardado['tarifas'] ?? null) ?: $escalones($base['tarifas'] ?? []);

        return [
            'encendido' => (bool) ($guardado['encendido'] ?? false),
            'lugares' => max(1, min(self::MAX_LUGARES, (int) ($guardado['lugares'] ?? $base['lugares'] ?? 5))),
            'orden_filas' => self::letras($guardado['orden_filas'] ?? []),
            'columnas_desde' => ($guardado['columnas_desde'] ?? 'inicio') === 'fin' ? 'fin' : 'inicio',
            'tarifas' => $tarifas,
        ];
    }

    /** ¿Ya se armó el mueble? Hasta entonces el registro sigue con el casillero escrito, como siempre. */
    public static function armados(): bool
    {
        return Casillero::query()->where('tipo', Casillero::CASILLERO)->exists();
    }

    /** ¿El registro elige el casillero solo? Con el mueble armado y el interruptor encendido. */
    public static function activos(): bool
    {
        // Primero el mueble: sin él no se lee el ajuste (que, sin guardar, se volvería a escribir en la caché cada vez)
        return self::armados() && self::config()['encendido'];
    }

    /**
     * Guarda la configuración (lo que venga; lo demás queda) y anota en la bitácora lo que cambió, en palabras.
     *
     * @param  array<string, mixed>  $nuevos
     */
    public static function guardarConfig(array $nuevos, string $descripcion = 'Cambió los casilleros'): void
    {
        $antes = self::config();
        Ajuste::guardar(self::claveAjuste(), self::sanear(array_replace($antes, array_intersect_key($nuevos, $antes))));
        $despues = self::config();

        $cambios = [];
        $palabras = [
            'encendido' => ['Casillero automático al registrar', fn ($v) => $v ? 'Encendido' : 'Apagado'],
            'lugares' => ['Lugares por casillero', fn ($v) => (string) $v],
            'orden_filas' => ['Orden de las filas', fn ($v) => $v === [] ? 'A, B, C…' : implode(', ', $v)],
            'columnas_desde' => ['Columnas desde', fn ($v) => $v === 'fin' ? 'la última' : 'la 1'],
            'tarifas' => ['Cuánto ocupa cada tarifa', fn ($v) => self::tarifasEnPalabras($v)],
        ];

        foreach ($palabras as $clave => [$campo, $texto]) {
            if ($antes[$clave] !== $despues[$clave]) {
                $cambios[] = Bitacora::cambio($campo, $texto($antes[$clave]), $texto($despues[$clave]));
            }
        }

        if ($cambios !== []) {
            Bitacora::anotar('ajustes', $descripcion, null, $cambios);
        }
    }

    /** "Hasta Bs 3: 1 lugar · Hasta Bs 5: 2 lugares · Más: el casillero entero" */
    public static function tarifasEnPalabras(array $tarifas): string
    {
        return collect($tarifas)
            ->map(fn (array $t): string => 'Hasta ' . CobroDomicilio::bs((float) $t['hasta']) . ': ' . self::enLugares((int) $t['lugares']))
            ->push('Más: el casillero entero')
            ->implode(' · ');
    }

    /** "1 lugar", "3 lugares" */
    public static function enLugares(int $lugares): string
    {
        return $lugares === 1 ? '1 lugar' : $lugares . ' lugares';
    }

    // ── Los nombres ───────────────────────────────────────────────────────────────────────────────

    /**
     * Un casillero bien escrito: "b-12", "B 12" y "B012" son B12. Lo que no tiene forma de casillero queda en
     * mayúsculas, con un solo espacio entre palabras ("piso" es PISO; "Local 25", LOCAL 25). Null si no hay nada.
     */
    public static function normalizar(?string $valor): ?string
    {
        $valor = trim((string) preg_replace('/\s+/u', ' ', (string) $valor));

        if ($valor === '') {
            return null;
        }

        $mayusculas = mb_strtoupper($valor);

        if (preg_match('/^([A-Z]{1,2})[\s\-_.]*0*(\d{1,3})$/', $mayusculas, $partes) === 1) {
            return $partes[1] . (int) $partes[2];
        }

        return $mayusculas;
    }

    /** ¿Tiene forma de casillero del mueble ("B4")? Un otro lugar no puede llamarse así. */
    public static function esCodigoDeCasillero(string $codigo): bool
    {
        return preg_match('/^[A-Z]{1,2}\d{1,3}$/', $codigo) === 1;
    }

    /**
     * Las letras de una lista de filas, en mayúsculas, sin repetir y sin lo que no es una letra.
     *
     * @return array<int, string>
     */
    public static function letras(mixed $filas): array
    {
        if (is_string($filas)) {
            $filas = preg_split('/[\s,;]+/', $filas) ?: [];
        }

        return collect(is_array($filas) ? $filas : [])
            ->map(fn ($letra): string => mb_strtoupper(trim((string) $letra)))
            ->filter(fn (string $letra): bool => preg_match('/^[A-Z]$/', $letra) === 1)
            ->unique()
            ->values()
            ->all();
    }

    // ── Lo que ocupa un paquete ───────────────────────────────────────────────────────────────────

    /**
     * Cuántos lugares ocupa un paquete: por su tarifa (que dice el tamaño) y sus bultos, lo que sea más. TODO: lo
     * que paga más que la última tarifa ocupa el casillero entero.
     */
    public static function lugares(mixed $tarifa, mixed $bultos, ?array $config = null): int|string
    {
        $config ??= self::config();
        $bultos = max(1, (int) $bultos);
        $tarifa = (float) $tarifa;

        foreach ($config['tarifas'] as $escalon) {
            if ($tarifa <= $escalon['hasta'] + 0.001) {
                return max($bultos, $escalon['lugares']);
            }
        }

        return self::TODO;
    }

    public static function lugaresDe(Package $paquete, ?array $config = null): int|string
    {
        return self::lugares($paquete->costo_almacenaje, $paquete->bultos, $config);
    }

    // ── Cómo está el mueble ───────────────────────────────────────────────────────────────────────

    /**
     * Cómo está cada casillero y cada otro lugar ahora, en el orden de llenado (los otros lugares al final).
     * Se cuenta con los paquetes pendientes que dicen ese casillero, también los que van en ruta y los que vienen en
     * camino de otra sucursal (ya lo tienen reservado), en una sola consulta. Lo pendiente que dice algo que no es del mueble ("LOCAL 25") va en "fuera".
     *
     * @return array{casilleros: array<string, array{codigo: string, tipo: string, fila: ?string, columna: ?int, capacidad: ?int, usados: int, activo: bool, marcado: bool, marcado_at: mixed, marcado_por: ?string, lleno: bool, paquetes: array<int, int>, en_ruta: array<int, int>}>, fuera: array<int, array{id: int, codigo: string, ubicacion: string}>}
     */
    public static function estado(?array $config = null): array
    {
        $config ??= self::config();

        $filas = $config['orden_filas'];
        $casilleros = Casillero::query()->with('marcadoPor:id,name')->get()
            ->sortBy(function (Casillero $c) use ($filas, $config): array {
                // Los otros lugares al final, en el orden en que se escribieron: el primero es el que se propone
                if ($c->esOtroLugar()) {
                    return [1, $c->orden ?? 1000, $c->codigo];
                }

                $fila = array_search($c->fila, $filas, true);
                // Una fila que no está en el orden elegido va después de las que sí, en orden alfabético
                $fila = $fila === false ? 100 + ord((string) $c->fila) : $fila;

                return [0, $fila * 1000 + ($config['columnas_desde'] === 'fin' ? -$c->columna : $c->columna), $c->codigo];
            })
            ->values();

        $paquetes = Package::query()->deLaOficina()
            ->conLugar()
            ->whereNotNull('ubicacion')
            ->where('ubicacion', '!=', '')
            ->get(['id', 'codigo', 'estado', 'ubicacion', 'costo_almacenaje', 'bultos', 'domicilio', 'domicilio_estado']);

        $porCodigo = $paquetes->groupBy(fn (Package $p): string => (string) self::normalizar($p->ubicacion));
        // Lo voluminoso pide un casillero vacío donde entre al menos lo más grande de las tarifas (un contenedor): no
        // va a uno de 1 lugar, donde un contenedor no entra
        $grande = (int) collect($config['tarifas'])->max('lugares');
        $resultado = [];

        foreach ($casilleros as $c) {
            $adentro = $porCodigo->get($c->codigo, collect());
            $capacidad = $c->esOtroLugar() ? null : ($c->lugares ?: $config['lugares']);
            $usados = 0;

            foreach ($adentro as $p) {
                $lugares = self::lugaresDe($p, $config);
                $usados += $lugares === self::TODO ? (int) $capacidad : $lugares;
            }

            $ids = $adentro->pluck('id')->map(fn ($id): int => (int) $id)->all();
            // La marca vale mientras sigan aquí todos los que había al marcarla (mira la descripción de arriba)
            $marcado = ! $c->esOtroLugar() && $c->llena_at !== null
                && array_diff(array_map('intval', (array) $c->llena_con), $ids) === [];

            $resultado[$c->codigo] = [
                'codigo' => $c->codigo,
                'tipo' => $c->tipo,
                'fila' => $c->fila,
                'columna' => $c->columna,
                'capacidad' => $capacidad,
                'usados' => $usados,
                'activo' => (bool) $c->activo,
                'marcado' => $marcado,
                'marcado_at' => $marcado ? $c->llena_at : null,
                'marcado_por' => $marcado ? $c->marcadoPor?->name : null,
                'lleno' => ! $c->esOtroLugar() && ($marcado || $usados >= (int) $capacidad),
                'aguanta_todo' => ! $c->esOtroLugar() && (int) $capacidad >= $grande,
                // Una marca sin paquetes no se quita sola: hace falta "Tiene lugar" (los textos lo dicen)
                'marcado_sin_paquetes' => $marcado && (array) $c->llena_con === [],
                'paquetes' => $ids,
                'en_ruta' => $adentro->filter(fn (Package $p): bool => self::vaEnRuta($p))->pluck('id')->map(fn ($id): int => (int) $id)->values()->all(),
                // Lo que viene de otra sucursal (App\Services\Traslados): su lugar lo espera, pero todavía no está
                'por_llegar' => $adentro->filter(fn (Package $p): bool => $p->enCamino())->pluck('id')->map(fn ($id): int => (int) $id)->values()->all(),
            ];
        }

        $fuera = $paquetes
            // Las devoluciones a la vendedora esperan en su propio lugar, fuera del mueble (App\Services\DevolucionesVendedora)
            ->reject(fn (Package $p): bool => isset($resultado[self::normalizar($p->ubicacion)])
                || self::normalizar($p->ubicacion) === \App\Services\DevolucionesVendedora::LUGAR)
            ->map(fn (Package $p): array => ['id' => (int) $p->id, 'codigo' => (string) $p->codigo, 'ubicacion' => (string) $p->ubicacion])
            ->values()
            ->all();

        return ['casilleros' => $resultado, 'fuera' => $fuera];
    }

    /** "PISO", "PISO y MESA", "B1, PISO y MESA" */
    public static function enLista(array $partes): string
    {
        $partes = array_values($partes);
        $ultimo = array_pop($partes);

        return $partes === [] ? (string) $ultimo : implode(', ', $partes) . ' y ' . $ultimo;
    }

    /** El paquete salió con el repartidor: no está en su casillero, pero su lugar lo espera. */
    public static function vaEnRuta(Package $paquete): bool
    {
        return (bool) $paquete->domicilio && $paquete->domicilio_estado === 'en_ruta';
    }

    /**
     * Los casilleros donde ya espera algo de cada destinatario (sin contar lo que va en ruta: ese no está ahí).
     *
     * @param  array<int, string|null>  $celulares  como se escribieron (70000001) o como se guardan (+59170000001)
     * @return array<string, array<int, string>>  celular normalizado => casilleros
     */
    public static function delDestinatario(array $celulares, array $casilleros): array
    {
        $celulares = collect($celulares)->map(fn ($c): ?string => Telefono::normalizar($c))->filter()->unique()->values()->all();

        if ($celulares === []) {
            return [];
        }

        return Package::query()->deLaOficina()
            ->conLugar()
            ->whereIn('destinatario_telefono', $celulares)
            ->whereNotNull('ubicacion')
            ->orderBy('id')
            ->get(['id', 'destinatario_telefono', 'ubicacion', 'domicilio', 'domicilio_estado'])
            ->reject(fn (Package $p): bool => self::vaEnRuta($p))
            ->groupBy('destinatario_telefono')
            ->map(fn ($paquetes) => $paquetes
                ->map(fn (Package $p): ?string => self::normalizar($p->ubicacion))
                ->filter(fn (?string $codigo): bool => ($casilleros[$codigo]['tipo'] ?? null) === Casillero::CASILLERO)
                ->unique()
                ->values()
                ->all())
            ->all();
    }

    // ── El reparto de un recibo ───────────────────────────────────────────────────────────────────

    /**
     * Qué casillero le toca a cada paquete de un recibo, en el orden del formulario. No toca la base: recibe cómo
     * está el mueble (estado()['casilleros']) y dónde espera algo de cada destinatario (delDestinatario()).
     *
     * Cada paquete trae su celular, lo que ocupa (lugares()) y lo elegido: AUTOMATICO (o null), o un casillero. Puede
     * traer también "evitar": los casilleros que ya no usa (en el registro, "Está lleno" vale desde el paquete donde se
     * tocó: los de antes del recibo se quedan donde iban). Lo elegido a mano se respeta, aunque esté lleno, y los que
     * siguen del recibo van ahí mientras entren.
     *
     * Motivos: elegido (a mano, del mueble), escrito (a mano, algo que no es del mueble), destinatario, recibo,
     * libre (el primero con lugar), otro (no entra en ninguno: PISO) y sin_lugar (no hay ni otro lugar).
     *
     * @param  array<int|string, array{telefono: ?string, lugares: int|string, elegido: ?string}>  $paquetes
     * @param  array<string, array<string, mixed>>  $casilleros
     * @param  array<string, array<int, string>>  $delDestinatario
     * @return array<int|string, array{codigo: ?string, motivo: string, usados: ?int, capacidad: ?int, lleno: bool}>
     */
    public static function repartir(array $paquetes, array $casilleros, array $delDestinatario = []): array
    {
        $usados = array_map(fn (array $c): int => (int) $c['usados'], $casilleros);
        $otro = collect($casilleros)->first(fn (array $c): bool => $c['tipo'] === Casillero::OTRO && $c['activo'])['codigo'] ?? null;
        $delRecibo = null;
        $enEsteRecibo = [];
        $resultado = [];

        $cabe = function (?string $codigo, int|string $lugares) use (&$usados, $casilleros): bool {
            $c = $codigo !== null ? ($casilleros[$codigo] ?? null) : null;

            if ($c === null || $c['tipo'] !== Casillero::CASILLERO || ! $c['activo'] || $c['marcado']) {
                return false;
            }

            return $lugares === self::TODO
                ? $usados[$codigo] === 0 && ($c['aguanta_todo'] ?? true)
                : $usados[$codigo] + $lugares <= (int) $c['capacidad'];
        };

        $ocupar = function (string $codigo, int|string $lugares) use (&$usados, $casilleros): void {
            if (($casilleros[$codigo]['tipo'] ?? null) === Casillero::CASILLERO) {
                $usados[$codigo] += $lugares === self::TODO ? (int) $casilleros[$codigo]['capacidad'] : $lugares;
            }
        };

        // Lo elegido a mano va primero: lo automático se acomoda alrededor. Si no, un paquete de antes en el recibo
        // podía llenar el casillero que se eligió a mano para uno de después
        $fijos = [];

        foreach ($paquetes as $clave => $paquete) {
            $elegido = $paquete['elegido'] ?? null;
            $codigo = $elegido !== null && $elegido !== self::AUTOMATICO ? self::normalizar($elegido) : null;

            if ($codigo !== null && isset($casilleros[$codigo])) {
                $ocupar($codigo, $paquete['lugares']);
                $fijos[$clave] = $codigo;
            }
        }

        foreach ($paquetes as $clave => $paquete) {
            $lugares = $paquete['lugares'];
            $celular = Telefono::normalizar($paquete['telefono'] ?? null);
            $elegido = $paquete['elegido'] ?? null;
            $evitar = (array) ($paquete['evitar'] ?? []);
            $sirve = fn (?string $codigo): bool => ! in_array($codigo, $evitar, true) && $cabe($codigo, $lugares);
            $codigo = null;

            if ($elegido !== null && $elegido !== self::AUTOMATICO && ($codigo = self::normalizar($elegido)) !== null) {
                $motivo = isset($casilleros[$codigo]) ? 'elegido' : 'escrito';
            } else {
                $codigo = null;
                $motivo = 'sin_lugar';
                $suyos = array_values(array_unique([...($delDestinatario[$celular] ?? []), ...($enEsteRecibo[$celular] ?? [])]));

                foreach ($suyos as $suyo) {
                    if ($sirve($suyo)) {
                        [$codigo, $motivo] = [$suyo, 'destinatario'];
                        break;
                    }
                }

                if ($codigo === null && $sirve($delRecibo)) {
                    [$codigo, $motivo] = [$delRecibo, 'recibo'];
                }

                if ($codigo === null) {
                    foreach (array_keys($casilleros) as $libre) {
                        if ($sirve($libre)) {
                            [$codigo, $motivo] = [$libre, 'libre'];
                            break;
                        }
                    }
                }

                if ($codigo === null && $otro !== null) {
                    [$codigo, $motivo] = [$otro, 'otro'];
                }
            }

            if ($codigo !== null && in_array($motivo, ['elegido', 'destinatario', 'recibo', 'libre', 'otro'], true)) {
                // Lo elegido ya ocupó su lugar arriba
                if (! isset($fijos[$clave])) {
                    $ocupar($codigo, $lugares);
                }

                if ($casilleros[$codigo]['tipo'] === Casillero::CASILLERO) {
                    $delRecibo = $codigo;

                    if ($celular !== null) {
                        $enEsteRecibo[$celular][] = $codigo;
                    }
                }
            }

            $c = $codigo !== null ? ($casilleros[$codigo] ?? null) : null;
            $esCasillero = ($c['tipo'] ?? null) === Casillero::CASILLERO;

            $resultado[$clave] = [
                'codigo' => $codigo,
                'motivo' => $motivo,
                'usados' => $esCasillero ? $usados[$codigo] : null,
                'capacidad' => $esCasillero ? (int) $c['capacidad'] : null,
                // Elegido a mano en uno que ya estaba lleno (o que con este se pasa): se avisa, no se impide
                'lleno' => $esCasillero && ($c['marcado'] || ! $c['activo'] || in_array($codigo, $evitar, true) || $usados[$codigo] > (int) $c['capacidad']),
                'ya_lleno' => $esCasillero && ($c['marcado'] || ! $c['activo'] || in_array($codigo, $evitar, true) || $usados[$codigo] - ($lugares === self::TODO ? (int) $c['capacidad'] : $lugares) >= (int) $c['capacidad']),
            ];
        }

        return $resultado;
    }

    /**
     * Por qué va ahí, en palabras: "Va a B4, junto a su otro paquete. Con este, 4 de 5."
     *
     * @param  array{codigo: ?string, motivo: string, usados: ?int, capacidad: ?int, lleno: bool}  $reparto
     */
    public static function porQue(array $reparto, int|string $lugares): string
    {
        $codigo = (string) $reparto['codigo'];

        $texto = match ($reparto['motivo']) {
            'destinatario' => "Va a {$codigo}, junto a su otro paquete.",
            'recibo' => "Va a {$codigo}, con el paquete anterior de este recibo.",
            'libre' => "Va a {$codigo}, el primero con lugar.",
            'otro' => $lugares === self::TODO
                ? "Es voluminoso y no queda un casillero vacío: va a {$codigo}."
                : "No entra en ningún casillero: va a {$codigo}.",
            'elegido' => match (true) {
                ! $reparto['lleno'] => 'Lo elegiste tú.',
                ($reparto['ya_lleno'] ?? true) => "Lo elegiste tú. Fíjate que entre: {$codigo} ya está lleno.",
                default => "Lo elegiste tú. Fíjate que entre: con este, {$codigo} se pasa.",
            },
            'escrito' => "«{$codigo}» no es un casillero del mueble.",
            default => 'No queda lugar en los casilleros. Elige uno de la lista.',
        };

        if ($reparto['capacidad'] !== null && in_array($reparto['motivo'], ['destinatario', 'recibo', 'libre', 'elegido'], true)) {
            $texto .= $lugares === self::TODO
                ? ' Ocupa el casillero entero.'
                : ' Con este, ' . $reparto['usados'] . ' de ' . $reparto['capacidad'] . '.';
        }

        return $texto;
    }

    /**
     * Las opciones de la lista de un paquete: arriba, "Automático: B4"; después cada casillero en el orden de llenado,
     * con cuánto le queda ("B4 · quedan 2", "A1 · lleno": los llenos se pueden elegir igual, manda lo que de verdad
     * se hizo), y al final los otros lugares. Los apartados con "No usar" no se ofrecen. $usados: cómo quedó cada
     * casillero sin contar este paquete.
     *
     * Siempre en el mismo orden, aunque se llenen: la lista nativa del navegador se queda con el puesto elegido, y si
     * las opciones se movieran mostraría un casillero y se guardaría otro.
     *
     * @param  array<string, array<string, mixed>>  $casilleros
     * @param  array<string, int>  $usados
     * @return array<string, string>
     */
    public static function opciones(array $casilleros, array $usados, ?string $automatico): array
    {
        $delMueble = $otros = [];

        foreach ($casilleros as $codigo => $c) {
            if (! $c['activo']) {
                continue;
            }

            if ($c['tipo'] === Casillero::OTRO) {
                $otros[$codigo] = $codigo;

                continue;
            }

            $libres = (int) $c['capacidad'] - ($usados[$codigo] ?? $c['usados']);
            $delMueble[$codigo] = $codigo . ' · ' . match (true) {
                $c['marcado'] || $libres <= 0 => 'lleno',
                $libres >= (int) $c['capacidad'] => 'vacío',
                $libres === 1 => 'queda 1',
                default => "quedan {$libres}",
            };
        }

        return [self::AUTOMATICO => $automatico !== null ? "Automático: {$automatico}" : 'Automático'] + $delMueble + $otros;
    }

    /**
     * "Guárdalos: B4 → María · C8 → Juan y Pedro", para el aviso de después de registrar.
     *
     * @param  array<int, array{codigo: ?string, nombre: string}>  $paquetes
     */
    public static function dondeGuardarlos(array $paquetes): string
    {
        $porCasillero = [];

        foreach ($paquetes as $p) {
            $porCasillero[(string) $p['codigo']][] = trim((string) strtok((string) $p['nombre'], ' ')) ?: 'Sin nombre';
        }

        $partes = [];

        foreach ($porCasillero as $codigo => $nombres) {
            $nombres = array_values(array_unique($nombres));
            $ultimo = array_pop($nombres);
            $partes[] = ($codigo !== '' ? $codigo : '—') . ' → ' . ($nombres !== [] ? implode(', ', $nombres) . ' y ' . $ultimo : $ultimo);
        }

        return (count($paquetes) === 1 ? 'Guárdalo: ' : 'Guárdalos: ') . implode(' · ', $partes);
    }

    // ── Lo que se cambia ──────────────────────────────────────────────────────────────────────────

    /**
     * Hace $hacer con el mueble "en fila": si dos personas registran o mueven paquetes a la vez, la segunda espera
     * un instante y ve lo que guardó la primera, y nadie se lleva el mismo último lugar. Si la espera se alarga (o
     * la caché no sabe de candados), sigue igual: un registro no se traba por esto.
     *
     * El candado va por fuera de la transacción: así, cuando la transacción lee por primera vez, la anterior ya
     * terminó y se ve lo que guardó (en MySQL, una transacción ve la base como estaba en su primera lectura).
     */
    public static function enFila(callable $hacer): mixed
    {
        if (! Cache::getStore() instanceof LockProvider) {
            return $hacer();
        }

        try {
            // Uno por oficina: dos sucursales registrando a la vez no se esperan entre sí (el de la principal sigue con
            // su nombre de siempre, como sus ajustes)
            return Cache::lock(str_replace(self::AJUSTE, self::CANDADO, self::claveAjuste()), 20)->block((int) config('encarbox.casilleros.espera', 8), $hacer);
        } catch (LockTimeoutException) {
            return $hacer();
        }
    }

    /**
     * enFila con los muebles de varias oficinas a la vez: un recibo con paquetes que se quedan y otros que viajan a otra
     * sucursal reparte casilleros en las dos (App\Services\Traslados). Siempre en el mismo orden, para que dos registros
     * cruzados no se esperen el uno al otro.
     *
     * @param  array<int, int|null>  $oficinas
     */
    public static function enFilaDe(array $oficinas, callable $hacer): mixed
    {
        $oficinas = array_values(array_unique(array_filter($oficinas)));
        sort($oficinas);
        $primera = array_shift($oficinas);

        return $primera === null
            ? $hacer()
            : Sucursales::conOficina($primera, fn (): mixed => self::enFila(fn (): mixed => self::enFilaDe($oficinas, $hacer)));
    }

    /** El casillero que le tocaría a este paquete en la oficina de ahora: junto a otro suyo, o el primero con lugar. */
    public static function sugerirPara(Package $paquete): ?string
    {
        $config = self::config();
        $estado = self::estado($config)['casilleros'];

        return self::repartir(
            [['telefono' => $paquete->destinatario_telefono, 'lugares' => self::lugaresDe($paquete, $config), 'elegido' => null]],
            $estado,
            self::delDestinatario([$paquete->destinatario_telefono], $estado),
        )[0]['codigo'];
    }

    /**
     * "Está lleno": marca el casillero y anota qué paquetes había adentro (no los que van en ruta). False si no
     * es un casillero del mueble.
     */
    public static function marcarLleno(string $codigo, ?User $quien = null): bool
    {
        return (bool) self::enFila(fn (): bool => self::marcar($codigo, $quien));
    }

    /**
     * Lo de marcarLleno, sin hacer fila: para usarlo dentro de otra operación que ya la hizo (cambiar(), y el registro
     * al guardar un "Está lleno", con los paquetes del recibo ya adentro).
     */
    public static function marcar(string $codigo, ?User $quien = null): bool
    {
        $casillero = Casillero::query()->where('codigo', $codigo)->where('tipo', Casillero::CASILLERO)->first();

        if ($casillero === null) {
            return false;
        }

        $estado = self::estado()['casilleros'][$codigo];

        $casillero->forceFill([
            'llena_con' => array_values(array_diff($estado['paquetes'], $estado['en_ruta'], $estado['por_llegar'])),
            'llena_at' => now(),
            'llena_por' => ($quien ?? auth()->user())?->getKey(),
        ])->save();

        return true;
    }

    /**
     * Cuándo vuelve a ofrecerse un casillero marcado lleno, en palabras: solo, cuando sale uno de sus paquetes; o, si
     * se marcó sin paquetes en el sistema, recién con "Tiene lugar".
     */
    public static function cuandoSeQuita(bool $sinPaquetes): string
    {
        return $sinPaquetes
            ? 'No tiene paquetes en el sistema: queda lleno hasta que toques «Tiene lugar», en Casilleros.'
            : 'Vuelve a tener lugar cuando salga uno de sus paquetes.';
    }

    /** "Tiene lugar": quita la marca de lleno. False si no estaba marcado (o no existe). */
    public static function tieneLugar(string $codigo): bool
    {
        return Casillero::query()
            ->where('codigo', $codigo)
            ->whereNotNull('llena_at')
            ->update(['llena_con' => null, 'llena_at' => null, 'llena_por' => null]) > 0;
    }

    /**
     * "Cambiar casillero": pasa el paquete a otro casillero (o a otro lugar) y lo anota en la bitácora. Con
     * $anteriorLleno, el de antes queda marcado lleno: primero sale el paquete y después se marca, porque al revés
     * la marca se quitaría sola en el acto (salió uno de los que había). No toca updated_at: Mi ruta lo mira para
     * saber si un "No estaba" es de hoy.
     *
     * @return array{antes: ?string, despues: string}
     */
    public static function cambiar(Package $paquete, string $nuevo, bool $anteriorLleno = false, ?User $quien = null): array
    {
        return self::enFila(function () use ($paquete, $nuevo, $anteriorLleno, $quien): array {
            $codigo = self::normalizar($nuevo);
            $estado = self::estado()['casilleros'];

            if ($codigo === null || ! isset($estado[$codigo]) || ! $estado[$codigo]['activo']) {
                throw new InvalidArgumentException('Elige un casillero de la lista.');
            }

            $paquete->refresh();
            $antes = $paquete->ubicacion;

            if ($paquete->estado !== 'pendiente') {
                throw new InvalidArgumentException('Este paquete ya no espera en la oficina.');
            }

            if (self::normalizar($antes) === $codigo) {
                return ['antes' => $antes, 'despues' => $codigo];
            }

            // Revisa y cambia en una sola consulta: si justo lo estaban entregando, no se cambia uno ya entregado
            $cambiados = DB::table($paquete->getTable())
                ->where('id', $paquete->getKey())
                ->where('estado', 'pendiente')
                ->update(['ubicacion' => $codigo]);

            if ($cambiados === 0) {
                throw new InvalidArgumentException('Este paquete ya no espera en la oficina.');
            }

            $paquete->ubicacion = $codigo;
            $paquete->syncOriginalAttribute('ubicacion');

            $anterior = self::normalizar($antes);

            if ($anteriorLleno && $anterior !== null && ($estado[$anterior]['tipo'] ?? null) === Casillero::CASILLERO) {
                self::marcar($anterior, $quien);
            }

            Bitacora::anotar('paquetes', 'Cambió el casillero del paquete ' . $paquete->codigo, $paquete, [
                Bitacora::cambio('Casillero', $antes, $codigo),
            ]);

            return ['antes' => $antes, 'despues' => $codigo];
        });
    }

    /**
     * Lo de un casillero: sus lugares (null: los de todos) y "No usar". Solo administradores; queda en la bitácora.
     * El último otro lugar que se usa no se aparta: sin él, lo que no entra en ningún casillero no tendría adónde ir.
     */
    public static function ajustarCasillero(string $codigo, ?int $lugares, bool $activo): void
    {
        $casillero = Casillero::query()->where('codigo', $codigo)->firstOrFail();
        $lugares = $lugares !== null ? max(1, min(self::MAX_LUGARES, $lugares)) : null;

        if ($casillero->esOtroLugar() && $casillero->activo && ! $activo
            && ! Casillero::query()->where('tipo', Casillero::OTRO)->where('activo', true)->whereKeyNot($casillero->getKey())->exists()) {
            throw new InvalidArgumentException("{$codigo} es el único otro lugar: hace falta uno para lo que no entra en ningún casillero. Para apartarlo, suma otro con «Cambiar el mueble».");
        }
        $todos = self::config()['lugares'];
        $antes = [$casillero->lugares, (bool) $casillero->activo];

        $casillero->forceFill(['lugares' => $casillero->esOtroLugar() ? null : $lugares, 'activo' => $activo])->save();

        $cambios = [];

        if (! $casillero->esOtroLugar() && $antes[0] !== $casillero->lugares) {
            $cambios[] = Bitacora::cambio('Lugares', $antes[0] ?? "{$todos} (los de todos)", $casillero->lugares ?? "{$todos} (los de todos)");
        }

        if ($antes[1] !== (bool) $casillero->activo) {
            $cambios[] = Bitacora::cambio('Se usa', $antes[1], (bool) $casillero->activo);
        }

        if ($cambios !== []) {
            Bitacora::anotar('ajustes', 'Cambió el casillero ' . $codigo, null, $cambios);
        }
    }

    // ── Armar el mueble ───────────────────────────────────────────────────────────────────────────

    /**
     * Qué haría "Armar" (o un cambio del mueble) con estas filas, columnas y otros lugares, sin tocar nada.
     *
     * @param  array{filas: mixed, columnas: mixed, otros: mixed}  $forma
     * @return array{codigos: array<int, string>, crear: array<int, string>, quitar: array<int, string>, ocupados: array<int, string>, reconocidos: array<int, array{codigo: string, antes: string, despues: string}>, fuera: array<int, array{codigo: string, ubicacion: string}>}
     */
    public static function vistaPrevia(array $forma): array
    {
        $deseados = self::codigos($forma);
        $existentes = Casillero::query()->pluck('codigo')->all();

        // Los otros lugares que quedan en uso, en el orden escrito: los nuevos y los que no están en «No usar». Tiene que
        // quedar uno: es adonde va lo que no entra en ningún casillero
        $otros = self::otrosLugares($forma['otros'] ?? []);
        $apartados = Casillero::query()->where('tipo', Casillero::OTRO)->where('activo', false)->pluck('codigo')->all();
        $otrosEnUso = array_values(array_diff($otros, $apartados));

        if ($otrosEnUso === []) {
            throw new InvalidArgumentException(self::enLista($otros) . (count($otros) === 1 ? ' está' : ' están')
                . ' en «No usar»: actívalo antes de quitar los demás otros lugares. Hace falta uno en uso para lo que no entra en ningún casillero.');
        }

        $quitar = array_values(array_diff($existentes, $deseados));
        // En el orden del mueble (G1, G2… G10) y no en el de la base, que puede venir por orden alfabético (G1, G10, G2…)
        sort($quitar, SORT_NATURAL);

        $pendientes = Package::query()->deLaOficina()
            ->conLugar()
            ->whereNotNull('ubicacion')
            ->where('ubicacion', '!=', '')
            ->orderBy('id')
            ->get(['id', 'codigo', 'ubicacion']);

        $reconocidos = [];
        $fuera = [];
        $usadosPorCodigo = [];

        foreach ($pendientes as $p) {
            $codigo = (string) self::normalizar($p->ubicacion);
            $usadosPorCodigo[$codigo] = true;

            if (in_array($codigo, $deseados, true)) {
                if ($codigo !== $p->ubicacion) {
                    $reconocidos[] = ['codigo' => (string) $p->codigo, 'antes' => (string) $p->ubicacion, 'despues' => $codigo];
                }
            } else {
                $fuera[] = ['codigo' => (string) $p->codigo, 'ubicacion' => (string) $p->ubicacion];
            }
        }

        return [
            'codigos' => $deseados,
            'crear' => array_values(array_diff($deseados, $existentes)),
            'quitar' => array_values(array_filter($quitar, fn (string $c): bool => ! isset($usadosPorCodigo[$c]))),
            // Lo que se quitaría pero tiene paquetes adentro: primero hay que sacarlos
            'ocupados' => array_values(array_filter($quitar, fn (string $c): bool => isset($usadosPorCodigo[$c]))),
            'reconocidos' => $reconocidos,
            'fuera' => $fuera,
            'otros_en_uso' => $otrosEnUso,
        ];
    }

    /**
     * Los códigos que tendría el mueble: cada fila con sus columnas (A1…G13) y los otros lugares.
     *
     * @param  array{filas: mixed, columnas: mixed, otros: mixed}  $forma
     * @return array<int, string>
     */
    public static function codigos(array $forma): array
    {
        $filas = self::letras($forma['filas'] ?? []);
        $columnas = (int) ($forma['columnas'] ?? 0);

        if ($filas === [] || count($filas) > self::MAX_FILAS) {
            throw new InvalidArgumentException('Escribe las letras de las filas, por ejemplo: A B C D E F G.');
        }

        if ($columnas < 1 || $columnas > self::MAX_COLUMNAS) {
            throw new InvalidArgumentException('Las columnas van de 1 a ' . self::MAX_COLUMNAS . '.');
        }

        $otros = self::otrosLugares($forma['otros'] ?? []);

        if ($otros === []) {
            throw new InvalidArgumentException('Hace falta al menos un otro lugar (por ejemplo, PISO) para lo que no entra en ningún casillero.');
        }

        $codigos = [];

        foreach ($filas as $fila) {
            for ($columna = 1; $columna <= $columnas; $columna++) {
                $codigos[] = $fila . $columna;
            }
        }

        return [...$codigos, ...$otros];
    }

    /**
     * Los nombres de los otros lugares, bien escritos: en mayúsculas, de hasta 12 letras y sin forma de casillero.
     *
     * @return array<int, string>
     */
    public static function otrosLugares(mixed $otros): array
    {
        if (is_string($otros)) {
            $otros = preg_split('/[,;\n]+/', $otros) ?: [];
        }

        $nombres = collect(is_array($otros) ? $otros : [])
            ->map(fn ($nombre): ?string => self::normalizar((string) $nombre))
            ->filter()
            ->unique()
            ->values();

        foreach ($nombres as $nombre) {
            if (mb_strlen($nombre) > self::MAX_NOMBRE) {
                throw new InvalidArgumentException("«{$nombre}» es muy largo para el talón: hasta " . self::MAX_NOMBRE . ' letras.');
            }

            if (self::esCodigoDeCasillero($nombre)) {
                throw new InvalidArgumentException("«{$nombre}» parece un casillero: ponle otro nombre al otro lugar.");
            }
        }

        return $nombres->all();
    }

    /**
     * Arma el mueble (o lo cambia): crea los casilleros que faltan, quita los que sobran si están vacíos y pasa a
     * su forma el casillero de lo que espera ("B-12" pasa a B12, sin tocar updated_at). Si un casillero que sobra
     * tiene paquetes, no hace nada y lo dice. La primera vez enciende el casillero automático. Queda en la bitácora.
     *
     * @param  array{filas: mixed, columnas: mixed, otros: mixed}  $forma
     * @return array{crear: array<int, string>, quitar: array<int, string>, reconocidos: array<int, array{codigo: string, antes: string, despues: string}>, fuera: array<int, array{codigo: string, ubicacion: string}>, igual: bool}
     */
    public static function armar(array $forma): array
    {
        return self::enFila(function () use ($forma): array {
            $primeraVez = ! self::armados();
            $previa = self::vistaPrevia($forma);

            if ($previa['ocupados'] !== []) {
                throw new InvalidArgumentException('Antes de quitarlos, saca los paquetes de ' . implode(', ', $previa['ocupados']) . ' (con «Cambiar casillero»).');
            }

            $filas = self::letras($forma['filas']);
            $otros = self::otrosLugares($forma['otros'] ?? []);
            $otrosAntes = self::forma()['otros'];
            $config = self::config();
            $orden = $config['orden_filas'] === [] ? $filas : array_values(array_intersect($config['orden_filas'], $filas));
            // Las filas nuevas van al final del orden de llenado, hasta que alguien lo cambie
            $orden = [...$orden, ...array_values(array_diff($filas, $orden))];

            // Guardar sin cambiar nada no guarda ni anota nada (como los demás ajustes)
            if (! $primeraVez && $previa['crear'] === [] && $previa['quitar'] === [] && $previa['reconocidos'] === []
                && $otrosAntes === $otros && $orden === $config['orden_filas']) {
                return ['crear' => [], 'quitar' => [], 'reconocidos' => [], 'fuera' => $previa['fuera'], 'igual' => true];
            }

            DB::transaction(function () use ($previa, $otros) {
                foreach ($previa['crear'] as $codigo) {
                    $esOtro = in_array($codigo, $otros, true);
                    preg_match('/^([A-Z]{1,2})(\d+)$/', $codigo, $partes);

                    Casillero::query()->create([
                        'codigo' => $codigo,
                        'tipo' => $esOtro ? Casillero::OTRO : Casillero::CASILLERO,
                        'fila' => $esOtro ? null : $partes[1],
                        'columna' => $esOtro ? null : (int) $partes[2],
                        'activo' => true,
                    ]);
                }

                if ($previa['quitar'] !== []) {
                    Casillero::query()->whereIn('codigo', $previa['quitar'])->delete();
                }

                // El orden de los otros lugares, como se escribieron ("PISO, MESA"): el sistema propone el primero
                foreach ($otros as $puesto => $codigo) {
                    Casillero::query()->where('codigo', $codigo)->where('tipo', Casillero::OTRO)->update(['orden' => $puesto + 1]);
                }

                // Lo que espera, escrito a mano, pasa a su forma ("b-12" → B12) sin tocar updated_at
                foreach (Package::query()->deLaOficina()->conLugar()->whereNotNull('ubicacion')->get(['id', 'ubicacion']) as $p) {
                    $codigo = self::normalizar($p->ubicacion);

                    if ($codigo !== null && $codigo !== $p->ubicacion && in_array($codigo, $previa['codigos'], true)) {
                        DB::table($p->getTable())->where('id', $p->getKey())->update(['ubicacion' => $codigo]);
                    }
                }
            });

            Ajuste::guardar(self::claveAjuste(), array_replace($config, $primeraVez ? ['orden_filas' => $orden, 'encendido' => true] : ['orden_filas' => $orden]));

            Bitacora::anotar('ajustes', $primeraVez ? 'Armó los casilleros' : 'Cambió el mueble de casilleros', null, array_values(array_filter([
                Bitacora::dato('Filas', implode(', ', $filas)),
                Bitacora::dato('Columnas', (int) $forma['columnas']),
                ! $primeraVez && $otrosAntes !== $otros
                    ? Bitacora::cambio('Otros lugares', implode(', ', $otrosAntes), implode(', ', $otros))
                    : Bitacora::dato('Otros lugares', implode(', ', $otros)),
                $previa['crear'] !== [] ? Bitacora::dato('Casilleros nuevos', count($previa['crear'])) : null,
                $previa['quitar'] !== [] ? Bitacora::dato('Quitados', implode(', ', $previa['quitar'])) : null,
                $previa['reconocidos'] !== [] ? Bitacora::dato('Paquetes con el casillero escrito de otra forma, corregidos', count($previa['reconocidos'])) : null,
            ])));

            return array_intersect_key($previa, array_flip(['crear', 'quitar', 'reconocidos', 'fuera'])) + ['igual' => false];
        });
    }

    /** La forma del mueble de ahora: sus filas, cuántas columnas y sus otros lugares (para el formulario). */
    public static function forma(): array
    {
        $casilleros = Casillero::query()->get(['codigo', 'tipo', 'fila', 'columna', 'orden']);
        $base = (array) config('encarbox.casilleros');

        // Una sucursal sin mueble empieza con el de la principal, para cambiarlo a su medida (V4, 4d; Franz eligió 1A)
        $principal = Sucursales::idPrincipal();

        if ($casilleros->where('tipo', Casillero::CASILLERO)->isEmpty() && $principal !== null && Sucursales::deLaOficina() !== $principal) {
            $casilleros = Casillero::withoutGlobalScope(Casillero::FILTRO_SUCURSAL)
                ->where('sucursal_id', $principal)
                ->get(['codigo', 'tipo', 'fila', 'columna', 'orden']);
        }

        if ($casilleros->where('tipo', Casillero::CASILLERO)->isEmpty()) {
            return ['filas' => $base['filas'] ?? [], 'columnas' => (int) ($base['columnas'] ?? 13), 'otros' => $base['otros'] ?? ['PISO']];
        }

        return [
            'filas' => $casilleros->where('tipo', Casillero::CASILLERO)->pluck('fila')->unique()->sort()->values()->all(),
            'columnas' => (int) $casilleros->where('tipo', Casillero::CASILLERO)->max('columna'),
            'otros' => $casilleros->where('tipo', Casillero::OTRO)->sortBy(fn (Casillero $c): array => [$c->orden ?? 1000, $c->codigo])->pluck('codigo')->values()->all(),
        ];
    }
}
