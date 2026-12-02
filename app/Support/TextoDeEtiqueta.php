<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Saca de lo que leyó OCR.space en la foto de una etiqueta para quién es el paquete y su celular (Registrar con la
 * cámara del celular, 2 de diciembre). OCR.space devuelve el texto renglón por renglón, sin decir qué es qué: esto lo
 * decide, con lo que suelen decir las etiquetas («Para», «Cel», «De:»).
 *
 * - El celular: un número de Bolivia de 8 dígitos (con o sin el +591, con espacios o guiones), corrigiendo las letras que
 *   el lector confunde con números («7OO1 2345»). Nunca el de quien lo envía: lo que va después de «De:», «Remitente» o
 *   «Envía» no se toma (sería el del vendedor, y el aviso le llegaría a él). Con varios, el que dice «Cel» o el que va
 *   después de «Para».
 * - El nombre: lo que sigue a «Para», «Destinatario», «Cliente» o «Nombre», en el mismo renglón o en el siguiente. Sin
 *   eso, el renglón que parece un nombre más cerca del celular.
 *
 * Lo que adivina (un nombre sin «Para», dos celulares sin «Cel», un número que no existe) va como duda: la PC lo marca
 * para revisarlo al lado de la foto. Las mayúsculas del nombre, como en el registro (App\Support\Mayusculas).
 */
class TextoDeEtiqueta
{
    /** Lo que dice para quién es. «Sr.», «Sra.» y «Srta.», también. */
    private const PARA = 'para|destinatari[oa]s?|destino|cliente|entregar\s+a|entrega\s+a|nombre|recibe|se[nñ]orita|se[nñ]ora|se[nñ]or|srta|sra|sr';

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
        'sucursal', 'oficina', 'horario', 'gmail', 'hotmail', 'que', 'es',
        // Las palabras de las etiquetas mismas, cuando quedan solas
        'para', 'nombre', 'destino', 'cliente', 'recibe', 'entregar', 'telf', 'tel', 'wsp', 'wpp', 'nro', 'numero', 'movil',
        'contacto', 'senor', 'senora', 'senorita',
    ];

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
        if (preg_match('/^(?:[oe]\s+)?(?:' . $palabras . ')(?![\p{L}\p{N}])\s*[:;,.\-=]?\s*/iu', $linea, $m) !== 1) {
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

        // Lo que sigue a «De:» o «Remitente» es de quien lo envía: nunca es el del destinatario
        $candidatos = array_values(array_filter($candidatos, fn (array $c): bool => $c['parte'] !== 'de'));

        if ($candidatos === []) {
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
            $empate,
            $elegido['renglon'],
        ];
    }

    /**
     * Los números que parecen un celular en un renglón: los dígitos (con las letras que el lector confunde corregidas),
     * si es un celular que existe y si «Cel» o algo parecido va justo antes.
     *
     * @return array<int, array{digitos: string, valido: bool, etiquetado: bool}>
     */
    public static function numeros(string $linea): array
    {
        // Dos números en un renglón («70012345 o 76543210», «70012345 / 76543210»): la «o» y la «y» de en medio no son
        // un cero ni parte del número
        $linea = (string) preg_replace('/\s+[oOyYóÓ]\s+|[\/,;]/u', ' ¦ ', $linea);

        // Empieza y termina con un dígito; en el medio, espacios, guiones, puntos y las letras que se leen por números.
        // Pegado a «Cel» («Celular70012345») también vale
        if (preg_match_all('/(?<!\p{N})\+?\s*\d[\dOoIl|SB\s\-.()]{5,}\d(?!\p{N})/u', $linea, $m, PREG_OFFSET_CAPTURE) === 0) {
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

            $etiquetado = preg_match('/(?:' . self::CELULAR . ')\.?\s*[:#.\-=]?\s*$/iu', $antes) === 1;
            $digitos = strtr($crudo, ['O' => '0', 'o' => '0', 'I' => '1', 'l' => '1', '|' => '1', 'S' => '5', 'B' => '8']);
            $digitos = (string) preg_replace('/\D+/', '', $digitos);

            foreach (self::partir($digitos) as $uno) {
                $numeros[] = ['digitos' => $uno, 'valido' => self::existe($uno), 'etiquetado' => $etiquetado];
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
     * El nombre del destinatario y si es una duda: lo que sigue a «Para» (o «Destinatario», «Cliente»…), en el mismo
     * renglón o en el siguiente; sin eso, el renglón que parece un nombre más cerca del celular, que va como duda.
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

            // «Para» solo: el nombre va en el renglón de abajo (antes del celular o de otra etiqueta)
            for ($j = $i + 1; $nombre === null && $j <= $i + 2 && isset($renglones[$j]); $j++) {
                $abajo = $renglones[$j]['texto'];

                if (self::despuesDe($abajo, self::CELULAR) !== null || self::despuesDe($abajo, self::DE) !== null
                    || self::despuesDe($abajo, self::PARA) !== null) {
                    break;
                }

                $nombre = self::comoNombre($abajo);
            }

            if ($nombre !== null) {
                return [$nombre, ! str_contains($nombre, ' ')];
            }
        }

        // Sin «Para»: los renglones que parecen un nombre (no los de quien lo envía)
        $posibles = [];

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
            }
        }

        // El del renglón del celular («Ana Rojas 76543210») o el más cercano arriba de él. Sin un celular cerca, nada:
        // cualquier renglón con dos palabras parecería un nombre
        if ($renglonCelular !== null) {
            for ($i = $renglonCelular; $i >= max(0, $renglonCelular - 3); $i--) {
                if (isset($posibles[$i])) {
                    return [$posibles[$i], true];
                }
            }
        }

        return [null, true];
    }

    /**
     * El texto como un nombre, si lo parece: sin los números, sin «Sr.» ni «Cel», con letras de verdad, de una a seis
     * palabras y sin lo que no va en un nombre (una dirección, un precio, «encarbox.org»). Si no, null.
     */
    public static function comoNombre(string $texto): ?string
    {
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

        return Mayusculas::nombre($texto);
    }
}
