<?php

namespace App\Support;

/**
 * Lee los bytes que irían a la térmica (ESC/POS, los que arma TicketTermico) y los devuelve como renglones para
 * dibujarlos en una página: el texto con su negrita, su tamaño y su alineación, el QR con su contenido, los talones
 * (que son imágenes) y los cortes de papel. Es para la demo (App\Support\Demo), donde no hay impresora: así se ve
 * en la pantalla lo mismo que saldría en el papel.
 *
 * Entiende los comandos que usa TicketTermico; uno que no conoce se salta, y lo que no es un comando es texto, en la
 * página de códigos de la impresora (CP437, la de fábrica de mike42/escpos-php).
 */
class TicketEnTexto
{
    private const ESC = "\x1b";

    private const GS = "\x1d";

    /** Comandos ESC con un número detrás (alineación, negrita, letra, modo, subrayado, avance, página de códigos…). */
    private const ESC_CON_UNO = ['a', 'E', 'M', '!', '-', 'd', 'e', 'r', '3', 'G', 'R', 'J', 'U', 'V', '{', 't'];

    /** Las páginas de códigos que puede elegir ESC t, para leer los acentos. */
    private const PAGINAS = [0 => 'CP437', 2 => 'CP850', 16 => 'CP1252'];

    /**
     * @return array<int, array{tipo: string, texto?: string, alinear?: string, partes?: array<int, array{texto: string, negrita: bool, grande: bool, chica: bool}>, contenido?: string, numero?: int}>
     */
    public static function renglones(string $bytes): array
    {
        $renglones = [];
        $partes = [];
        $alinear = 'izquierda';
        $negrita = false;
        $grande = false;
        $chica = false;
        $pagina = 'CP437';
        $imagen = 0;
        $qr = '';
        $texto = '';
        $largo = strlen($bytes);

        $cerrarParte = function () use (&$texto, &$partes, &$negrita, &$grande, &$chica, &$pagina): void {
            if ($texto === '') {
                return;
            }

            $leido = @iconv($pagina, 'UTF-8//IGNORE', $texto);
            $partes[] = ['texto' => $leido === false ? $texto : $leido, 'negrita' => $negrita, 'grande' => $grande, 'chica' => $chica];
            $texto = '';
        };

        $cerrarRenglon = function () use (&$partes, &$renglones, &$alinear, $cerrarParte): void {
            $cerrarParte();
            $renglones[] = ['tipo' => 'texto', 'alinear' => $alinear, 'partes' => $partes];
            $partes = [];
        };

        for ($i = 0; $i < $largo; $i++) {
            $c = $bytes[$i];

            if ($c === "\n") {
                $cerrarRenglon();

                continue;
            }

            if ($c === self::ESC && $i + 1 < $largo) {
                $cerrarParte();
                $comando = $bytes[++$i];

                if ($comando === '@') {
                    [$alinear, $negrita, $grande, $chica, $pagina] = ['izquierda', false, false, false, 'CP437'];
                } elseif ($comando === 'p') {
                    $i += 3;
                } elseif (in_array($comando, self::ESC_CON_UNO, true) && $i + 1 < $largo) {
                    $n = ord($bytes[++$i]);

                    // Avanzar n renglones: termina el que estaba y deja los demás en blanco
                    if ($comando === 'd') {
                        $cerrarRenglon();

                        for ($k = 1; $k < min($n, 10); $k++) {
                            $renglones[] = ['tipo' => 'texto', 'alinear' => 'izquierda', 'partes' => []];
                        }

                        continue;
                    }

                    match ($comando) {
                        'a' => $alinear = [0 => 'izquierda', 1 => 'centro', 2 => 'derecha', 48 => 'izquierda', 49 => 'centro', 50 => 'derecha'][$n] ?? 'izquierda',
                        'E', 'G' => $negrita = ($n & 1) === 1,
                        'M' => $chica = ($n & 1) === 1,
                        // ESC ! junta la letra chica, la negrita y el doble tamaño en un solo número
                        '!' => [$chica, $negrita, $grande] = [($n & 1) === 1, ($n & 8) === 8, ($n & 48) !== 0],
                        't' => $pagina = self::PAGINAS[$n] ?? 'CP437',
                        default => null,
                    };
                }

                continue;
            }

            if ($c === self::GS && $i + 1 < $largo) {
                $cerrarParte();
                $comando = $bytes[++$i];

                if ($comando === '!' && $i + 1 < $largo) {
                    $grande = ord($bytes[++$i]) !== 0;
                } elseif ($comando === 'V' && $i + 1 < $largo) {
                    // Corte de papel: con 65 o 66 lleva un número más (cuánto avanza antes de cortar)
                    $m = ord($bytes[++$i]);
                    $i += in_array($m, [65, 66], true) ? 1 : 0;
                    $partes === [] || $cerrarRenglon();
                    $renglones[] = ['tipo' => 'corte'];
                } elseif ($comando === 'v' && $i + 6 < $largo) {
                    // Imagen (el talón): GS v 0 m xL xH yL yH y sus datos, que se saltan
                    $ancho = ord($bytes[$i + 3]) + ord($bytes[$i + 4]) * 256;
                    $alto = ord($bytes[$i + 5]) + ord($bytes[$i + 6]) * 256;
                    $i += 6 + $ancho * $alto;
                    $partes === [] || $cerrarRenglon();
                    $renglones[] = ['tipo' => 'imagen', 'numero' => $imagen++];
                } elseif ($comando === '(' && $i + 3 < $largo) {
                    // GS ( k: el QR. Primero se guarda su contenido (fn 80) y después se imprime (fn 81)
                    $funcion = $bytes[$i + 1];
                    $datos = ord($bytes[$i + 2]) + ord($bytes[$i + 3]) * 256;
                    $cuerpo = substr($bytes, $i + 4, $datos);
                    $i += 3 + $datos;

                    if ($funcion === 'k' && strlen($cuerpo) >= 2) {
                        if (ord($cuerpo[1]) === 80) {
                            $qr = substr($cuerpo, 3);
                        } elseif (ord($cuerpo[1]) === 81) {
                            $partes === [] || $cerrarRenglon();
                            $renglones[] = ['tipo' => 'qr', 'alinear' => $alinear, 'contenido' => $qr];
                        }
                    }
                } elseif (in_array($comando, ['B', 'H', 'f', 'h', 'w', 'L', 'P'], true)) {
                    $i++;
                }

                continue;
            }

            // Otros caracteres de control (tabulación aparte) no se ven en el papel
            if (ord($c) < 32 && $c !== "\t") {
                continue;
            }

            $texto .= $c;
        }

        if ($texto !== '' || $partes !== []) {
            $cerrarRenglon();
        }

        // Los renglones vacíos del final (el avance antes del corte) no hacen falta
        while ($renglones !== [] && ($ultimo = end($renglones))['tipo'] === 'texto' && $ultimo['partes'] === []) {
            array_pop($renglones);
        }

        return $renglones;
    }

    /** Solo el texto, un renglón por línea (para las pruebas y para buscar en él). */
    public static function texto(string $bytes): string
    {
        return collect(self::renglones($bytes))
            ->map(fn (array $r): string => match ($r['tipo']) {
                'texto' => implode('', array_column($r['partes'], 'texto')),
                'qr' => '[QR: ' . $r['contenido'] . ']',
                'imagen' => '[talón]',
                default => '---- corte ----',
            })
            ->implode("\n");
    }
}
