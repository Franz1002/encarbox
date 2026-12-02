<?php

namespace App\Services;

use App\Support\Demo;
use App\Support\Telefono;
use App\Support\TextoDeEtiqueta;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Lee la foto de una etiqueta (Registrar con la cámara del celular, 2 de diciembre, a pedido de Franz) con OCR.space,
 * que es gratis: 25.000 fotos al mes, sin tarjeta (lo eligió Franz: «tiene que ser gratis»). OCR.space devuelve todo el
 * texto que ve; el nombre y el celular los saca App\Support\TextoDeEtiqueta. Va por el cliente HTTP de Laravel, como
 * Meta y openrouteservice: así las pruebas no salen a internet (Http::preventStrayRequests).
 *
 * OCR.space tiene varios motores: el 3 lee la letra a mano y el 2, la impresa. Se prueba el primero de
 * config('services.ocrspace.motores') y, si falla o no encuentra nada, el siguiente, sin pasar de SEGUNDOS_EN_TOTAL: la
 * persona espera con la foto en «Leyendo…». Lo que no se pudo leer dice por qué, en palabras del personal, y la foto
 * llega igual a la PC para escribir los datos mirándola.
 *
 * Sin la clave no lee. En la demo tampoco: inventa un nombre y un celular, sin salir a internet.
 */
class LecturaEtiquetas
{
    public const URL = 'https://api.ocr.space/parse/image';

    /** Lo más que se espera por foto, sumando los motores: PHP corta un pedido a los 30 segundos. */
    public const SEGUNDOS_EN_TOTAL = 26;

    /** El plan gratis no acepta fotos de más de 1 MB (CapturaEtiquetas las achica antes). */
    public const BYTES_MAXIMO = 1_000_000;

    /** Nombres y celulares inventados para la demo (los celulares, como los de los datos de ejemplo: +5917001…). */
    private const DEMO = [
        ['Gabriela Rojas', '70010071'],
        ['Marco Antonio Vargas', '70010072'],
        ['Lucía Fernández', '70010073'],
        ['Jorge Quispe', '70010074'],
        ['Daniela Mamani', '70010075'],
        ['Rodrigo Salazar', '70010076'],
        ['Carla Gutiérrez', '70010077'],
        ['Pedro Choque', '70010078'],
    ];

    /** ¿Se leen las fotos? Con la clave puesta, o en la demo (que inventa lo leído). */
    public static function activa(): bool
    {
        return Demo::activo() || filled(config('services.ocrspace.key'));
    }

    /** ¿Leer gasta del cupo gratis de OCR.space? Con la clave y fuera de la demo: cuenta para el tope del día. */
    public static function gastaCupo(): bool
    {
        return ! Demo::activo() && filled(config('services.ocrspace.key'));
    }

    /** Los motores de OCR.space, en el orden en que se prueban («3,2»). @return array<int, int> */
    public static function motores(): array
    {
        $motores = array_values(array_unique(array_filter(
            array_map('intval', explode(',', (string) config('services.ocrspace.motores', '3,2'))),
            fn (int $motor): bool => in_array($motor, [1, 2, 3], true),
        )));

        return $motores !== [] ? $motores : [3, 2];
    }

    /**
     * Lee la foto (sus bytes, JPEG o PNG). Devuelve el nombre (con sus mayúsculas), el celular en E.164 si existe (si
     * no, sus dígitos, para corregirlo), lo que no se leía bien, todo el texto que se leyó y, si no se pudo leer, por qué.
     * «modelo» dice con qué motor se leyó (cuenta para el tope del día).
     *
     * @return array{leida: bool, nombre: ?string, celular: ?string, dudas: array<int, string>, motivo: ?string, modelo: ?string, texto: ?string}
     */
    public static function leer(string $imagen, string $tipo = 'image/jpeg'): array
    {
        if (Demo::activo()) {
            return self::deLaDemo();
        }

        if (! filled(config('services.ocrspace.key'))) {
            return self::sinLeer('La lectura automática no está activada: escribe los datos mirando la foto.');
        }

        if (strlen($imagen) > self::BYTES_MAXIMO) {
            return self::sinLeer('La foto es muy pesada para leerla: escribe los datos mirándola.');
        }

        // El tope de PHP en un pedido de la página (30 segundos en el hosting), si deja cambiarlo: lo que se espera ya está
        // contado. Solo si hay un tope menor: en la consola no hay ninguno, y ponérselo cortaría la cola o las pruebas
        $tope = (int) ini_get('max_execution_time');

        if ($tope > 0 && $tope < 60) {
            @set_time_limit(60);
        }

        $hasta = microtime(true) + self::SEGUNDOS_EN_TOTAL;
        $mejor = null;
        $motivo = null;
        $usado = null;

        foreach (self::motores() as $motor) {
            $quedan = $hasta - microtime(true);

            if ($quedan < 5) {
                break;
            }

            $usado = 'ocrspace-' . $motor;
            [$texto, $motivo, $final] = self::pedir($imagen, $tipo, $motor, (int) min(20, floor($quedan)));

            if ($texto !== null) {
                $leido = TextoDeEtiqueta::interpretar($texto) + ['modelo' => $usado, 'texto' => Str::limit(trim($texto), 2000, '')];

                if ($mejor === null || self::puntos($leido) > self::puntos($mejor)) {
                    $mejor = $leido;
                }

                // Con el nombre y un celular que existe no hace falta otro motor
                if ($leido['nombre'] !== null && $leido['celular'] !== null && ! in_array('celular', $leido['dudas'], true)) {
                    break;
                }
            }

            // Una clave que no sirve o el cupo agotado no se arreglan con otro motor
            if ($final) {
                break;
            }
        }

        return $mejor ?? self::sinLeer($motivo ?? 'No se pudo leer esta foto: escribe los datos mirándola.', $usado);
    }

    /**
     * Lo que se le manda a OCR.space: la foto y cómo leerla (en español, renglón por renglón y enderezándola si está de
     * costado). Devuelve el texto o por qué no, y si no vale la pena probar otro motor.
     *
     * @return array{0: ?string, 1: ?string, 2: bool}
     */
    private static function pedir(string $imagen, string $tipo, int $motor, int $segundos): array
    {
        try {
            $respuesta = Http::withHeaders(['apikey' => (string) config('services.ocrspace.key')])
                ->acceptJson()
                ->connectTimeout(6)
                ->timeout(max(5, $segundos))
                ->attach('file', $imagen, $tipo === 'image/png' ? 'etiqueta.png' : 'etiqueta.jpg', ['Content-Type' => $tipo])
                ->post(self::url(), [
                    'language' => 'spa',
                    'OCREngine' => (string) $motor,
                    'isTable' => 'true',
                    'detectOrientation' => 'true',
                    'scale' => 'true',
                    'isOverlayRequired' => 'false',
                ]);
        } catch (ConnectionException $e) {
            Log::warning('Etiquetas: OCR.space no respondió (motor ' . $motor . ': ' . self::corto($e->getMessage()) . ')');

            return [null, 'El servicio de lectura no respondió y esta foto no se leyó: escribe los datos mirándola.', false];
        } catch (\Throwable $e) {
            Log::warning('Etiquetas: no se pudo pedir la lectura a OCR.space (' . self::corto($e->getMessage()) . ')');

            return [null, 'No se pudo leer esta foto: escribe los datos mirándola.', false];
        }

        $json = $respuesta->json();

        // El aviso de que se pasó el límite viene como texto, no como JSON
        if (! is_array($json)) {
            $cuerpo = self::corto((string) $respuesta->body());
            Log::warning('Etiquetas: OCR.space respondió ' . $respuesta->status() . ($cuerpo !== '' ? ' (' . $cuerpo . ')' : ''));

            return self::motivo($respuesta->status(), $cuerpo);
        }

        $errores = $json['ErrorMessage'] ?? '';
        $error = is_array($errores) ? implode(' ', array_filter($errores, 'is_string')) : (string) $errores;

        if (! $respuesta->successful() || ($json['IsErroredOnProcessing'] ?? false) === true || (int) ($json['OCRExitCode'] ?? 1) > 2) {
            Log::warning('Etiquetas: OCR.space no leyó la foto (motor ' . $motor . ', ' . $respuesta->status() . ($error !== '' ? ': ' . self::corto($error) : '') . ')');

            return self::motivo($respuesta->status(), $error);
        }

        $texto = collect((array) ($json['ParsedResults'] ?? []))
            ->map(fn ($resultado): string => is_array($resultado) ? (string) ($resultado['ParsedText'] ?? '') : '')
            ->implode("\n");

        return [$texto, null, false];
    }

    /**
     * Por qué no se leyó, en palabras del personal, y si es algo que otro motor no arregla (la clave, el cupo).
     *
     * @return array{0: null, 1: string, 2: bool}
     */
    private static function motivo(int $estado, string $error): array
    {
        $error = Str::lower($error);

        if (str_contains($error, 'api key') || str_contains($error, 'apikey') || $estado === 401) {
            return [null, 'La clave de la lectura automática no sirve: avísale al administrador. Escribe los datos mirando la foto.', true];
        }

        if (str_contains($error, 'maximum') || str_contains($error, 'limit') || in_array($estado, [403, 429], true)) {
            return [null, 'Se acabó por ahora el cupo gratis de la lectura: escribe los datos mirando la foto.', true];
        }

        if (str_contains($error, 'file size') || str_contains($error, 'size limit')) {
            return [null, 'La foto es muy pesada para leerla: escribe los datos mirándola.', true];
        }

        if (str_contains($error, 'timed out') || str_contains($error, 'timeout') || $estado >= 500) {
            return [null, 'El servicio de lectura está ocupado y esta foto no se leyó: escribe los datos mirándola.', false];
        }

        return [null, 'No se pudo leer esta foto: escribe los datos mirándola.', false];
    }

    /** Cuánto sirve una lectura: el nombre vale 1, un celular que existe 2 y uno dudoso 1. */
    private static function puntos(array $leido): int
    {
        return ($leido['nombre'] !== null ? 1 : 0)
            + ($leido['celular'] !== null ? (in_array('celular', $leido['dudas'], true) ? 1 : 2) : 0);
    }

    private static function url(): string
    {
        $url = trim((string) config('services.ocrspace.url'));

        return $url !== '' ? $url : self::URL;
    }

    /** @return array{leida: bool, nombre: ?string, celular: ?string, dudas: array<int, string>, motivo: ?string, modelo: ?string, texto: ?string} */
    private static function sinLeer(string $motivo, ?string $modelo = null): array
    {
        return ['leida' => false, 'nombre' => null, 'celular' => null, 'dudas' => [], 'motivo' => $motivo, 'modelo' => $modelo, 'texto' => null];
    }

    /** En la demo: un nombre y un celular inventados, y a veces una duda, para que se vea cómo se marca. */
    private static function deLaDemo(): array
    {
        [$nombre, $celular] = self::DEMO[array_rand(self::DEMO)];

        return [
            'leida' => true,
            'nombre' => $nombre,
            'celular' => Telefono::normalizar($celular),
            'dudas' => random_int(1, 4) === 1 ? ['celular'] : [],
            'motivo' => null,
            'modelo' => 'demo',
            'texto' => null,
        ];
    }

    private static function corto(string $texto): string
    {
        return Str::limit(trim((string) preg_replace('/\s+/', ' ', $texto)), 160);
    }
}
