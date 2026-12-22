<?php

namespace App\Services;

use App\Filament\Pages\Casilleros as PantallaCasilleros;
use App\Models\Casillero;
use App\Models\Inventario;
use App\Models\InventarioLectura;
use App\Models\Package;
use App\Models\User;
use App\Support\CodigoEscaneado;
use App\Support\Domicilio;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * El inventario de la oficina (28 de noviembre, a pedido de Franz): se elige qué se revisa (toda la oficina, una fila o
 * un casillero), se para frente a cada casillero y se escanean los talones de lo que hay ahí, uno detrás de otro. El
 * sistema dice en el momento qué está bien, qué está en otro casillero («el sistema decía C8», con «Pasar a B4»), qué
 * falta escanear y qué no debería estar en la oficina (entregado, en ruta, un talón que no es de ningún paquete). Al
 * terminar queda su resumen, con quién lo hizo y cuándo.
 *
 * Lo que eligió Franz, con las opciones recomendadas: lo hacen administradores y caja; «Pasar a B4» pregunta antes, con
 * «Reimprimir su talón» marcada, como «Cambiar casillero»; lo que falta solo se muestra (con «Ver el paquete» y
 * «Anotar incidencia»), sin anotar nada solo; y sin recordatorio: la pantalla dice cuándo se revisó cada fila.
 *
 * Nada cambia sin que alguien lo confirme: escanear solo anota lo leído. «Pasar a» es «Cambiar casillero», que ya
 * queda en la bitácora. Lo que va en ruta no se espera: no está en la oficina, aunque su lugar lo espere.
 */
final class Inventarios
{
    public const TODO = 'todo';

    public const FILA = 'fila';

    public const CASILLERO = 'casillero';

    public const ALCANCES = [
        self::TODO => 'Toda la oficina',
        self::FILA => 'Una fila',
        self::CASILLERO => 'Un casillero',
    ];

    /** Bien, en su casillero; en otro casillero; para revisar (no debería estar en la oficina). */
    public const OK = 'ok';

    public const OTRO = 'otro';

    public const REVISAR = 'revisar';

    /** Los inventarios terminados se guardan un año, como el registro de accesos. */
    public const DIAS_GUARDADOS = 365;

    // ── Empezar ───────────────────────────────────────────────────────────────────────────────────

    /** El inventario que esta persona tiene sin terminar, si tiene uno. */
    public static function abierto(?User $quien = null): ?Inventario
    {
        $quien ??= auth()->user();

        if ($quien === null) {
            return null;
        }

        return Inventario::query()
            ->whereNull('terminado_at')
            ->where('hecho_por', $quien->getKey())
            ->latest('id')
            ->first();
    }

    /**
     * Empieza un inventario. Sin el mueble armado, solo de toda la oficina: no hay casilleros que elegir. Una persona
     * tiene a lo sumo uno sin terminar; dos personas pueden hacer filas distintas a la vez.
     */
    public static function empezar(string $alcance, ?string $valor = null, ?User $quien = null): Inventario
    {
        $quien ??= auth()->user();

        if ($quien === null) {
            throw new InvalidArgumentException('Inicia sesión para hacer un inventario.');
        }

        if (! isset(self::ALCANCES[$alcance])) {
            throw new InvalidArgumentException('Elige qué vas a revisar.');
        }

        if (self::abierto($quien) !== null) {
            throw new InvalidArgumentException('Ya tienes un inventario sin terminar: síguelo o descártalo.');
        }

        $armados = Casilleros::armados();
        $estado = $armados ? Casilleros::estado()['casilleros'] : [];
        $valor = $alcance === self::TODO ? null : Casilleros::normalizar($valor);

        if ($alcance !== self::TODO && ! $armados) {
            throw new InvalidArgumentException('Sin el mueble armado, el inventario es de toda la oficina.');
        }

        if ($alcance === self::FILA && ! in_array($valor, self::filas($estado), true)) {
            throw new InvalidArgumentException('Elige una fila del mueble.');
        }

        if ($alcance === self::CASILLERO && ! isset($estado[$valor])) {
            throw new InvalidArgumentException('Elige un casillero del mueble.');
        }

        $inventario = new Inventario(['alcance' => $alcance, 'valor' => $valor, 'hecho_por' => $quien->getKey()]);
        $inventario->actual = self::casilleros($inventario, $estado)[0] ?? null;
        $inventario->save();

        return $inventario;
    }

    /** Descarta un inventario sin terminar (con lo escaneado): como si no se hubiera empezado. */
    public static function descartar(Inventario $inventario): void
    {
        if ($inventario->terminado()) {
            throw new InvalidArgumentException('Ese inventario ya se terminó: queda guardado.');
        }

        $inventario->delete();
    }

    // ── Qué se revisa ─────────────────────────────────────────────────────────────────────────────

    /**
     * Las filas del mueble, en el orden de la pared (A arriba). Los otros lugares (PISO, MESA) no son una fila: van como
     * casilleros sueltos, en «Toda la oficina» o uno por uno.
     *
     * @return array<int, string>
     */
    public static function filas(?array $estado = null): array
    {
        $estado ??= Casilleros::armados() ? Casilleros::estado()['casilleros'] : [];

        return collect($estado)
            ->where('tipo', Casillero::CASILLERO)
            ->pluck('fila')
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Los casilleros que revisa, en el orden en que se recorren: por fila y por columna, como en la pared, y los otros
     * lugares al final. Uno apartado con «No usar» entra solo si tiene paquetes: con nada adentro, no hay qué revisar.
     * Sin el mueble armado, ninguno.
     *
     * @return array<int, string>
     */
    public static function casilleros(Inventario $inventario, ?array $estado = null): array
    {
        if ($inventario->alcance === self::CASILLERO) {
            return [(string) $inventario->valor];
        }

        $estado ??= Casilleros::armados() ? Casilleros::estado()['casilleros'] : [];

        return collect($estado)
            ->filter(fn (array $c): bool => $c['activo'] || $c['paquetes'] !== [])
            ->filter(fn (array $c): bool => $inventario->alcance === self::TODO
                || ($c['tipo'] === Casillero::CASILLERO && $c['fila'] === $inventario->valor))
            ->sortBy(fn (array $c): array => [
                $c['tipo'] === Casillero::CASILLERO ? 0 : 1,
                $c['tipo'] === Casillero::CASILLERO ? (string) $c['fila'] : '',
                $c['tipo'] === Casillero::CASILLERO ? (int) $c['columna'] : 0,
            ])
            ->keys()
            ->map(fn ($codigo): string => (string) $codigo)
            ->values()
            ->all();
    }

    /**
     * Lo que se espera encontrar: los paquetes que esperan en la oficina (pendientes y que no van en ruta) en los
     * casilleros que se revisan. En «Toda la oficina», todos, también los que no tienen un casillero del mueble
     * («Estante 2», o sin casillero): están en algún lado.
     *
     * @return Collection<int, Package>
     */
    public static function esperados(Inventario $inventario, ?array $casilleros = null): Collection
    {
        $casilleros ??= self::casilleros($inventario);

        return Package::query()->deLaOficina()
            ->where('estado', 'pendiente')
            ->orderBy('id')
            ->get(['id', 'codigo', 'destinatario_nombre', 'ubicacion', 'domicilio', 'domicilio_estado', 'bultos', 'created_at'])
            ->reject(fn (Package $p): bool => Casilleros::vaEnRuta($p))
            ->filter(fn (Package $p): bool => $inventario->alcance === self::TODO
                || in_array(Casilleros::normalizar($p->ubicacion), $casilleros, true))
            ->values();
    }

    // ── Escanear ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Lo que se leyó frente a un casillero. Anota la lectura y dice qué es, para mostrarlo en el momento:
     * ['resultado' => ok|otro|revisar|repetido|ajeno, 'mensaje' => '…', 'paquete' => id|null].
     *
     * La cámara entrega el QR entero (CodigoEscaneado::leerQr); un lector USB, lo que escribió, con la tolerancia del
     * buscador de Entregar paquete (CodigoEscaneado::leer). Un QR que no es de Encarbox no se anota.
     */
    public static function leer(Inventario $inventario, string $texto, ?string $casillero, bool $desdeTeclado = false): array
    {
        if ($inventario->terminado()) {
            throw new InvalidArgumentException('Ese inventario ya se terminó.');
        }

        $casillero = Casilleros::normalizar($casillero);
        $casilleros = self::casilleros($inventario);

        // Con el mueble armado, cada lectura va en un casillero de los que se revisan; sin él, en ninguno
        if ($casilleros === [] ? $casillero !== null : ! in_array($casillero, $casilleros, true)) {
            throw new InvalidArgumentException('Elige el casillero donde estás.');
        }

        $leido = $desdeTeclado ? CodigoEscaneado::leer($texto) : CodigoEscaneado::leerQr($texto);

        if ($leido === null) {
            return ['resultado' => 'ajeno', 'mensaje' => 'Ese QR no es de un talón de Encarbox.', 'paquete' => null];
        }

        $paquete = isset($leido['codigo'])
            ? Package::query()->deLaOficina()->where('codigo', $leido['codigo'])->first()
            : Package::query()->deLaOficina()->find($leido['referencia']);

        // Lo leído, como se escribe: «REF-0018» con sus ceros (el talón dice #0018)
        $escrito = isset($leido['referencia']) ? 'REF-' . str_pad((string) $leido['referencia'], 4, '0', STR_PAD_LEFT) : $leido['texto'];

        if ($paquete === null) {
            return self::anotarSinPaquete($inventario, $escrito, $casillero, isset($leido['referencia']));
        }

        [$resultado, $decia, $nota] = self::clasificar($paquete, $casillero);
        $quien = self::nombre($paquete);

        $lectura = InventarioLectura::query()
            ->where('inventario_id', $inventario->getKey())
            ->where('package_id', $paquete->getKey())
            ->first();

        if ($lectura !== null && $lectura->casillero === $casillero) {
            return ['resultado' => 'repetido', 'mensaje' => "{$quien}: ya lo escaneaste.", 'paquete' => (int) $paquete->getKey()];
        }

        $antes = $lectura?->casillero;
        $datos = ['texto' => $escrito, 'casillero' => $casillero, 'resultado' => $resultado, 'decia' => $decia, 'nota' => $nota];

        try {
            if ($lectura === null) {
                InventarioLectura::query()->create($datos + ['inventario_id' => $inventario->getKey(), 'package_id' => $paquete->getKey()]);
            } else {
                // Lo movieron de casillero mientras tanto: vale donde está ahora
                $lectura->forceFill($datos + ['corregido_at' => null])->save();
            }
        } catch (QueryException) {
            // Dos lecturas del mismo talón a la vez (la cámara y el lector): queda la primera
            return ['resultado' => 'repetido', 'mensaje' => "{$quien}: ya lo escaneaste.", 'paquete' => (int) $paquete->getKey()];
        }

        $mensaje = match ($resultado) {
            self::OK => $casillero === null ? "{$quien}: bien." : "{$quien}: bien, en {$casillero}.",
            self::OTRO => "{$quien}: " . self::decia($decia) . '.',
            default => "{$quien}: {$nota}",
        };

        if ($antes !== null) {
            $mensaje = "Lo habías escaneado en {$antes}. " . $mensaje;
        }

        return ['resultado' => $resultado, 'mensaje' => $mensaje, 'paquete' => (int) $paquete->getKey()];
    }

    /**
     * Qué es un paquete encontrado en ese casillero: [resultado, lo que decía el sistema, por qué revisarlo].
     *
     * @return array{0: string, 1: ?string, 2: ?string}
     */
    private static function clasificar(Package $paquete, ?string $casillero): array
    {
        if ($paquete->estado === 'entregado') {
            $cuando = $paquete->fecha_entrega ? ' el ' . Domicilio::fechaLegible($paquete->fecha_entrega) : '';
            $quien = $paquete->entregadoPor?->name ? ' por ' . self::primerNombre($paquete->entregadoPor->name) : '';

            return [self::REVISAR, null, "figura entregado{$cuando}{$quien}. ¿Se marcó mal, o el talón está en otro paquete?"];
        }

        if ($paquete->estado === 'abandonado') {
            $cuando = $paquete->abandonado_at ? ' el ' . Domicilio::fechaLegible($paquete->abandonado_at) : '';

            return [self::REVISAR, null, "se dio por abandonado{$cuando}. Apártalo para el administrador."];
        }

        if ($paquete->estado === 'devuelto') {
            $cuando = $paquete->devuelto_at ? ' el ' . Domicilio::fechaLegible($paquete->devuelto_at) : '';

            return [self::REVISAR, null, "figura devuelto al remitente{$cuando}. ¿Se marcó mal, o el talón está en otro paquete?"];
        }

        if (EnvioAOtroLugar::enviado($paquete)) {
            return [self::REVISAR, null, 'figura enviado a ' . ($paquete->enviado_a ?: 'otro lugar') . ($paquete->enviado_el ? ' el ' . Domicilio::fechaLegible($paquete->enviado_el) : '') . '. ¿Se marcó mal, o el talón está en otro paquete?'];
        }

        // Viene de otra sucursal y nadie lo recibió todavía (App\Services\Traslados)
        if ($paquete->enCamino()) {
            return [self::REVISAR, null, 'figura en camino. Si ya llegó, recíbelo en Traslados: recién ahí se le avisa al cliente.'];
        }

        if ($paquete->estado !== 'pendiente') {
            return [self::REVISAR, null, 'no figura en la oficina. Apártalo y revísalo.'];
        }

        if (Casilleros::vaEnRuta($paquete)) {
            $con = $paquete->repartidor?->name ? ' con ' . self::primerNombre($paquete->repartidor->name) : '';

            return [self::REVISAR, null, "figura en ruta{$con}. Avísale antes de que lo busque en la casa del cliente."];
        }

        $decia = Casilleros::normalizar($paquete->ubicacion);

        // Sin el mueble armado no hay casillero con qué comparar: si espera en la oficina, está bien
        if ($casillero === null || $decia === $casillero) {
            return [self::OK, $decia, null];
        }

        return [self::OTRO, $decia === null ? null : mb_substr($decia, 0, 60), null];
    }

    /** Un talón que no es de ningún paquete (uno de prueba, de antes del #1001): para apartarlo. Una vez por talón. */
    private static function anotarSinPaquete(Inventario $inventario, string $texto, ?string $casillero, bool $esTalon): array
    {
        $numero = $esTalon ? '#' . substr($texto, 4) : $texto;
        $nota = $esTalon
            ? "No hay ningún paquete con el talón {$numero}: puede ser de prueba. Apártalo y revísalo."
            : "No hay ningún paquete {$numero}. Apártalo y revísalo.";

        $ya = InventarioLectura::query()
            ->where('inventario_id', $inventario->getKey())
            ->whereNull('package_id')
            ->where('texto', $texto)
            ->first();

        if ($ya !== null && $ya->casillero === $casillero) {
            return ['resultado' => 'repetido', 'mensaje' => "{$numero}: ya lo escaneaste.", 'paquete' => null];
        }

        $datos = ['texto' => $texto, 'casillero' => $casillero, 'resultado' => self::REVISAR, 'decia' => null, 'nota' => $nota];

        $ya === null
            ? InventarioLectura::query()->create($datos + ['inventario_id' => $inventario->getKey()])
            : $ya->forceFill($datos)->save();

        return ['resultado' => self::REVISAR, 'mensaje' => $nota, 'paquete' => null];
    }

    /** «el sistema decía C8», «el sistema no le tenía casillero» */
    public static function decia(?string $decia): string
    {
        return match (true) {
            $decia === null => 'el sistema no le tenía casillero',
            Casilleros::esCodigoDeCasillero($decia) || in_array($decia, self::otrosLugares(), true) => "el sistema decía {$decia}",
            default => "el sistema decía «{$decia}»",
        };
    }

    /** @return array<int, string> */
    private static function otrosLugares(): array
    {
        static $otros = null;

        return $otros ??= Casillero::query()->where('tipo', Casillero::OTRO)->pluck('codigo')->all();
    }

    /** «Pasar a B4» ya se hizo (con «Cambiar casillero»): queda como corregido. */
    public static function corregido(InventarioLectura $lectura): void
    {
        $lectura->forceFill(['corregido_at' => now()])->save();
    }

    // ── Dónde va ──────────────────────────────────────────────────────────────────────────────────

    /** Pasa al casillero elegido (uno de los que se revisan). */
    public static function irA(Inventario $inventario, string $casillero): void
    {
        $casillero = (string) Casilleros::normalizar($casillero);

        if (! in_array($casillero, self::casilleros($inventario), true)) {
            throw new InvalidArgumentException('Elige un casillero de los que estás revisando.');
        }

        $inventario->forceFill(['actual' => $casillero])->save();
    }

    /** «Listo con B4»: lo da por revisado y pasa al que sigue que falta revisar. Null si ya no queda ninguno. */
    public static function listo(Inventario $inventario): ?string
    {
        $casilleros = self::casilleros($inventario);
        $actual = (string) $inventario->actual;

        if (! in_array($actual, $casilleros, true)) {
            throw new InvalidArgumentException('Elige el casillero donde estás.');
        }

        $revisados = array_values(array_unique([...(array) $inventario->revisados, $actual]));
        $siguiente = self::siguiente($casilleros, $revisados, $actual);

        $inventario->forceFill(['revisados' => $revisados, 'actual' => $siguiente ?? $actual])->save();

        return $siguiente;
    }

    /** El que sigue al de ahora que falta revisar (y si no, el primero que falta). */
    public static function siguiente(array $casilleros, array $revisados, ?string $actual): ?string
    {
        $desde = array_search($actual, $casilleros, true);
        $orden = $desde === false ? $casilleros : [...array_slice($casilleros, $desde + 1), ...array_slice($casilleros, 0, $desde)];

        foreach ($orden as $codigo) {
            if (! in_array($codigo, $revisados, true)) {
                return $codigo;
            }
        }

        return null;
    }

    /**
     * Revisados: los que se dieron por listos y los que tienen algo escaneado. En «Un casillero», ese, siempre.
     *
     * @return array<int, string>
     */
    private static function revisados(Inventario $inventario, Collection $lecturas): array
    {
        if ($inventario->alcance === self::CASILLERO) {
            return [(string) $inventario->valor];
        }

        return array_values(array_unique([
            ...(array) $inventario->revisados,
            ...$lecturas->pluck('casillero')->filter()->all(),
        ]));
    }

    // ── Cómo va ───────────────────────────────────────────────────────────────────────────────────

    /**
     * Cómo va un inventario sin terminar: cada casillero que se revisa (cuántos se esperan, cuántos se encontraron),
     * lo del casillero de ahora, paquete por paquete, y la cuenta de todo.
     */
    public static function estadoDe(Inventario $inventario): array
    {
        $casilleros = self::casilleros($inventario);
        $esperados = self::esperados($inventario, $casilleros);
        $lecturas = $inventario->lecturas()->with('paquete:id,codigo,destinatario_nombre,ubicacion,bultos')->orderByDesc('id')->get();
        $porPaquete = $lecturas->whereNotNull('package_id')->keyBy('package_id');
        $revisados = self::revisados($inventario, $lecturas);
        $actual = in_array($inventario->actual, $casilleros, true) ? $inventario->actual : ($casilleros[0] ?? null);

        $porCasillero = [];

        foreach ($casilleros as $codigo) {
            $aqui = $esperados->filter(fn (Package $p): bool => Casilleros::normalizar($p->ubicacion) === $codigo);
            $encontrados = $aqui->filter(fn (Package $p): bool => $porPaquete->has($p->id))->count();
            $leidosAqui = $lecturas->where('casillero', $codigo);
            $faltan = $aqui->count() - $encontrados;

            $porCasillero[$codigo] = [
                'codigo' => $codigo,
                'esperados' => $aqui->count(),
                'encontrados' => $encontrados,
                'faltan' => $faltan,
                'avisos' => $leidosAqui->whereIn('resultado', [self::OTRO, self::REVISAR])->filter(fn ($l): bool => $l->corregido_at === null)->count(),
                'revisado' => in_array($codigo, $revisados, true),
                // Para el botón: vacío (nada que buscar), bien, con algo que falta o que mirar, o todavía sin revisar
                'como' => match (true) {
                    $codigo === $actual => 'ahora',
                    ! in_array($codigo, $revisados, true) => 'pendiente',
                    $faltan > 0 => 'falta',
                    $leidosAqui->whereIn('resultado', [self::OTRO, self::REVISAR])->isNotEmpty() => 'aviso',
                    default => 'bien',
                },
            ];
        }

        $encontrados = $esperados->filter(fn (Package $p): bool => $porPaquete->has($p->id))->count();

        return [
            'casilleros' => $porCasillero,
            'actual' => $actual,
            'filas' => collect($casilleros)->groupBy(fn (string $c): string => self::grupo($c))->map->values()->all(),
            'items' => self::items($inventario, $actual, $esperados, $lecturas),
            'esperados' => $esperados->count(),
            'encontrados' => $encontrados,
            'leidos' => $lecturas->count(),
            'sin_revisar' => array_values(array_diff($casilleros, $revisados)),
            // En «Toda la oficina», lo que no tiene un casillero del mueble: está en alguno, y al escanearlo se pasa ahí
            'fuera' => $casilleros === [] ? 0 : $esperados->reject(fn (Package $p): bool => in_array(Casilleros::normalizar($p->ubicacion), $casilleros, true))->count(),
            'siguiente' => $actual === null ? null : self::siguiente($casilleros, [...$revisados, $actual], $actual),
        ];
    }

    /** La fila de un casillero, para agruparlos en la pantalla: «B» para B4, «Otros» para PISO y MESA. */
    public static function grupo(string $codigo): string
    {
        return preg_match('/^([A-Z]{1,2})\d+$/', $codigo, $m) === 1 ? $m[1] : 'Otros';
    }

    /**
     * Lo de un casillero (o, sin el mueble, de toda la oficina), para la lista: primero lo que hay que mirar (en otro
     * casillero, para revisar), después lo que falta escanear y al final lo que está bien, lo último escaneado primero.
     *
     * @return array<int, array{clave: string, tipo: string, titulo: string, detalle: string, lectura: ?int, paquete: ?int, casillero_ok: ?string}>
     */
    private static function items(Inventario $inventario, ?string $actual, Collection $esperados, Collection $lecturas): array
    {
        $sinMueble = $inventario->alcance === self::TODO && $actual === null;
        $aqui = $sinMueble ? $esperados : $esperados->filter(fn (Package $p): bool => Casilleros::normalizar($p->ubicacion) === $actual);
        $leidosAqui = $sinMueble ? $lecturas : $lecturas->where('casillero', $actual);
        $porPaquete = $lecturas->whereNotNull('package_id')->keyBy('package_id');
        $items = [];

        foreach ($leidosAqui->whereIn('resultado', [self::OTRO, self::REVISAR]) as $l) {
            $items[] = [
                'clave' => 'l' . $l->id,
                'tipo' => $l->resultado === self::OTRO ? ($l->corregido_at ? 'corregido' : 'otro') : 'revisar',
                'titulo' => $l->paquete ? self::nombre($l->paquete) : $l->texto,
                'detalle' => $l->resultado === self::OTRO
                    ? ($l->corregido_at ? 'Pasado a ' . $l->casillero . ' (' . self::decia($l->decia) . ')' : 'Está aquí, pero ' . self::decia($l->decia) . '.')
                    : self::primeraMayuscula((string) $l->nota),
                'lectura' => (int) $l->id,
                'paquete' => $l->package_id ? (int) $l->package_id : null,
                'casillero_ok' => $l->casillero,
            ];
        }

        foreach ($aqui as $p) {
            $lectura = $porPaquete->get($p->id);

            if ($lectura === null) {
                $items[] = ['clave' => 'p' . $p->id, 'tipo' => 'falta', 'titulo' => self::nombre($p), 'detalle' => self::faltaEscanear($p, $sinMueble), 'lectura' => null, 'paquete' => (int) $p->id, 'casillero_ok' => null];
            } elseif ($lectura->casillero !== $actual && ! $sinMueble) {
                $items[] = ['clave' => 'p' . $p->id, 'tipo' => 'movido', 'titulo' => self::nombre($p), 'detalle' => 'Lo encontraste en ' . $lectura->casillero . '.', 'lectura' => (int) $lectura->id, 'paquete' => (int) $p->id, 'casillero_ok' => null];
            }
        }

        foreach ($leidosAqui->where('resultado', self::OK) as $l) {
            $items[] = ['clave' => 'l' . $l->id, 'tipo' => 'ok', 'titulo' => $l->paquete ? self::nombre($l->paquete) : $l->texto, 'detalle' => 'En su lugar', 'lectura' => (int) $l->id, 'paquete' => $l->package_id ? (int) $l->package_id : null, 'casillero_ok' => null];
        }

        return $items;
    }

    private static function faltaEscanear(Package $p, bool $sinMueble): string
    {
        $bultos = (int) $p->bultos > 1 ? " ({$p->bultos} bultos: con uno basta)" : '';

        if ($sinMueble) {
            return 'Falta escanearlo' . ($p->ubicacion ? ' · ' . $p->ubicacion : '') . $bultos;
        }

        return 'Falta escanearlo' . $bultos;
    }

    // ── Terminar ──────────────────────────────────────────────────────────────────────────────────

    /**
     * Termina el inventario y guarda su resumen como está ahora: lo que se esperaba en lo que se revisó y no se escaneó
     * (falta) y los casilleros que no se revisaron (con cuántos paquetes tenían). Lo escaneado queda en sus lecturas.
     * Lo que no tiene un casillero del mueble («Toda la oficina») falta solo si se revisó todo: podía estar en
     * cualquier casillero que no se miró.
     */
    public static function terminar(Inventario $inventario): Inventario
    {
        if ($inventario->terminado()) {
            return $inventario;
        }

        $casilleros = self::casilleros($inventario);
        $esperados = self::esperados($inventario, $casilleros);
        $lecturas = $inventario->lecturas()->get();
        $leidos = $lecturas->pluck('package_id')->filter()->map(fn ($id): int => (int) $id)->all();
        $revisados = self::revisados($inventario, $lecturas);
        $sinRevisar = array_values(array_diff($casilleros, $revisados));

        $falta = [];
        $noRevisados = [];

        foreach ($esperados as $p) {
            if (in_array((int) $p->id, $leidos, true)) {
                continue;
            }

            $codigo = Casilleros::normalizar($p->ubicacion);
            $enElMueble = in_array($codigo, $casilleros, true);

            if ($casilleros === [] || ($enElMueble && in_array($codigo, $revisados, true)) || (! $enElMueble && $sinRevisar === [])) {
                $falta[] = ['id' => (int) $p->id, 'codigo' => $p->codigo, 'casillero' => $p->ubicacion];
            } elseif ($enElMueble) {
                $noRevisados[$codigo] = ($noRevisados[$codigo] ?? 0) + 1;
            } else {
                $noRevisados[''] = ($noRevisados[''] ?? 0) + 1;
            }
        }

        $inventario->forceFill([
            'terminado_at' => now(),
            'revisados' => $revisados,
            'resumen' => [
                'esperados' => $esperados->count(),
                'falta' => $falta,
                'sin_revisar' => $noRevisados,
                'cuentas' => [
                    'encontrados' => $lecturas->where('resultado', self::OK)->count(),
                    'otro' => $lecturas->where('resultado', self::OTRO)->count(),
                    'falta' => count($falta),
                    'revisar' => $lecturas->where('resultado', self::REVISAR)->count(),
                ],
            ],
        ])->save();

        self::olvidarViejos();

        return $inventario;
    }

    /** Los terminados hace más de un año se borran (con sus lecturas). */
    public static function olvidarViejos(): void
    {
        Inventario::query()
            ->whereNotNull('terminado_at')
            ->where('terminado_at', '<', now()->subDays(self::DIAS_GUARDADOS))
            ->delete();
    }

    /**
     * El resumen de un inventario terminado, para mostrarlo: las cuentas, lo que falta (con cómo está ahora, por si se
     * entregó después), lo que estaba en otro casillero (corregido o no), lo que hay que revisar y lo que no se revisó.
     */
    public static function resumenDe(Inventario $inventario): array
    {
        $resumen = (array) $inventario->resumen;
        $lecturas = $inventario->lecturas()->with(['paquete' => fn ($q) => $q->with('entregadoPor:id,name')])->orderBy('id')->get();
        $faltan = collect($resumen['falta'] ?? []);
        $paquetes = Package::query()->deLaOficina()->with('entregadoPor:id,name')->whereIn('id', $faltan->pluck('id'))->get()->keyBy('id');

        return [
            'cuentas' => (array) ($resumen['cuentas'] ?? []),
            'esperados' => (int) ($resumen['esperados'] ?? 0),
            'falta' => $faltan->map(function (array $f) use ($paquetes): array {
                $p = $paquetes->get($f['id']);

                return [
                    'id' => (int) $f['id'],
                    'codigo' => (string) $f['codigo'],
                    'titulo' => $p ? self::nombre($p) : (string) $f['codigo'],
                    'detalle' => self::detalleFalta($p, $f['casillero'] ?? null),
                    'existe' => $p !== null,
                    'pendiente' => $p?->estado === 'pendiente',
                ];
            })->values()->all(),
            'otro' => $lecturas->where('resultado', self::OTRO)->map(fn (InventarioLectura $l): array => [
                'lectura' => (int) $l->id,
                'titulo' => $l->paquete ? self::nombre($l->paquete) : $l->texto,
                'corregido' => $l->corregido_at !== null,
                'casillero' => $l->casillero,
                'detalle' => $l->corregido_at !== null
                    ? 'Estaba en ' . $l->casillero . ' (' . self::decia($l->decia) . '): pasado a ' . $l->casillero . '.'
                    : 'Estaba en ' . $l->casillero . ', pero ' . self::decia($l->decia) . '.',
                'puede_pasar' => $l->corregido_at === null && $l->paquete?->estado === 'pendiente'
                    && Casilleros::normalizar($l->paquete->ubicacion) !== $l->casillero,
            ])->values()->all(),
            'revisar' => $lecturas->where('resultado', self::REVISAR)->map(fn (InventarioLectura $l): array => [
                'titulo' => $l->paquete ? self::nombre($l->paquete) : $l->texto,
                'detalle' => ($l->casillero ? 'Se escaneó en ' . $l->casillero . ', pero ' : 'Se escaneó, pero ') . (string) $l->nota,
            ])->values()->all(),
            'sin_revisar' => (array) ($resumen['sin_revisar'] ?? []),
        ];
    }

    private static function detalleFalta(?Package $p, ?string $casillero): string
    {
        if ($p === null) {
            return 'El paquete se borró.';
        }

        $donde = $casillero ? 'Debería estar en ' . (Casilleros::normalizar($casillero) ?? $casillero) : 'No tenía casillero';
        $recibido = $p->created_at ? ' · recibido el ' . Domicilio::fechaLegible($p->created_at) : '';

        return match (true) {
            $p->estado === 'entregado' => $donde . ' · se entregó después' . ($p->fecha_entrega ? ', el ' . Domicilio::fechaLegible($p->fecha_entrega) : ''),
            $p->estado === 'abandonado' => $donde . ' · después se dio por abandonado',
            $p->estado === 'devuelto' => $donde . ' · después se devolvió al remitente',
            EnvioAOtroLugar::enviado($p) => $donde . ' · después se envió a ' . ($p->enviado_a ?: 'otro lugar'),
            default => $donde . $recibido,
        };
    }

    // ── El historial ──────────────────────────────────────────────────────────────────────────────

    /** Los últimos inventarios terminados, el más nuevo primero. */
    public static function ultimos(int $cuantos = 10): Collection
    {
        return Inventario::query()
            ->with('hechoPor:id,name')
            ->whereNotNull('terminado_at')
            ->latest('terminado_at')
            ->latest('id')
            ->limit($cuantos)
            ->get();
    }

    /**
     * Cuándo se revisó por última vez cada fila (y los otros lugares): un inventario de toda la oficina cuenta para
     * todas; uno de una fila, para la suya. Uno de un solo casillero no cuenta para su fila. Sin el mueble armado, solo
     * «Toda la oficina».
     *
     * @return array<string, ?\Illuminate\Support\Carbon>
     */
    public static function ultimoPorFila(): array
    {
        $terminados = Inventario::query()
            ->whereNotNull('terminado_at')
            ->whereIn('alcance', [self::TODO, self::FILA])
            ->latest('terminado_at')
            ->get(['alcance', 'valor', 'terminado_at']);

        $todo = $terminados->firstWhere('alcance', self::TODO)?->terminado_at;

        if (! Casilleros::armados()) {
            return ['Toda la oficina' => $todo];
        }

        $resultado = [];

        foreach (self::filas() as $fila) {
            $deLaFila = $terminados->first(fn (Inventario $i): bool => $i->alcance === self::FILA && $i->valor === $fila)?->terminado_at;
            $resultado[$fila] = collect([$todo, $deLaFila])->filter()->max();
        }

        return $resultado;
    }

    /** «Fila B», «B4», «Toda la oficina» */
    public static function queRevisa(Inventario $inventario): string
    {
        return match ($inventario->alcance) {
            self::FILA => 'Fila ' . $inventario->valor,
            self::CASILLERO => (string) $inventario->valor,
            default => 'Toda la oficina',
        };
    }

    // ── Los nombres ───────────────────────────────────────────────────────────────────────────────

    /** «#1024 · María F.»: el número del talón y el nombre corto, para buscarlo con la vista en el casillero. */
    public static function nombre(Package $paquete): string
    {
        return ListaEntregas::numero($paquete) . ' · ' . PantallaCasilleros::nombreCorto((string) $paquete->destinatario_nombre);
    }

    private static function primerNombre(string $nombre): string
    {
        return (string) (preg_split('/\s+/u', trim($nombre))[0] ?? $nombre);
    }

    private static function primeraMayuscula(string $texto): string
    {
        return mb_strtoupper(mb_substr($texto, 0, 1)) . mb_substr($texto, 1);
    }
}
