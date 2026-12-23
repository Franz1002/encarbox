<?php

namespace App\Support;

use App\Models\Casillero;
use App\Services\Casilleros;
use App\Services\Sucursales;
use App\Services\Traslados;
use Filament\Forms\Components\Field;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use WeakMap;

/**
 * El casillero automático en el registro (PackageResource\Pages\CreatePackage, el Repeater de paquetes): lo que el
 * formulario muestra de cada paquete ("Automático: B4", por qué va ahí, la lista para elegir otro) y lo que se
 * guarda al final. Las reglas están en App\Services\Casilleros.
 *
 * Cada paquete depende de los de antes (el segundo va con el primero si entra), así que se reparte el recibo entero
 * de una vez. Se calcula una sola vez por pedido y por cómo está el formulario: la lista, la ayuda y el título de cada
 * paquete lo piden muchas veces. Se guarda por página (WeakMap): un pedido nuevo es una página nueva y empieza de cero.
 */
final class CasillerosDelRegistro
{
    private static ?WeakMap $guardado = null;

    /** La oficina donde se registra, por página: el formulario la pide en cada paquete. */
    private static ?WeakMap $origenes = null;

    /**
     * El reparto de lo que hay ahora en el formulario.
     *
     * estados y usados van por oficina (el número de la sucursal): un recibo puede tener paquetes que viajan a otra.
     *
     * @return array{clave: string, estados: array<int, array<string, array<string, mixed>>>, items: array<string, array{telefono: ?string, lugares: int|string, elegido: ?string, oficina: ?int}>, reparto: array<string, array{codigo: ?string, motivo: string, usados: ?int, capacidad: ?int, lleno: bool}>, usados: array<int, array<string, int>>}
     */
    public static function reparto(Component $pagina): array
    {
        $paquetes = (array) data_get($pagina, 'data.paquetes', []);
        $llenos = self::llenos($pagina);
        $clave = self::clave($pagina);

        self::$guardado ??= new WeakMap();

        if ((self::$guardado[$pagina]['clave'] ?? null) === $clave) {
            return self::$guardado[$pagina];
        }

        $origen = self::origen($pagina);
        $items = [];
        // "Está lleno" vale desde el paquete donde se tocó: cada uno evita los que se marcaron en él o antes. Si ese
        // paquete se borró del formulario, vale para todos
        $puesto = array_flip(array_map('strval', array_keys($paquetes)));
        $estados = $reparto = $usados = [];

        // Cada paquete, con el mueble de la oficina donde se recoge: lo que viaja a otra sucursal (App\Services\Traslados)
        // ya sale con un casillero libre de allá
        // Lo que se envía a otro lugar no se guarda en ninguno (App\Services\EnvioAOtroLugar)
        $porOficina = collect($paquetes)->reject(fn ($p): bool => self::seEnvia($pagina, $p))->map(fn ($p): ?int => self::oficinaDe($pagina, is_array($p) ? $p : []));

        foreach ($porOficina->unique() as $oficina) {
            Sucursales::conOficina($oficina, function () use ($oficina, $origen, $porOficina, $paquetes, $llenos, $puesto, &$items, &$estados, &$reparto, &$usados): void {
                $config = Casilleros::config();
                $estado = Casilleros::estado($config)['casilleros'];
                $suyos = [];

                foreach (array_keys($paquetes) as $i => $uuid) {
                    if (! $porOficina->has($uuid) || $porOficina[$uuid] !== $oficina) {
                        continue;
                    }

                    $paquete = $paquetes[$uuid];
                    $suyos[(string) $uuid] = [
                        'telefono' => is_string($paquete['destinatario_telefono'] ?? null) ? $paquete['destinatario_telefono'] : null,
                        'lugares' => Casilleros::lugares($paquete['costo_almacenaje'] ?? 0, $paquete['bultos'] ?? 1, $config),
                        'elegido' => is_string($paquete['ubicacion'] ?? null) ? $paquete['ubicacion'] : null,
                        // «Está lleno» es del mueble que se tiene delante, no del de la otra oficina
                        'evitar' => $oficina === $origen
                            ? array_keys(array_filter($llenos, fn (string $desde): bool => ($puesto[$desde] ?? -1) <= $i))
                            : [],
                        'oficina' => $oficina,
                    ];
                }

                $suReparto = Casilleros::repartir($suyos, $estado, Casilleros::delDestinatario(array_column($suyos, 'telefono'), $estado));

                // Cómo queda cada casillero con todo el recibo adentro
                $usados[(int) $oficina] = array_map(fn (array $c): int => (int) $c['usados'], $estado);

                foreach ($suReparto as $uuid => $r) {
                    if (self::ocupa($r, $estado)) {
                        $usados[(int) $oficina][$r['codigo']] += self::cuanto($suyos[$uuid]['lugares'], $estado[$r['codigo']]);
                    }
                }

                $items += $suyos;
                $reparto += $suReparto;
                $estados[(int) $oficina] = $estado;
            });
        }

        // En el orden del formulario: se repartió por oficina
        $reparto = array_replace(array_intersect_key(array_map(fn (): array => [], $porOficina->all()), $reparto), $reparto);

        return self::$guardado[$pagina] = compact('clave', 'estados', 'items', 'reparto', 'usados');
    }

    /**
     * Lo que decide el reparto, resumido: el celular, la tarifa, los bultos y lo elegido de cada paquete, y lo marcado
     * lleno en este registro. Si no cambió, el reparto de la base tampoco (salvo lo que otros guardaron).
     */
    public static function clave(Component $pagina): string
    {
        return md5(serialize([array_map(fn ($p): array => [
            $p['destinatario_telefono'] ?? null,
            $p['costo_almacenaje'] ?? null,
            $p['bultos'] ?? null,
            $p['ubicacion'] ?? null,
            $p['destino_id'] ?? null,
            (bool) ($p['se_envia'] ?? false),
        ], (array) data_get($pagina, 'data.paquetes', [])), self::llenos($pagina), self::origen($pagina), (bool) data_get($pagina, 'data.es_devolucion')]));
    }

    /** Para que el próximo cálculo mire la base de nuevo (después de "Está lleno", al guardar). */
    public static function olvidar(Component $pagina): void
    {
        if (self::$guardado !== null) {
            unset(self::$guardado[$pagina]);
        }
    }

    /**
     * La oficina donde se está registrando: la que se mira o, el general en «Todas», la que eligió en el formulario (la
     * principal mientras no elija).
     */
    public static function origen(Component $pagina): ?int
    {
        $elegida = data_get($pagina, 'data.sucursal_id');
        self::$origenes ??= new WeakMap();

        if (! isset(self::$origenes[$pagina]) || self::$origenes[$pagina][0] !== $elegida) {
            self::$origenes[$pagina] = [$elegida, match (true) {
                ! Sucursales::pideElegir() => Sucursales::deLaOficina(),
                is_numeric($elegida) && array_key_exists((int) $elegida, Sucursales::activas()) => (int) $elegida,
                default => Sucursales::idPrincipal(),
            }];
        }

        return self::$origenes[$pagina][1];
    }

    /** ¿Está marcado «Se envía a otro lugar»? En una devolución a la vendedora esa casilla no va. */
    public static function seEnvia(Component $pagina, mixed $paquete): bool
    {
        return is_array($paquete) && ! empty($paquete['se_envia']) && ! data_get($pagina, 'data.es_devolucion');
    }

    /** La oficina donde se recoge ese paquete del formulario: la que dice «¿Dónde lo recoge?» o esta. */
    public static function oficinaDe(Component $pagina, array $paquete): ?int
    {
        $origen = self::origen($pagina);

        // Una devolución a la vendedora espera aquí
        return data_get($pagina, 'data.es_devolucion') ? $origen : (Traslados::destino($paquete['destino_id'] ?? null, $origen) ?? $origen);
    }

    /** @return array<int, int|null> las oficinas de los paquetes del formulario, para hacer fila en sus muebles */
    public static function oficinas(Component $pagina): array
    {
        return collect((array) data_get($pagina, 'data.paquetes', []))
            ->map(fn ($p): ?int => self::oficinaDe($pagina, is_array($p) ? $p : []))
            ->push(self::origen($pagina))
            ->unique()->values()->all();
    }

    /** El paquete del Repeater al que pertenece un campo: de data.paquetes.{uuid}.ubicacion, el uuid. */
    public static function claveDe(Field $campo): string
    {
        return (string) Str::of($campo->getStatePath())->beforeLast('.')->afterLast('.');
    }

    /** La lista de un paquete, con lo que queda en cada casillero sin contar este paquete. */
    public static function opciones(Field $campo, Component $pagina): array
    {
        $r = self::reparto($pagina);
        $clave = self::claveDe($campo);
        $item = $r['items'][$clave] ?? null;
        $reparto = $r['reparto'][$clave] ?? null;
        $estado = $r['estados'][(int) ($item['oficina'] ?? 0)] ?? [];
        $usados = $r['usados'][(int) ($item['oficina'] ?? 0)] ?? [];

        if ($item !== null && $reparto !== null && self::ocupa($reparto, $estado)) {
            $usados[$reparto['codigo']] -= self::cuanto($item['lugares'], $estado[$reparto['codigo']]);
        }

        $automatico = ($item['elegido'] ?? Casilleros::AUTOMATICO) === Casilleros::AUTOMATICO ? ($reparto['codigo'] ?? null) : null;

        foreach ($item['evitar'] ?? [] as $codigo) {
            if (isset($estado[$codigo])) {
                $estado[$codigo]['marcado'] = true;
            }
        }

        return Casilleros::opciones($estado, $usados, $automatico);
    }

    /**
     * "Está lleno" desde el registro, en el paquete de $campo: desde ese paquete el reparto evita $codigo (los de
     * antes del recibo se quedan donde iban). Se marca en el mueble recién al guardar, con lo que quedó adentro
     * (CreatePackage::handleRecordCreation). False si no hace nada: un segundo toque sobre el mismo, o un botón viejo
     * que decía otro casillero que el que se muestra ahora.
     */
    public static function marcarDesde(Field $campo, Component $pagina, ?string $codigo): bool
    {
        $uuid = self::claveDe($campo);
        $paquetes = array_map('strval', array_keys((array) data_get($pagina, 'data.paquetes', [])));
        $puesto = array_search($uuid, $paquetes, true);
        $llenos = self::llenos($pagina);
        $antes = isset($llenos[$codigo]) ? array_search($llenos[$codigo], $paquetes, true) : false;

        if ($codigo === null || $puesto === false || ($antes !== false && $antes <= $puesto) || self::mostrado($campo, $pagina) !== $codigo) {
            return false;
        }

        $pagina->llenosDesde[$codigo] = $uuid;
        self::olvidar($pagina);

        return true;
    }

    /**
     * Los casilleros marcados llenos en este registro y desde qué paquete: [codigo => uuid]. Viene del navegador
     * (CreatePackage::$llenosDesde): solo se toma lo que tiene forma de casillero.
     *
     * @return array<string, string>
     */
    public static function llenos(Component $pagina): array
    {
        return collect((array) data_get($pagina, 'llenosDesde', []))
            ->filter(fn ($uuid, $codigo): bool => is_string($codigo) && is_string($uuid) && Casilleros::esCodigoDeCasillero($codigo))
            ->all();
    }

    /** Debajo del campo: por qué va ahí ("Va a B4, junto a su otro paquete. Con este, 4 de 5."). */
    public static function ayuda(Field $campo, Component $pagina): ?string
    {
        $r = self::reparto($pagina);
        $clave = self::claveDe($campo);

        return isset($r['reparto'][$clave]) ? Casilleros::porQue($r['reparto'][$clave], $r['items'][$clave]['lugares']) : null;
    }

    /** ¿Lo que dice la ayuda pide mirar algo? No, si le tocó un casillero con lugar: en el celular no hace falta leerlo. */
    public static function hayQueMirar(Field $campo, Component $pagina): bool
    {
        $r = self::reparto($pagina);

        return ! in_array($r['reparto'][self::claveDe($campo)]['motivo'] ?? null, [null, 'destinatario', 'recibo', 'libre'], true);
    }

    /** El casillero del mueble que muestra hoy un paquete (el automático o el elegido), para "Está lleno". */
    public static function mostrado(Field $campo, Component $pagina): ?string
    {
        $r = self::reparto($pagina);
        $clave = self::claveDe($campo);
        $codigo = $r['reparto'][$clave]['codigo'] ?? null;
        $oficina = $r['items'][$clave]['oficina'] ?? null;

        // El de otra sucursal no se ve desde aquí: no se marca lleno
        return $codigo !== null && $oficina === self::origen($pagina)
            && ($r['estados'][(int) $oficina][$codigo]['tipo'] ?? null) === Casillero::CASILLERO ? $codigo : null;
    }

    /** El título de cada paquete del Repeater: "María Fernández · B4". */
    public static function titulo(string $uuid, array $estado, Component $pagina): ?string
    {
        $codigo = self::reparto($pagina)['reparto'][$uuid]['codigo'] ?? null;

        return collect([$estado['destinatario_nombre'] ?? null, $codigo])->filter(fn ($v): bool => filled($v))->implode(' · ') ?: null;
    }

    /**
     * ¿Se puede guardar este valor? "Automático" o un casillero del mueble que se use. La lista de Filament no lo
     * revisa sola (sin relación, acepta cualquier valor que llegue armado desde el navegador). $oficina: la del paquete,
     * si no es la de ahora (uno que viaja a otra sucursal).
     */
    public static function valido(mixed $valor, ?int $oficina = null): bool
    {
        if ($oficina !== null) {
            return Sucursales::conOficina($oficina, fn (): bool => self::valido($valor));
        }

        if ($valor === Casilleros::AUTOMATICO) {
            return true;
        }

        $codigo = is_string($valor) ? Casilleros::normalizar($valor) : null;

        return $codigo !== null && Casillero::query()->where('codigo', $codigo)->where('activo', true)->exists();
    }

    /**
     * Al guardar: el reparto final, con cómo está el mueble en ese momento (va dentro de Casilleros::enFila, antes de
     * la transacción del registro). Devuelve el casillero de cada paquete en el orden del formulario. Si alguno se
     * quedó sin lugar (ni casillero ni otro lugar), no se guarda nada y su campo lo dice.
     *
     * El de uno que se envía a otro lugar va en null.
     *
     * @return array<int, ?string>
     */
    public static function asignar(Component $pagina): array
    {
        self::olvidar($pagina);
        $codigos = [];
        $repartido = self::reparto($pagina)['reparto'];

        foreach ((array) data_get($pagina, 'data.paquetes', []) as $uuid => $paquete) {
            $reparto = $repartido[$uuid] ?? null;

            if ($reparto === null) {
                $codigos[] = null;

                continue;
            }

            if ($reparto['codigo'] === null) {
                throw ValidationException::withMessages([
                    "data.paquetes.{$uuid}.ubicacion" => 'No queda lugar en los casilleros. Elige uno de la lista.',
                ]);
            }

            $codigos[] = $reparto['codigo'];
        }

        return $codigos;
    }

    /** ¿Este paquete ocupa lugar en un casillero del mueble? (Lo de PISO no se cuenta; lo escrito a mano, tampoco.) */
    private static function ocupa(array $reparto, array $estado): bool
    {
        return in_array($reparto['motivo'], ['elegido', 'destinatario', 'recibo', 'libre'], true)
            && ($estado[$reparto['codigo']]['tipo'] ?? null) === Casillero::CASILLERO;
    }

    private static function cuanto(int|string $lugares, array $casillero): int
    {
        return $lugares === Casilleros::TODO ? (int) $casillero['capacidad'] : $lugares;
    }
}
