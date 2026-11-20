<?php

namespace App\Support;

use App\Models\Casillero;
use App\Services\Casilleros;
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

    /**
     * El reparto de lo que hay ahora en el formulario.
     *
     * @return array{clave: string, estado: array<string, array<string, mixed>>, items: array<string, array{telefono: ?string, lugares: int|string, elegido: ?string}>, reparto: array<string, array{codigo: ?string, motivo: string, usados: ?int, capacidad: ?int, lleno: bool}>, usados: array<string, int>}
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

        $config = Casilleros::config();
        $estado = Casilleros::estado($config)['casilleros'];
        $items = [];
        // "Está lleno" vale desde el paquete donde se tocó: cada uno evita los que se marcaron en él o antes. Si ese
        // paquete se borró del formulario, vale para todos
        $puesto = array_flip(array_map('strval', array_keys($paquetes)));

        foreach (array_keys($paquetes) as $i => $uuid) {
            $paquete = $paquetes[$uuid];
            $items[(string) $uuid] = [
                'telefono' => is_string($paquete['destinatario_telefono'] ?? null) ? $paquete['destinatario_telefono'] : null,
                'lugares' => Casilleros::lugares($paquete['costo_almacenaje'] ?? 0, $paquete['bultos'] ?? 1, $config),
                'elegido' => is_string($paquete['ubicacion'] ?? null) ? $paquete['ubicacion'] : null,
                'evitar' => array_keys(array_filter($llenos, fn (string $desde): bool => ($puesto[$desde] ?? -1) <= $i)),
            ];
        }

        $reparto = Casilleros::repartir($items, $estado, Casilleros::delDestinatario(array_column($items, 'telefono'), $estado));

        // Cómo queda cada casillero con todo el recibo adentro
        $usados = array_map(fn (array $c): int => (int) $c['usados'], $estado);

        foreach ($reparto as $uuid => $r) {
            if (self::ocupa($r, $estado)) {
                $usados[$r['codigo']] += self::cuanto($items[$uuid]['lugares'], $estado[$r['codigo']]);
            }
        }

        return self::$guardado[$pagina] = compact('clave', 'estado', 'items', 'reparto', 'usados');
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
        ], (array) data_get($pagina, 'data.paquetes', [])), self::llenos($pagina)]));
    }

    /** Para que el próximo cálculo mire la base de nuevo (después de "Está lleno", al guardar). */
    public static function olvidar(Component $pagina): void
    {
        if (self::$guardado !== null) {
            unset(self::$guardado[$pagina]);
        }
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
        $usados = $r['usados'];

        if ($item !== null && $reparto !== null && self::ocupa($reparto, $r['estado'])) {
            $usados[$reparto['codigo']] -= self::cuanto($item['lugares'], $r['estado'][$reparto['codigo']]);
        }

        $automatico = ($item['elegido'] ?? Casilleros::AUTOMATICO) === Casilleros::AUTOMATICO ? ($reparto['codigo'] ?? null) : null;
        $estado = $r['estado'];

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

    /** El casillero del mueble que muestra hoy un paquete (el automático o el elegido), para "Está lleno". */
    public static function mostrado(Field $campo, Component $pagina): ?string
    {
        $r = self::reparto($pagina);
        $codigo = $r['reparto'][self::claveDe($campo)]['codigo'] ?? null;

        return $codigo !== null && ($r['estado'][$codigo]['tipo'] ?? null) === Casillero::CASILLERO ? $codigo : null;
    }

    /** El título de cada paquete del Repeater: "María Fernández · B4". */
    public static function titulo(string $uuid, array $estado, Component $pagina): ?string
    {
        $codigo = self::reparto($pagina)['reparto'][$uuid]['codigo'] ?? null;

        return collect([$estado['destinatario_nombre'] ?? null, $codigo])->filter(fn ($v): bool => filled($v))->implode(' · ') ?: null;
    }

    /**
     * ¿Se puede guardar este valor? "Automático" o un casillero del mueble que se use. La lista de Filament no lo
     * revisa sola (sin relación, acepta cualquier valor que llegue armado desde el navegador).
     */
    public static function valido(mixed $valor): bool
    {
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
     * @return array<int, string>
     */
    public static function asignar(Component $pagina): array
    {
        self::olvidar($pagina);
        $codigos = [];

        foreach (self::reparto($pagina)['reparto'] as $uuid => $reparto) {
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
