<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Saca de lo que leyó OCR.space en la foto de una etiqueta para quién es el paquete y su celular (Registrar con la
 * cámara del celular, 2 de diciembre). OCR.space devuelve el texto renglón por renglón, sin decir qué es qué: esto lo
 * decide, con lo que suelen decir las etiquetas («Para», «Cel», «De:»).
 *
 * - El celular: un número de Bolivia de 8 dígitos (con o sin el +591, con espacios o guiones), corrigiendo las letras que
 *   el lector confunde con números («7OO1 2345», «T001 Z34G»; el 7 leído como 1, como duda). Nunca el de quien lo envía: lo que va después de «De:», «Remitente» o
 *   «Envía» no se toma (sería el del vendedor, y el aviso le llegaría a él). Con varios, el que dice «Cel» o el que va
 *   después de «Para».
 * - El nombre: lo que sigue a «Para», «Destinatario», «Cliente» o «Nombre», en el mismo renglón o en el siguiente. Sin
 *   eso, el renglón justo arriba del celular (lo normal: el nombre y, debajo, el celular), juntando un nombre partido
 *   en dos renglones; con los números que se leyeron en vez de una letra arreglados («Mar1a»).
 *
 * Lo que adivina (un nombre suelto, lejos del celular o con una letra arreglada; dos celulares sin «Cel», un número que
 * no existe o arreglado) va como duda: la PC lo marca
 * para revisarlo al lado de la foto. Las mayúsculas del nombre, como en el registro (App\Support\Mayusculas).
 */
class TextoDeEtiqueta
{
    /**
     * Lo que dice para quién es. «Sr.», «Sra.» y «Srta.», también, y el «To:» de las etiquetas de regalo (con «:» detrás,
     * como «De:»: si no, sería cualquier palabra «to»).
     */
    private const PARA = 'para|destinatari[oa]s?|destino|cliente|entregar\s+a|entrega\s+a|nombre|recibe|se[nñ]orita|se[nñ]ora|se[nñ]or|srta|sra|sr|to(?=\s*[:\-])';

    /** Lo que dice que lo que sigue es un celular. */
    private const CELULAR = 'celulares|celular|cell|cel|tel[eé]fonos?|telf|tel|fono|whats\s?app|whats|wsp|wpp|m[oó]vil|nro|n[uú]mero|num|contacto';

    /**
     * Lo que dice quién lo envía. «De» solo con «:» o «-» detrás: un apellido puede empezar con «De» («De la Cruz»).
     */
    private const DE = 'remitente|env[ií]ado\s+por|env[ií]a|vendedora|vendedor|origen|from|de(?=\s*[:\-])';

    /** Lo que antecede a un número que no es un celular: el carnet, un pedido, un precio. */
    private const OTRO_NUMERO = '(?<![\p{L}\p{N}])(?:c\.?\s?i\.?|carnet|nit|ref(?:erencia)?|pedido|orden|c[oó]d(?:igo)?|gu[ií]a|factura|total|precio|monto|bs\.?|recibo|id)\s*[:#°º.\-]*\s*(?:n[°º.]?\s*)?$';

    /** Palabras que no van en un nombre: si un renglón las tiene, no es el nombre del destinatario. */
    private const RUIDO = [
        'encarbox', 'www', 'http', 'https', 'com', 'org', 'fragil', 'fragiles', 'cuidado', 'urgente', 'paquete', 'paquetes',
        'pedido', 'pedidos', 'envio', 'envios', 'delivery', 'entrega', 'entregas', 'gracias', 'direccion', 'dir', 'zona',
        'calle', 'av', 'avenida', 'barrio', 'urbanizacion', 'edificio', 'piso', 'depto', 'departamento', 'casa', 'cerca',
        'frente', 'esquina', 'entre', 'total', 'bs', 'precio', 'pago', 'pagado', 'contra', 'cobrar', 'monto', 'ref',
        'referencia', 'producto', 'productos', 'cantidad', 'talla', 'color', 'codigo', 'cod', 'factura', 'nit', 'ci',
        'carnet', 'tienda', 'store', 'shop', 'boutique', 'importadora', 'srl', 'ltda', 'remitente', 'destinatario',
        'celular', 'cel', 'telefono', 'whatsapp', 'recibo', 'ticket', 'compra', 'venta', 'online', 'vendedor', 'vendedora',
        'sucursal', 'oficina', 'horario', 'gmail', 'hotmail', 'que', 'es', 'market', 'merry', 'christmas', 'xmas',
        'feliz', 'navidad', 'happy', 'birthday', 'cumpleanos', 'regalo', 'gift', 'love', 'from', 'to',
        // Las palabras de las etiquetas mismas, cuando quedan solas
        'para', 'nombre', 'destino', 'cliente', 'recibe', 'entregar', 'telf', 'tel', 'wsp', 'wpp', 'nro', 'numero', 'movil',
        'contacto', 'senor', 'senora', 'senorita',
    ];

    /**
     * Las letras que el lector confunde con números en un celular escrito a mano: la «O» por el 0, la «Z» por el 2, la
     * «G» por el 6, la «q» por el 9, la «T» por el 7…
     */
    private const LETRAS_POR_NUMEROS = [
        'O' => '0', 'o' => '0', 'D' => '0', 'I' => '1', 'l' => '1', '|' => '1', 'Z' => '2', 'z' => '2', 'S' => '5',
        'G' => '6', 'b' => '6', 'T' => '7', 'B' => '8', 'g' => '9', 'q' => '9',
    ];

    /** Las que pueden empezar o terminar un celular (no la «l» ni la «S» de adelante: empiezan muchas palabras). */
    private const LETRA_INICIO = 'OoDTZ';

    private const LETRA_FIN = 'OoSBZzGgqb';

    /**
     * Los números que el lector pone en vez de una letra dentro de un nombre («Mar1a», «J0se»): el 0 por la «o», el 3 por
     * la «e», el 4 por la «a», el 5 por la «s», el 8 por la «b». El 1, por la «l» al final («Danie1») y por la «i» en
     * el medio.
     */
    private const NUMEROS_POR_LETRAS = ['0' => 'o', '3' => 'e', '4' => 'a', '5' => 's', '8' => 'b'];

    /** Renglones que son solo un lugar. */
    private const LUGARES = ['cochabamba', 'cbba', 'bolivia', 'la paz', 'santa cruz', 'quillacollo', 'sacaba', 'tiquipaya', 'colcapirhua', 'vinto', 'sipe sipe'];

    /**
     * Lo que se entiende del texto: el nombre, el celular (en E.164 si existe; si no, sus dígitos, para corregirlo) y lo
     * que no se leía bien.
     *
     * @return array{leida: bool, nombre: ?string, celular: ?string, dudas: array<int, string>, motivo: ?string}
     */
    public static function interpretar(string $texto): array
    {
        $renglones = self::renglones($texto);

        [$celular, $celularValido, $celularDuda, $renglonCelular] = self::celular($renglones);
        [$nombre, $nombreDuda] = self::nombre($renglones, $renglonCelular);

        $dudas = [];

        if ($nombre === null || $nombreDuda) {
            $dudas[] = 'nombre';
        }

        if ($celular === null || ! $celularValido || $celularDuda) {
            $dudas[] = 'celular';
        }

        return [
            'leida' => $nombre !== null || $celular !== null,
            'nombre' => $nombre,
            'celular' => $celular,
            'dudas' => $dudas,
            'motivo' => $nombre === null && $celular === null
                ? 'No se encontró el nombre ni el celular en la foto: escribe los datos mirándola.'
                : null,
        ];
    }

    /**
     * Los renglones, limpios y con la parte de la etiqueta a la que pertenecen: «para» (después de «Para»), «de» (después
     * de «De:» o «Remitente») o «nada» (antes de cualquiera).
     *
     * @return array<int, array{texto: string, parte: string}>
     */
    private static function renglones(string $texto): array
    {
        $renglones = [];
        $parte = 'nada';

        foreach (preg_split('/\R/u', $texto) ?: [] as $linea) {
            // Las tabulaciones que pone OCR.space entre palabras, los espacios de más y las viñetas de adelante
            $linea = trim((string) preg_replace('/[\t\x{00A0}\s]+/u', ' ', $linea));
            $linea = trim((string) preg_replace('/^[•·*\-–—°●○◦■□▪>]+\s*/u', '', $linea));

            if ($linea === '') {
                continue;
            }

            if (self::despuesDe($linea, self::PARA) !== null) {
                $parte = 'para';
            } elseif (self::despuesDe($linea, self::DE) !== null) {
                $parte = 'de';
            }

            $renglones[] = ['texto' => $linea, 'parte' => $parte];
        }

        return $renglones;
    }

    /**
     * Si el renglón empieza con esa palabra («Para:», «• Celular»), lo que viene después; si no, null. La viñeta de la
     * etiqueta a veces se lee como una «o» o una «e» suelta.
     */
    private static function despuesDe(string $linea, string $palabras): ?string
    {
        // Detrás, los dos puntos y los puntos o rayas de la línea para escribir («Nombre:..........», «To:____»)
        if (preg_match('/^(?:[oe]\s+)?(?:' . $palabras . ')(?![\p{L}\p{N}])\s*[:;,.\-=_…·]*\s*/iu', $linea, $m) !== 1) {
            return null;
        }

        return trim(mb_substr($linea, mb_strlen($m[0])));
    }

    /**
     * El celular del destinatario: el número, si existe, si hubo que elegir entre varios sin una pista y en qué renglón
     * estaba.
     *
     * @param  array<int, array{texto: string, parte: string}>  $renglones
     * @return array{0: ?string, 1: bool, 2: bool, 3: ?int}
     */
    private static function celular(array $renglones): array
    {
        $candidatos = [];

        foreach ($renglones as $i => $renglon) {
            // El renglón dice «Cel» al empezar (vale para todos sus números), o «Celular:» va solo en el de arriba
            $dice = self::despuesDe($renglon['texto'], self::CELULAR) !== null
                || ($i > 0 && self::despuesDe($renglones[$i - 1]['texto'], self::CELULAR) === '');

            foreach (self::numeros($renglon['texto']) as $numero) {
                $candidatos[] = array_merge($numero, [
                    'renglon' => $i,
                    'parte' => $renglon['parte'],
                    'etiquetado' => $numero['etiquetado'] || $dice,
                ]);
            }
        }

        // Lo que sigue a «De:» o «Remitente» es de quien lo envía: no es el del destinatario
        $deQuienEnvia = array_values(array_filter($candidatos, fn (array $c): bool => $c['parte'] === 'de'));
        $candidatos = array_values(array_filter($candidatos, fn (array $c): bool => $c['parte'] !== 'de'));

        // Salvo que sea el único número y ese renglón no diga ningún nombre: en una etiqueta de regalo («To: Carla» y
        // «From: 70746877») el celular del cliente se escribe donde había lugar. Va como duda. Uno con nombre («De: Tienda
        // Sol 62208746») es del vendedor y nunca se toma
        if ($candidatos === []) {
            foreach ($deQuienEnvia as $c) {
                $resto = self::despuesDe($renglones[$c['renglon']]['texto'], self::DE) ?? $renglones[$c['renglon']]['texto'];

                // Sin ninguna palabra en ese renglón: solo el número
                if ($c['valido'] && preg_match_all('/\p{L}/u', (string) preg_replace('/\d[\dOoIl|SBZzGgqDTb\s\-.()]*/u', '', $resto)) < 3) {
                    return [Telefono::normalizar($c['digitos']), true, true, $c['renglon']];
                }
            }

            return [null, false, false, null];
        }

        $orden = ['para' => 0, 'nada' => 1];
        usort($candidatos, fn (array $a, array $b): int => [! $a['valido'], $orden[$a['parte']], ! $a['etiquetado'], $a['renglon']]
            <=> [! $b['valido'], $orden[$b['parte']], ! $b['etiquetado'], $b['renglon']]);

        $elegido = $candidatos[0];

        // Otro número que existe, distinto y con las mismas pistas: se eligió uno a ciegas
        $empate = collect($candidatos)->contains(fn (array $c): bool => $c['valido'] && $c['digitos'] !== $elegido['digitos']
            && $c['parte'] === $elegido['parte'] && $c['etiquetado'] === $elegido['etiquetado']);

        return [
            $elegido['valido'] ? Telefono::normalizar($elegido['digitos']) : $elegido['digitos'],
            $elegido['valido'],
            $empate || $elegido['corregido'],
            $elegido['renglon'],
        ];
    }

    /**
     * Los números que parecen un celular en un renglón: los dígitos (con las letras que el lector confunde corregidas),
     * si es un celular que existe y si «Cel» o algo parecido va justo antes.
     *
     * @return array<int, array{digitos: string, valido: bool, etiquetado: bool, corregido: bool}>
     */
    public static function numeros(string $linea): array
    {
        // Dos números en un renglón («70012345 o 76543210», «70012345 / 76543210»): la «o» y la «y» de en medio no son
        // un cero ni parte del número
        $linea = (string) preg_replace('/\s+[oOyYóÓ]\s+|[\/,;]/u', ' ¦ ', $linea);

        // Empieza y termina con un dígito; en el medio, espacios, guiones, puntos y las letras que se leen por números.
        // Pegado a «Cel» («Celular70012345») también vale. En las puntas, una letra que se lee por un número («T0012345»,
        // «7001234S») solo si no va pegada a otra letra: así «Tel» o «Zona» no empiezan un número
        if (preg_match_all('/(?:(?<![\p{L}\p{N}])[' . self::LETRA_INICIO . ']|(?<!\p{N})\+?\s*\d)[\dOoIl|SBZzGgqDTb\s\-.()]{5,}(?:\d(?!\p{N})|[' . self::LETRA_FIN . '](?![\p{L}\p{N}]))/u', $linea, $m, PREG_OFFSET_CAPTURE) === 0) {
            return [];
        }

        $numeros = [];

        foreach ($m[0] as [$crudo, $byte]) {
            if (preg_match_all('/\d/', $crudo) < 5) {
                continue;
            }

            $antes = substr($linea, 0, $byte);

            // El carnet, un pedido o un precio no son un celular
            if (preg_match('/' . self::OTRO_NUMERO . '/iu', $antes) === 1) {
                continue;
            }

            $etiquetado = preg_match('/(?:' . self::CELULAR . ')\.?\s*[:#.\-=_…·\s]*$/iu', $antes) === 1;
            $digitos = strtr($crudo, self::LETRAS_POR_NUMEROS);
            $digitos = (string) preg_replace('/\D+/', '', $digitos);

            // El 7 escrito a mano se lee a veces como un 1 («10012345»): ningún celular empieza con 1. Va como duda
            $corregido = false;

            if (strlen($digitos) === 8 && $digitos[0] === '1' && self::existe('7' . substr($digitos, 1))) {
                $digitos = '7' . substr($digitos, 1);
                $corregido = true;
            }

            foreach (self::partir($digitos) as $uno) {
                $numeros[] = ['digitos' => $uno, 'valido' => self::existe($uno), 'etiquetado' => $etiquetado, 'corregido' => $corregido];
            }
        }

        return $numeros;
    }

    /**
     * Los dígitos de una corrida, en números: sin el 591 de adelante, y dos celulares juntos («70012345 76543210»)
     * por separado. Lo que no tiene forma de celular boliviano (7 o 9 dígitos) queda como se leyó, para corregirlo.
     *
     * @return array<int, string>
     */
    private static function partir(string $digitos): array
    {
        if (strlen($digitos) === 11 && str_starts_with($digitos, '591')) {
            return [substr($digitos, 3)];
        }

        if (strlen($digitos) === 16 && self::existe(substr($digitos, 0, 8)) && self::existe(substr($digitos, 8))) {
            return [substr($digitos, 0, 8), substr($digitos, 8)];
        }

        if (strlen($digitos) === 19 && str_starts_with($digitos, '591')) {
            return self::partir(substr($digitos, 3));
        }

        // Uno al que le falta o le sobra un dígito queda, para corregirlo; una fecha o un fijo (4…), no
        return in_array(strlen($digitos), [7, 8, 9], true) && preg_match('/^[5-7]/', $digitos) === 1 ? [$digitos] : [];
    }

    /** ¿Es un celular de Bolivia que existe? (8 dígitos, con lo que dice libphonenumber). */
    private static function existe(string $digitos): bool
    {
        return strlen($digitos) === 8 && preg_match('/^[5-7]/', $digitos) === 1 && Telefono::normalizar($digitos) !== null;
    }

    /**
     * El nombre del destinatario y si es una duda.
     *
     * - Con «Para» (o «Nombre», «To:», «Destinatario», «Cliente»…): lo que sigue, en el mismo renglón o en el de abajo,
     *   sin duda aunque sea un solo nombre («Nombre: Jhos»). Un solo nombre («Para María») se junta con el apellido del
     *   renglón de abajo, si lo hay.
     * - Sin eso (3 de diciembre, a pedido de Franz: «normalmente solo ponen nombre y celular debajo»): el renglón justo
     *   arriba del celular, o el del celular mismo («Ana Rojas 76543210»). Con nombre y apellido no es una duda; partido
     *   en dos renglones («María» y «Fernández López»), se junta. Más lejos del celular, o debajo de él, va como duda.
     *
     * Un nombre en el que hubo que cambiar un número por una letra («Mar1a») va siempre como duda.
     *
     * @param  array<int, array{texto: string, parte: string}>  $renglones
     * @return array{0: ?string, 1: bool}
     */
    private static function nombre(array $renglones, ?int $renglonCelular): array
    {
        foreach ($renglones as $i => $renglon) {
            $resto = self::despuesDe($renglon['texto'], self::PARA);

            if ($resto === null) {
                continue;
            }

            $nombre = self::comoNombre($resto);
            $arreglado = $nombre !== null && self::conNumeroEnPalabra($resto);

            // «Para» solo: el nombre va en el renglón de abajo (antes del celular o de otra etiqueta). «Para María» con el
            // apellido abajo: se juntan
            for ($j = $i + 1; ($nombre === null || self::palabras($nombre) === 1) && $j <= $i + 2 && isset($renglones[$j]); $j++) {
                $abajo = $renglones[$j]['texto'];

                if (self::despuesDe($abajo, self::CELULAR) !== null || self::despuesDe($abajo, self::DE) !== null
                    || self::despuesDe($abajo, self::PARA) !== null) {
                    break;
                }

                $otro = self::comoNombre($abajo);

                if ($otro === null) {
                    // Un renglón que no es un nombre (el número, una dirección) corta el apellido
                    if ($nombre !== null) {
                        break;
                    }

                    continue;
                }

                if ($nombre !== null && self::palabras($nombre) + self::palabras($otro) > 5) {
                    break;
                }

                $nombre = $nombre === null ? $otro : Mayusculas::nombre($nombre . ' ' . $otro);
                $arreglado = $arreglado || self::conNumeroEnPalabra($abajo);
            }

            // Con «Nombre:» o «Para» delante, un nombre solo («Jhos», «Estefani») es lo que escribió quien lo mandó, no
            // algo que se perdió: no va como duda (3 de diciembre, con las etiquetas de las vendedoras)
            if ($nombre !== null) {
                return [$nombre, $arreglado];
            }
        }

        // Sin «Para»: los renglones que parecen un nombre (no los de quien lo envía)
        $posibles = [];
        $arreglados = [];

        foreach ($renglones as $i => $renglon) {
            $texto = $renglon['texto'];

            // Ni lo de quien lo envía, ni un renglón de «Para» que ya se miró, ni el de «Cel»
            if ($renglon['parte'] === 'de' || self::despuesDe($texto, self::DE) !== null
                || self::despuesDe($texto, self::PARA) !== null || self::despuesDe($texto, self::CELULAR) !== null) {
                continue;
            }

            $nombre = self::comoNombre($texto);

            if ($nombre !== null) {
                $posibles[$i] = $nombre;
                $arreglados[$i] = self::conNumeroEnPalabra($texto);
            }
        }

        // Sin un celular cerca, nada: cualquier renglón con dos palabras parecería un nombre
        if ($renglonCelular === null) {
            return [null, true];
        }

        $c = $renglonCelular;

        // En el renglón del celular («Ana Rojas 76543210»)
        if (isset($posibles[$c])) {
            return [$posibles[$c], self::palabras($posibles[$c]) < 2 || $arreglados[$c]];
        }

        // Justo arriba del celular: lo normal en una etiqueta escrita a mano. Partido en dos renglones, se juntan
        if (isset($posibles[$c - 1])) {
            $nombre = $posibles[$c - 1];
            $arreglado = $arreglados[$c - 1];

            if (isset($posibles[$c - 2]) && (self::palabras($nombre) === 1 || self::palabras($posibles[$c - 2]) === 1)
                && self::palabras($nombre) + self::palabras($posibles[$c - 2]) <= 5) {
                $nombre = Mayusculas::nombre($posibles[$c - 2] . ' ' . $nombre);
                $arreglado = $arreglado || $arreglados[$c - 2];
            }

            return [$nombre, self::palabras($nombre) < 2 || $arreglado];
        }

        // Más arriba, o justo debajo del celular: se adivina, y va como duda
        foreach ([$c - 2, $c - 3, $c + 1] as $i) {
            if (isset($posibles[$i])) {
                return [$posibles[$i], true];
            }
        }

        return [null, true];
    }

    /** Cuántas palabras tiene un nombre. */
    private static function palabras(string $nombre): int
    {
        return count(preg_split('/\s+/u', trim($nombre)) ?: []);
    }

    /** ¿Hay una palabra con letras y un número en medio, como «Mar1a»? (comoNombre lo cambia por la letra). */
    private static function conNumeroEnPalabra(string $texto): bool
    {
        foreach (preg_split('/[^\p{L}\p{N}]+/u', $texto) ?: [] as $palabra) {
            if (self::letraPorNumero($palabra) !== $palabra) {
                return true;
            }
        }

        return false;
    }

    /**
     * Una palabra con al menos 3 letras y un solo número de los que el lector confunde con una letra, con la letra en su
     * lugar («Mar1a» → «Maria», «Danie1» → «Daniel»). Lo demás queda igual: «K3A7UV» (un código) o «70012345».
     */
    private static function letraPorNumero(string $palabra): string
    {
        if (preg_match_all('/\p{L}/u', $palabra) < 3 || preg_match_all('/\p{N}/u', $palabra) !== 1
            || preg_match('/^\p{L}*[013458]\p{L}*$/u', $palabra) !== 1) {
            return $palabra;
        }

        if (str_contains($palabra, '1')) {
            return (string) preg_replace(['/1$/u', '/1/u'], ['l', 'i'], $palabra);
        }

        return strtr($palabra, self::NUMEROS_POR_LETRAS);
    }

    /**
     * El texto como un nombre, si lo parece: sin los números, sin «Sr.» ni «Cel», con letras de verdad, de una a seis
     * palabras y sin lo que no va en un nombre (una dirección, un precio, «encarbox.org»). Si no, null.
     */
    public static function comoNombre(string $texto): ?string
    {
        // «Mar1a» → «Maria»: un número en medio de una palabra que es un nombre
        $texto = (string) preg_replace_callback('/[\p{L}\p{N}]+/u', fn (array $m): string => self::letraPorNumero($m[0]), $texto);

        $plano = Str::lower(Str::ascii($texto));

        if ($plano === '' || preg_match('/@|https?:|www\.|\.(?:com|org|bo|net)\b/', $plano) === 1) {
            return null;
        }

        // Un código como ENB-K3A7UV o R-01005: letras y números juntos
        if (preg_match('/\b(?=[a-z]*\d)(?=\d*[a-z])[a-z\d]{4,}\b/', $plano) === 1 || preg_match('/\benb\b/', $plano) === 1) {
            return null;
        }

        // Lo que va después de «Cel» en el mismo renglón («Ana Rojas Cel 76543210») no es parte del nombre
        $texto = (string) preg_replace('/\s(?:' . self::CELULAR . ')\b.*$/iu', '', ' ' . $texto);

        // Sin los números ni los signos: solo letras, espacios, apóstrofos y guiones
        $texto = (string) preg_replace('/[^\p{L}\s\'’\-]/u', ' ', $texto);
        $texto = trim((string) preg_replace('/\s+/u', ' ', $texto), " -'’");

        // Sin el tratamiento de adelante
        $texto = trim((string) preg_replace('/^(?:se[nñ]orita|se[nñ]ora|se[nñ]or|srta|sra|sr|don|do[nñ]a|lic|ing|dra|dr)\s+/iu', '', $texto));

        $palabras = $texto === '' ? [] : explode(' ', $texto);
        $letras = preg_match_all('/\p{L}/u', $texto);

        if ($letras < 3 || count($palabras) > 6 || mb_strlen($texto) > 60) {
            return null;
        }

        // Una palabra suelta de dos letras o menos no es un nombre, ni muchas letras sueltas
        $largas = array_filter($palabras, fn (string $p): bool => mb_strlen($p) >= 2);

        if ($largas === [] || count($largas) < count($palabras) / 2) {
            return null;
        }

        $planas = array_map(fn (string $p): string => Str::lower(Str::ascii($p)), $palabras);

        if (array_intersect($planas, self::RUIDO) !== [] || in_array(implode(' ', $planas), self::LUGARES, true)) {
            return null;
        }

        // Lo escrito a mano trae mayúsculas en medio de una palabra («EsTefani»): se dejan solo las de adelante. «McDonald»
        // y «MacArthur» se quedan como están
        $palabras = array_map(fn (string $p): string => preg_match('/^(?:Mc|Mac)\p{Lu}/u', $p) !== 1 && preg_match('/^.\p{Ll}*\p{Lu}/u', $p) === 1
            && preg_match('/\p{Ll}/u', $p) === 1
            ? mb_strtoupper(mb_substr($p, 0, 1)) . mb_strtolower(mb_substr($p, 1))
            : $p, $palabras);

        return Mayusculas::nombre(implode(' ', $palabras));
    }
}
