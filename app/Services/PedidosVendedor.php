<?php

namespace App\Services;

use App\Models\Package;
use App\Models\PedidoVendedor;
use App\Models\Vendedor;
use App\Support\Mayusculas;
use App\Support\Telefono;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

/**
 * Los pedidos que el vendedor anota en su enlace antes de traerlos (27 de noviembre, a pedido de Franz: «que sea fácil
 * para el vendedor anotar todos sus pedidos, ya sea en Excel o en un enlace»). Lo que eligió, con las opciones
 * recomendadas: en su página, de tres formas (uno por uno, pegando una lista de Excel o de WhatsApp, o subiendo un
 * Excel, con una plantilla para bajar); solo lo básico (el nombre del destinatario, su celular y qué es: ni bultos ni
 * notas, para no complicarlo), y en la oficina se traen a Registrar paquete con «Traer pedidos de un vendedor».
 *
 * Un pedido queda «pendiente» (por traer) hasta que se registra; entonces pasa a «registrado», unido a su paquete. Lo
 * que no trae en DIAS días ya no se muestra ni se trae, y se borra solo (olvidarViejos).
 *
 * Lo pegado o subido se lee con tolerancia (leerTexto, leerExcel): un pedido por renglón, con lo que lo separe (una
 * tabulación de Excel, comas, guiones), en cualquier orden mientras el nombre vaya antes que qué es; o en bloques de
 * WhatsApp, con el nombre, el celular y qué es en renglones seguidos. El celular es lo que ordena: lo de antes es el
 * nombre y lo de después, qué es. Se guarda lo que está bien y lo demás vuelve con lo que le falta.
 */
final class PedidosVendedor
{
    /** Lo que no se trae en tantos días deja de ofrecerse y se borra. */
    public const DIAS = 30;

    /** Como mucho, tantos por traer por vendedor. */
    public const MAXIMO = 200;

    /** Como mucho, tantas filas por Excel (las de más no se leen). */
    public const FILAS_EXCEL = 300;

    /** El Excel, de hasta tantos KB. */
    public const KB_EXCEL = 1024;

    /** El largo de cada dato, el mismo que admite el registro. */
    public const LARGO = 120;

    /**
     * Un celular dentro de un texto: los 8 dígitos de Bolivia, que empiezan con 5, 6 o 7 (con o sin +591, con espacios o
     * guiones), u otro país con +. Si de verdad existe lo dice después Telefono::normalizar (en Bolivia, los 57 sí;
     * los 58, todavía no).
     */
    private const CELULAR = '/(?<![\d+])(?:(?:\+?591[\s.\-]?)?[5-7](?:[\s.\-]?\d){7}|\+\d(?:[\s.\-]?\d){7,14})(?!\d)/u';

    /** Lo que separa un dato de otro en un renglón (sin el espacio solo: el nombre lleva espacios). */
    private const SEPARADOR = '/\s*(?:[,;|\/\t]|\s[-–—]\s|:)\s*/u';

    /** Lo que suele ir antes de un dato y no es parte de él: «Nombre:», «Cel.», «Producto:». */
    private const ETIQUETAS = '/(?<!\p{L})(?:nombre|cliente|destinatari[oa]|para|cel(?:ular)?|tel(?:[eé]fono)?|whats?app|wsp|n[uú]mero|nro|producto|pedido|detalle|descripci[oó]n|art[ií]culo|contenido|qu[eé] es)\s*\.?\s*:\s*/iu';

    // ---------------------------------------------------------------------------------------------------------------
    // Los pedidos de un vendedor

    /** Lo que está por traer: pendiente y de los últimos DIAS días. */
    public static function porTraer(Builder $consulta): Builder
    {
        return $consulta->where('estado', 'pendiente')->where('created_at', '>=', self::desde());
    }

    /** Sus pedidos por traer, en el orden en que los anotó. */
    public static function delVendedor(Vendedor $vendedor): Collection
    {
        return self::porTraer(PedidoVendedor::query()->where('vendedor_id', $vendedor->getKey()))
            ->orderBy('id')
            ->limit(self::MAXIMO)
            ->get();
    }

    public static function cuantos(Vendedor $vendedor): int
    {
        return self::porTraer(PedidoVendedor::query()->where('vendedor_id', $vendedor->getKey()))->count();
    }

    /** Desde cuándo vale un pedido. */
    public static function desde(): \Carbon\CarbonInterface
    {
        return now()->subDays(self::DIAS);
    }

    /**
     * Revisa un pedido escrito: [errores por campo (nombre, celular, que_es), datos para guardar]. Corrige las
     * mayúsculas como el registro (App\Support\Mayusculas) y cambia «;» por «,» (en el registro, «;» separa los bultos).
     *
     * @return array{0: array<string, string>, 1: array<string, ?string>}
     */
    public static function revisar(mixed $nombre, mixed $celular, mixed $queEs): array
    {
        $nombre = self::limpio($nombre);
        $celular = self::limpio($celular);
        $queEs = trim(str_replace(';', ',', self::limpio($queEs)), ', ');
        $telefono = $celular !== '' ? Telefono::normalizar($celular) : null;
        $errores = [];

        if ($nombre === '' || ! preg_match('/\p{L}/u', $nombre)) {
            $errores['nombre'] = 'Falta el nombre del destinatario.';
        } elseif (mb_strlen($nombre) > self::LARGO) {
            $errores['nombre'] = 'El nombre es muy largo (hasta ' . self::LARGO . ' letras).';
        }

        if ($celular === '') {
            $errores['celular'] = 'Falta el celular.';
        } elseif ($telefono === null) {
            $errores['celular'] = 'El celular no es válido: en Bolivia, 8 dígitos (71234567); de otro país, con su código (+54…).';
        }

        if ($queEs === '') {
            $errores['que_es'] = 'Falta qué es.';
        } elseif (mb_strlen($queEs) > self::LARGO) {
            $errores['que_es'] = 'Es muy largo (hasta ' . self::LARGO . ' letras).';
        }

        return [$errores, [
            'destinatario_nombre' => $nombre !== '' ? Mayusculas::nombre($nombre) : null,
            'destinatario_telefono' => $telefono,
            'descripcion' => $queEs !== '' ? Mayusculas::descripcion($queEs) : null,
        ]];
    }

    /**
     * Uno, desde el formulario de su página. [el pedido guardado o null, errores por campo].
     *
     * @param  array<string, mixed>  $entrada  nombre, celular y que_es
     * @return array{0: ?PedidoVendedor, 1: array<string, string>}
     */
    public static function agregar(Vendedor $vendedor, array $entrada): array
    {
        [$errores, $datos] = self::revisar($entrada['nombre'] ?? null, $entrada['celular'] ?? null, $entrada['que_es'] ?? null);

        if ($errores !== []) {
            return [null, $errores];
        }

        if (self::cuantos($vendedor) >= self::MAXIMO) {
            return [null, ['general' => self::textoMaximo()]];
        }

        if (isset(self::anotados($vendedor)[self::clave($datos)])) {
            return [null, ['general' => 'Ya lo tenía anotado: ' . $datos['destinatario_nombre'] . ', ' . $datos['descripcion'] . '.']];
        }

        return [self::crear($vendedor, $datos), []];
    }

    /**
     * Varios, de una lista pegada o de un Excel (filas de leerTexto o leerExcel). Guarda los que están bien y devuelve los
     * demás con lo que les falta: ['guardados' => pedidos, 'errores' => [donde, texto, error]].
     *
     * @param  array<int, array{donde: string, texto: string, nombre: ?string, celular: ?string, que_es: ?string, error?: ?string}>  $filas
     * @return array{guardados: Collection<int, PedidoVendedor>, errores: array<int, array{donde: string, texto: string, error: string}>}
     */
    public static function agregarVarios(Vendedor $vendedor, array $filas): array
    {
        $guardados = collect();
        $errores = [];
        $anotados = self::anotados($vendedor);
        $lugar = self::MAXIMO - self::cuantos($vendedor);

        foreach ($filas as $fila) {
            $error = $fila['error'] ?? null;

            if ($error === null) {
                [$faltas, $datos] = self::revisar($fila['nombre'], $fila['celular'], $fila['que_es']);
                $error = $faltas !== [] ? implode(' ', $faltas) : null;
            }

            if ($error === null && isset($anotados[self::clave($datos)])) {
                $error = 'Ya lo tenía anotado.';
            }

            if ($error === null && $lugar <= 0) {
                $error = self::textoMaximo();
            }

            if ($error !== null) {
                $errores[] = ['donde' => $fila['donde'], 'texto' => $fila['texto'], 'error' => $error];

                continue;
            }

            $guardados->push(self::crear($vendedor, $datos));
            $anotados[self::clave($datos)] = true;
            $lugar--;
        }

        return ['guardados' => $guardados, 'errores' => $errores];
    }

    /**
     * Corrige uno que todavía está por traer. [el pedido o null, errores por campo]; null sin errores si no es suyo o
     * ya se registró.
     *
     * @return array{0: ?PedidoVendedor, 1: array<string, string>}
     */
    public static function editar(Vendedor $vendedor, int $id, array $entrada): array
    {
        $pedido = self::porTraer(PedidoVendedor::query()->where('vendedor_id', $vendedor->getKey()))->find($id);

        if ($pedido === null) {
            return [null, []];
        }

        [$errores, $datos] = self::revisar($entrada['nombre'] ?? null, $entrada['celular'] ?? null, $entrada['que_es'] ?? null);

        if ($errores !== []) {
            return [null, $errores];
        }

        $pedido->update($datos);

        return [$pedido, []];
    }

    /** Quita uno que todavía está por traer. False si no es suyo o ya se registró. */
    public static function quitar(Vendedor $vendedor, int $id): bool
    {
        return PedidoVendedor::query()
            ->where('vendedor_id', $vendedor->getKey())
            ->whereKey($id)
            ->where('estado', 'pendiente')
            ->delete() > 0;
    }

    /** «Quitar todos»: los que están por traer (lo ya registrado queda). */
    public static function quitarTodos(Vendedor $vendedor): int
    {
        return PedidoVendedor::query()->where('vendedor_id', $vendedor->getKey())->where('estado', 'pendiente')->delete();
    }

    /** Lo que se le muestra en su página de cada pedido. */
    public static function paraLaPagina(PedidoVendedor $pedido): array
    {
        return [
            'id' => $pedido->getKey(),
            'nombre' => $pedido->destinatario_nombre,
            'celular' => Telefono::corto($pedido->destinatario_telefono),
            'que_es' => $pedido->descripcion,
        ];
    }

    /**
     * Borra lo que nadie trajo en DIAS días y lo registrado hace más de DIAS días (ya está en su paquete). Lo
     * registrado de la tienda en línea queda: es cómo la tienda encuentra su paquete (PedidosTienda::estados).
     */
    public static function olvidarViejos(): int
    {
        return PedidoVendedor::query()
            ->where(fn (Builder $q) => $q
                ->where(fn (Builder $q) => $q->where('estado', 'pendiente')->where('created_at', '<', self::desde()))
                ->orWhere(fn (Builder $q) => $q->where('estado', 'registrado')->where('registrado_at', '<', self::desde())
                    ->whereNull('tienda_pedido')))
            ->delete();
    }

    /** De vez en cuando (una de cada 50 veces), sin tarea programada. Nunca frena lo que se estaba haciendo. */
    public static function olvidarViejosAVeces(): void
    {
        if (random_int(1, 50) !== 1) {
            return;
        }

        try {
            self::olvidarViejos();
        } catch (Throwable $e) {
            report($e);
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // En Registrar paquete

    /**
     * Los vendedores con pedidos por traer, para elegir en «Traer pedidos de un vendedor»: [id => «Tienda Sol · 70000099 ·
     * 12 pedidos»], los que anotaron algo más reciente primero.
     *
     * @return array<int, string>
     */
    public static function vendedoresConPedidos(): array
    {
        $cuentas = self::porTraer(PedidoVendedor::query())
            ->selectRaw('vendedor_id, count(*) as cuantos, max(id) as ultimo')
            ->groupBy('vendedor_id')
            ->orderByDesc('ultimo')
            ->limit(100)
            ->get();

        $vendedores = Vendedor::query()->whereKey($cuentas->pluck('vendedor_id'))->get()->keyBy('id');
        $opciones = [];

        foreach ($cuentas as $fila) {
            $vendedor = $vendedores[$fila->vendedor_id] ?? null;

            if ($vendedor !== null) {
                $cuantos = (int) $fila->cuantos;
                $opciones[$vendedor->getKey()] = $vendedor->nombre . ' · ' . Telefono::corto($vendedor->telefono)
                    . ' · ' . ($cuantos === 1 ? '1 pedido' : "{$cuantos} pedidos");
            }
        }

        return $opciones;
    }

    /** El vendedor de ese celular, si tiene pedidos por traer. */
    public static function vendedorConPedidos(?string $telefono): ?Vendedor
    {
        $telefono = Telefono::normalizar($telefono);

        if ($telefono === null) {
            return null;
        }

        $vendedor = Vendedor::query()->where('telefono', $telefono)->first();

        return $vendedor !== null && self::cuantos($vendedor) > 0 ? $vendedor : null;
    }

    /**
     * Sus pedidos por traer como paquetes del registro (lo demás del paquete, con sus valores de siempre).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function paraElRegistro(Vendedor $vendedor): array
    {
        return self::delVendedor($vendedor)->map(fn (PedidoVendedor $pedido): array => [
            'pedido_id' => $pedido->getKey(),
            'destinatario_nombre' => $pedido->destinatario_nombre,
            'destinatario_telefono' => Telefono::corto($pedido->destinatario_telefono),
            'descripcion' => $pedido->descripcion,
        ])->all();
    }

    /**
     * Al guardar el registro, en su misma transacción: el pedido queda unido a su paquete. Solo si es del vendedor de
     * ese remitente (si no, el paquete se registra igual, sin tocar el pedido) y sigue por traer: si otra persona lo
     * registró mientras tanto, el registro no se guarda y lo dice, para no tener el mismo paquete dos veces. Si el
     * vendedor lo quitó de su página, el paquete se registra igual: lo trajo.
     */
    public static function registrar(int $id, Package $paquete, string $campo): void
    {
        $pedido = PedidoVendedor::query()->with('vendedor')->find($id);

        if ($pedido === null || $pedido->vendedor === null
            || $pedido->vendedor->telefono !== Telefono::normalizar($paquete->remitente_telefono)) {
            return;
        }

        $cambiados = PedidoVendedor::query()
            ->whereKey($id)
            ->where('estado', 'pendiente')
            ->update(['estado' => 'registrado', 'package_id' => $paquete->getKey(), 'registrado_at' => now(), 'updated_at' => now()]);

        if ($cambiados === 0) {
            $codigo = $pedido->paquete?->codigo;

            throw ValidationException::withMessages([$campo => 'Este pedido ya se registró' . ($codigo ? " ({$codigo})" : '')
                . '. Quítalo de la lista, o búscalo en Paquetes.']);
        }
    }

    // ---------------------------------------------------------------------------------------------------------------
    // Leer lo pegado y el Excel

    /**
     * Una lista pegada: un pedido por renglón, o en bloques de renglones seguidos (como en WhatsApp: el nombre, el
     * celular y qué es, cada uno en su renglón). Sin los renglones vacíos ni el de los títulos.
     *
     * @return array<int, array{donde: string, texto: string, nombre: ?string, celular: ?string, que_es: ?string, error?: string}>
     */
    public static function leerTexto(string $texto): array
    {
        $renglones = preg_split('/\R/u', $texto) ?: [];
        $bloques = [];
        $bloque = [];

        foreach ($renglones as $i => $renglon) {
            if (trim($renglon) === '') {
                if ($bloque !== []) {
                    $bloques[] = $bloque;
                    $bloque = [];
                }

                continue;
            }

            $bloque[$i + 1] = $renglon;
        }

        if ($bloque !== []) {
            $bloques[] = $bloque;
        }

        $filas = [];

        foreach ($bloques as $bloque) {
            foreach (self::deBloque($bloque) as $fila) {
                $filas[] = $fila;
            }
        }

        // El renglón de los títulos, copiado de Excel junto con los pedidos
        if ($filas !== [] && self::sonTitulos($filas[0]['texto'])) {
            array_shift($filas);
        }

        return $filas;
    }

    /**
     * Un Excel (o un CSV): la primera hoja, hasta FILAS_EXCEL filas. Con la fila de títulos de la plantilla (o una
     * parecida), cada dato sale de su columna; sin ella, de cada fila como de un renglón pegado.
     *
     * @return array<int, array{donde: string, texto: string, nombre: ?string, celular: ?string, que_es: ?string, error?: string}>
     *
     * @throws \RuntimeException si el archivo no se puede leer
     */
    public static function leerExcel(string $ruta, ?string $extension = null): array
    {
        $extension = strtolower((string) ($extension ?: pathinfo($ruta, PATHINFO_EXTENSION)));
        $tipo = match ($extension) {
            'xlsx' => 'Xlsx',
            'xls' => 'Xls',
            'csv', 'txt' => 'Csv',
            'ods' => 'Ods',
            default => throw new \RuntimeException('Sube un archivo de Excel (.xlsx o .xls) o un .csv.'),
        };

        try {
            $lector = IOFactory::createReader($tipo);
            $lector->setReadDataOnly(true);
            // Solo las filas y columnas que se leen: un archivo armado para ocupar mucha memoria no la ocupa
            $lector->setReadFilter(new class(self::FILAS_EXCEL + 1) implements IReadFilter {
                public function __construct(private int $filas)
                {
                }

                public function readCell($columnAddress, $row, $worksheetName = ''): bool
                {
                    return $row <= $this->filas && Coordinate::columnIndexFromString($columnAddress) <= 12;
                }
            });

            if ($lector instanceof Csv) {
                $lector->setInputEncoding(Csv::GUESS_ENCODING);
                $lector->setDelimiter(self::separadorCsv($ruta));
            }

            $hoja = $lector->load($ruta)->getSheet(0);
        } catch (Throwable $e) {
            throw new \RuntimeException('No se pudo abrir el archivo: revisa que sea un Excel o un .csv.', 0, $e);
        }

        $ultima = min($hoja->getHighestDataRow(), self::FILAS_EXCEL + 1);
        $columnas = min(Coordinate::columnIndexFromString($hoja->getHighestDataColumn()), 12);
        $filas = [];
        $titulos = null;

        for ($fila = 1; $fila <= $ultima; $fila++) {
            $celdas = [];

            for ($col = 1; $col <= $columnas; $col++) {
                $celdas[] = self::textoDeCelda($hoja->getCell([$col, $fila])->getValue());
            }

            if (implode('', $celdas) === '') {
                continue;
            }

            // La primera fila con algo puede ser la de los títulos
            if ($titulos === null && $filas === []) {
                $titulos = self::columnasDeTitulos($celdas);

                if ($titulos !== []) {
                    continue;
                }
            }

            $donde = "Fila {$fila}";
            $texto = implode(' · ', array_filter($celdas, fn (string $c): bool => $c !== ''));

            if (isset($titulos['nombre'], $titulos['celular'], $titulos['que_es'])) {
                $filas[] = ['donde' => $donde, 'texto' => $texto, 'nombre' => $celdas[$titulos['nombre']] ?? null,
                    'celular' => $celdas[$titulos['celular']] ?? null, 'que_es' => $celdas[$titulos['que_es']] ?? null];
            } else {
                $filas[] = ['donde' => $donde, 'texto' => $texto] + self::deCeldas($celdas);
            }

            if (count($filas) >= self::FILAS_EXCEL) {
                break;
            }
        }

        return $filas;
    }

    /** La plantilla para llenar en Excel: «Pedidos», con sus tres columnas, y «Cómo llenarla», con un ejemplo. */
    public static function plantilla(): string
    {
        $libro = new Spreadsheet();
        $libro->getProperties()->setCreator('Encarbox')->setTitle('Pedidos para Encarbox');

        $hoja = $libro->getActiveSheet()->setTitle('Pedidos');
        $hoja->fromArray([['Nombre del destinatario', 'Celular', 'Qué es']]);
        $hoja->getStyle('A1:C1')->getFont()->setBold(true);
        $hoja->getStyle('A1:C1')->getFill()->setFillType('solid')->getStartColor()->setRGB('DCE6FF');
        $hoja->getColumnDimension('A')->setWidth(34);
        $hoja->getColumnDimension('B')->setWidth(16);
        $hoja->getColumnDimension('C')->setWidth(40);
        // El celular como texto: así Excel no le quita el + ni lo cambia a un número con coma
        $hoja->getStyle('B2:B' . (self::FILAS_EXCEL + 1))->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $hoja->freezePane('A2');

        $ayuda = $libro->createSheet()->setTitle('Cómo llenarla');
        $ayuda->fromArray([
            ['Cómo llenar la hoja «Pedidos»'],
            [''],
            ['Un pedido por fila, desde la fila 2. No cambie los títulos de la fila 1.'],
            ['Nombre del destinatario: el nombre de su cliente, como dice en su carnet.'],
            ['Celular: el de su cliente, 8 dígitos (71234567). Si es de otro país, con su código: +54 9 11 2345 6789. Le avisamos por WhatsApp cuando llega.'],
            ['Qué es: lo que lleva el paquete (camisa, zapatos, celular).'],
            [''],
            ['Ejemplo (en la hoja «Pedidos», sin esta fila de ejemplo):'],
            ['María Fernández', '71234567', 'Caja de zapatos'],
            ['Juan Pérez', '72345678', 'Polera talla M'],
            [''],
            ['Después, en su enlace de Encarbox: «Subir Excel» y elija este archivo. Puede subir hasta ' . self::FILAS_EXCEL . ' pedidos.'],
        ]);
        $ayuda->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $ayuda->getStyle('A9:C10')->getFont()->setItalic(true);
        $ayuda->getColumnDimension('A')->setWidth(34);
        $ayuda->getColumnDimension('B')->setWidth(16);
        $ayuda->getColumnDimension('C')->setWidth(40);

        $libro->setActiveSheetIndex(0);

        $ruta = tempnam(sys_get_temp_dir(), 'plantilla-pedidos');
        (new Xlsx($libro))->save($ruta);

        return $ruta;
    }

    // ---------------------------------------------------------------------------------------------------------------

    /**
     * Un bloque de renglones seguidos (sin renglones vacíos en medio). Si cada renglón tiene un celular, o es uno solo,
     * cada renglón es un pedido. Si hay un solo celular, el bloque es un pedido: lo de antes del celular es el nombre y lo
     * de después, qué es. Si va de a tres renglones con un celular cada tres (nombre, celular, qué es), cada tres es uno.
     *
     * @param  array<int, string>  $bloque  [número de renglón => renglón]
     */
    private static function deBloque(array $bloque): array
    {
        $numeros = array_keys($bloque);
        // Los renglones con un celular que no traen el pedido entero (les falta el nombre o qué es): los de un bloque
        $partidos = [];
        $enteros = 0;

        foreach ($numeros as $posicion => $n) {
            if (preg_match(self::CELULAR, $bloque[$n], $m, PREG_OFFSET_CAPTURE) !== 1) {
                continue;
            }

            $renglon = self::sinMarca($bloque[$n]);
            preg_match(self::CELULAR, $renglon, $m, PREG_OFFSET_CAPTURE);
            $antes = self::recortar(self::sinEtiquetaFinal(substr($renglon, 0, $m[0][1])));
            $despues = self::recortar(substr($renglon, $m[0][1] + strlen($m[0][0])));

            if ($antes !== '' && $despues !== '') {
                $enteros++;
            } else {
                $partidos[] = $posicion;
            }
        }

        $cuantos = count($bloque);
        $sinTabulacion = ! str_contains(implode('', $bloque), "\t");

        if ($sinTabulacion && $enteros === 0 && $partidos !== []) {
            // Un solo celular en varios renglones: el bloque es un pedido
            if ($cuantos > 1 && count($partidos) === 1) {
                return [self::unido($bloque)];
            }

            // De a tres renglones, con el celular siempre en el mismo lugar: cada tres es un pedido
            $deATres = $cuantos > 3 && $cuantos === 3 * count($partidos);

            foreach ($partidos as $j => $posicion) {
                $deATres = $deATres && $posicion === $j * 3 + $partidos[0] % 3;
            }

            if ($deATres) {
                $filas = [];

                for ($j = 0; $j < count($partidos); $j++) {
                    $filas[] = self::unido(array_slice($bloque, $j * 3, 3, true));
                }

                return $filas;
            }
        }

        $filas = [];

        foreach ($bloque as $n => $renglon) {
            $filas[] = ['donde' => "Renglón {$n}", 'texto' => trim($renglon)] + self::deRenglon($renglon);
        }

        return $filas;
    }

    /** Varios renglones que son un solo pedido: lo de antes del celular es el nombre y lo de después, qué es. */
    private static function unido(array $bloque): array
    {
        $numeros = array_keys($bloque);
        $antes = [];
        $despues = [];
        $celular = null;

        foreach ($bloque as $renglon) {
            $renglon = self::sinMarca($renglon);

            if ($celular === null && preg_match(self::CELULAR, $renglon, $m, PREG_OFFSET_CAPTURE) === 1) {
                $celular = $m[0][0];
                $antes[] = self::sinEtiquetaFinal(substr($renglon, 0, $m[0][1]));
                $despues[] = substr($renglon, $m[0][1] + strlen($m[0][0]));
            } elseif ($celular === null) {
                $antes[] = $renglon;
            } else {
                $despues[] = $renglon;
            }
        }

        $antes = array_values(array_filter(array_map(fn (string $t): string => self::recortar(self::sinEtiquetas($t)), $antes), fn (string $t): bool => $t !== ''));
        $despues = array_values(array_filter(array_map(fn (string $t): string => self::recortar(self::sinEtiquetas($t)), $despues), fn (string $t): bool => $t !== ''));

        // El celular primero (celular, nombre, qué es) o al final (nombre, qué es, celular)
        if ($antes === [] && count($despues) >= 2) {
            $antes = [array_shift($despues)];
        } elseif ($despues === [] && count($antes) >= 2) {
            $despues = array_slice($antes, 1);
            $antes = [$antes[0]];
        }

        $nombre = self::recortar(implode(' ', $antes));
        $queEs = self::recortar(implode(', ', $despues));
        $primero = reset($numeros);
        $ultimo = end($numeros);

        return [
            'donde' => $primero === $ultimo ? "Renglón {$primero}" : "Renglones {$primero} a {$ultimo}",
            'texto' => implode(' · ', array_map('trim', $bloque)),
            'nombre' => $nombre,
            'celular' => $celular,
            'que_es' => $queEs,
        ];
    }

    /** Un renglón que es un pedido entero. */
    private static function deRenglon(string $renglon): array
    {
        $renglon = self::sinMarca($renglon);

        if (str_contains($renglon, "\t")) {
            return self::deCeldas(array_map(fn (string $c): string => self::limpio($c), explode("\t", $renglon)));
        }

        if (preg_match(self::CELULAR, $renglon, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return ['nombre' => null, 'celular' => null, 'que_es' => null, 'error' => 'No encontramos el celular.'];
        }

        $antes = self::recortar(self::sinEtiquetas(self::sinEtiquetaFinal(substr($renglon, 0, $m[0][1]))));
        $despues = self::recortar(self::sinEtiquetas(substr($renglon, $m[0][1] + strlen($m[0][0]))));

        // El celular al final o al principio: el nombre y qué es van juntos, separados por una coma o un guion
        if ($despues === '' && $antes !== '') {
            [$antes, $despues] = self::partir($antes);
        } elseif ($antes === '' && $despues !== '') {
            [$antes, $despues] = self::partir($despues);
        }

        return ['nombre' => $antes, 'celular' => $m[0][0], 'que_es' => $despues];
    }

    /**
     * Las celdas de una fila (de Excel o de un renglón con tabulaciones): la del celular, la primera con letras es el
     * nombre y la siguiente, qué es. Un número de orden (1, 2, 3) no cuenta.
     *
     * @param  array<int, string>  $celdas
     */
    private static function deCeldas(array $celdas): array
    {
        $celular = null;
        $otras = [];

        foreach ($celdas as $celda) {
            $celda = self::recortar(self::sinEtiquetas($celda));

            if ($celda === '' || preg_match('/^\d{1,3}[.)]?$/', $celda)) {
                continue;
            }

            if ($celular === null && preg_match(self::CELULAR, $celda, $m) === 1 && trim(str_replace($m[0], '', $celda)) === '') {
                $celular = $m[0];

                continue;
            }

            $otras[] = $celda;
        }

        if ($celular === null) {
            return ['nombre' => $otras[0] ?? null, 'celular' => null, 'que_es' => $otras[1] ?? null, 'error' => 'No encontramos el celular.'];
        }

        return ['nombre' => $otras[0] ?? null, 'celular' => $celular, 'que_es' => $otras[1] ?? null];
    }

    /**
     * Las columnas de una fila de títulos (nombre, celular, que_es => índice). Vacío si no es una fila de títulos: tiene
     * que nombrar al menos dos de las tres y no tener un celular.
     *
     * @param  array<int, string>  $celdas
     * @return array<string, int>
     */
    private static function columnasDeTitulos(array $celdas): array
    {
        $columnas = [];

        foreach ($celdas as $i => $celda) {
            $celda = mb_strtolower($celda);

            if ($celda === '' || preg_match(self::CELULAR, $celda)) {
                continue;
            }

            $tipo = match (true) {
                (bool) preg_match('/qu[eé]\s*es|descrip|producto|detalle|art[ií]culo|contenido/u', $celda) => 'que_es',
                (bool) preg_match('/cel|tel[eé]f|whats|wsp|fono/u', $celda) => 'celular',
                (bool) preg_match('/nombre|destinatari|cliente/u', $celda) => 'nombre',
                default => null,
            };

            if ($tipo !== null && ! isset($columnas[$tipo])) {
                $columnas[$tipo] = $i;
            }
        }

        return count($columnas) >= 2 ? $columnas : [];
    }

    private static function sonTitulos(string $renglon): bool
    {
        return preg_match(self::CELULAR, $renglon) !== 1
            && self::columnasDeTitulos(preg_split(self::SEPARADOR, $renglon) ?: []) !== [];
    }

    /** «María Pérez, camisa» → [María Pérez, camisa]: en el primer separador. */
    private static function partir(string $texto): array
    {
        $partes = preg_split(self::SEPARADOR, $texto, 2);

        return count($partes) === 2 ? [self::recortar($partes[0]), self::recortar($partes[1])] : [self::recortar($texto), ''];
    }

    /** Sin la marca de una lista al empezar: «1.», «2)», «-», «•». */
    private static function sinMarca(string $renglon): string
    {
        return (string) preg_replace('/^\s*(?:\d{1,3}\s*[.)\-:]|[\-•*·▪●►✅])\s*/u', '', $renglon);
    }

    private static function sinEtiquetas(string $texto): string
    {
        return (string) preg_replace(self::ETIQUETAS, ' ', $texto);
    }

    /** «María Pérez cel» antes del número: sin el «cel». */
    private static function sinEtiquetaFinal(string $texto): string
    {
        return (string) preg_replace('/(?<!\p{L})(?:cel(?:ular)?|tel(?:[eé]fono)?|whats?app|wsp|n[uú]mero|nro|n[°º])\s*\.?\s*:?\s*$/iu', '', $texto);
    }

    /** Sin espacios de más ni separadores en las puntas. */
    private static function recortar(string $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $texto), " \t,;:|/-–—.");
    }

    private static function limpio(mixed $texto): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $texto));
    }

    /** Lo de una celda como texto: un celular guardado como número (71234567.0) vuelve a sus dígitos. */
    private static function textoDeCelda(mixed $valor): string
    {
        if (is_float($valor) && floor($valor) === $valor && abs($valor) < 1e15) {
            return (string) (int) $valor;
        }

        if (is_bool($valor)) {
            return '';
        }

        if ($valor instanceof \PhpOffice\PhpSpreadsheet\RichText\RichText) {
            $valor = $valor->getPlainText();
        }

        return self::limpio(is_scalar($valor) ? (string) $valor : '');
    }

    /** El separador de un CSV: «;» (Excel en español) o «,». */
    private static function separadorCsv(string $ruta): string
    {
        $inicio = (string) @file_get_contents($ruta, false, null, 0, 2000);

        return substr_count($inicio, ';') > substr_count($inicio, ',') ? ';' : ',';
    }

    /** @return array<string, true> lo que ya tiene por traer (el mismo celular y lo mismo), para no anotarlo dos veces */
    private static function anotados(Vendedor $vendedor): array
    {
        return self::porTraer(PedidoVendedor::query()->where('vendedor_id', $vendedor->getKey()))
            ->get(['destinatario_telefono', 'descripcion'])
            ->mapWithKeys(fn (PedidoVendedor $p): array => [self::clave($p->only(['destinatario_telefono', 'descripcion'])) => true])
            ->all();
    }

    private static function clave(array $datos): string
    {
        return ($datos['destinatario_telefono'] ?? '') . '|' . mb_strtolower((string) ($datos['descripcion'] ?? ''));
    }

    private static function crear(Vendedor $vendedor, array $datos): PedidoVendedor
    {
        $pedido = new PedidoVendedor($datos);
        $pedido->vendedor_id = $vendedor->getKey();
        $pedido->save();

        return $pedido;
    }

    private static function textoMaximo(): string
    {
        return 'Llegó al máximo de ' . self::MAXIMO . ' pedidos por traer. Tráiganos los que ya anotó, o quite los que no van.';
    }
}
