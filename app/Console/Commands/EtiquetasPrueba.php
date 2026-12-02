<?php

namespace App\Console\Commands;

use App\Services\LecturaEtiquetas;
use App\Support\Telefono;
use Illuminate\Console\Command;

/**
 * Prueba la lectura de las etiquetas (Registrar con la cámara del celular): le manda a OCR.space una etiqueta de ejemplo,
 * dibujada aquí con letra impresa, y dice qué leyó. Sirve para saber si la clave OCR_SPACE_KEY quedó bien puesta, sin
 * mostrarla; lo corre solo scripts/hosting/clave-lectura.sh al guardarla. Con la ruta de una foto, lee esa
 * («--texto» muestra además todo lo que leyó: sirve para ver por qué un nombre salió mal).
 */
class EtiquetasPrueba extends Command
{
    protected $signature = 'etiquetas:prueba
        {foto? : Una foto de una etiqueta (si no, una de ejemplo)}
        {--texto : Muestra también todo el texto que leyó}';

    protected $description = 'Prueba la lectura de etiquetas con OCR.space (y la clave OCR_SPACE_KEY), sin mostrarla';

    /** Lo que dice la etiqueta de ejemplo, y lo que se tiene que leer. */
    public const NOMBRE = 'María Fernández';

    public const CELULAR = '70012345';

    public function handle(): int
    {
        if (! LecturaEtiquetas::activa()) {
            $this->error('Falta la clave OCR_SPACE_KEY. Para ponerla: bash scripts/hosting/clave-lectura.sh');

            return self::FAILURE;
        }

        $ruta = $this->argument('foto');

        if (is_string($ruta) && $ruta !== '') {
            $bytes = is_file($ruta) ? (string) @file_get_contents($ruta) : '';
            $tipo = (string) (@getimagesize($ruta)['mime'] ?? 'image/jpeg');

            if ($bytes === '') {
                $this->error('No se encontró esa foto.');

                return self::FAILURE;
            }
        } else {
            $bytes = self::etiquetaDeEjemplo();
            $tipo = 'image/jpeg';

            if ($bytes === null) {
                $this->error('No se pudo dibujar la etiqueta de ejemplo (falta GD en PHP). Prueba con la ruta de una foto.');

                return self::FAILURE;
            }
        }

        $lectura = LecturaEtiquetas::leer($bytes, $tipo);

        if (! $lectura['leida']) {
            $this->error((string) $lectura['motivo']);
            $this->line('El detalle queda en storage/logs, en las líneas con "Etiquetas:".');

            return self::FAILURE;
        }

        $this->info('La lectura funciona.');
        $this->line('Leyó: ' . ($lectura['nombre'] ?? 'sin nombre') . ' · '
            . (filled($lectura['celular']) ? Telefono::corto($lectura['celular']) : 'sin celular')
            . ($lectura['dudas'] !== [] ? ' (con dudas: ' . implode(' y ', $lectura['dudas']) . ')' : '')
            . ' · ' . $lectura['modelo']);

        if ($ruta === null) {
            $bien = $lectura['celular'] === Telefono::normalizar(self::CELULAR) && $lectura['nombre'] !== null
                && mb_strtolower((string) $lectura['nombre']) === mb_strtolower(self::NOMBRE);
            $this->line($bien
                ? 'Leyó bien la etiqueta de ejemplo (letra impresa). La letra a mano se ve con las etiquetas de verdad.'
                : 'La etiqueta de ejemplo decía ' . self::NOMBRE . ' · ' . self::CELULAR . ': revisa lo que leyó.');
        }

        if ($this->option('texto') && filled($lectura['texto'] ?? null)) {
            $this->newLine();
            $this->line('Todo lo que leyó:');
            $this->line((string) $lectura['texto']);
        }

        return self::SUCCESS;
    }

    /**
     * Una etiqueta como la de Encarbox, llenada: «Para María Fernández» y «Celular 7001 2345», con letra impresa
     * (Liberation Sans, la del talón). En JPEG. Sin GD, null.
     */
    public static function etiquetaDeEjemplo(): ?string
    {
        if (! function_exists('imagecreatetruecolor') || ! function_exists('imagettftext')) {
            return null;
        }

        $fuente = resource_path('fuentes/LiberationSans-Regular.ttf');
        $negrita = resource_path('fuentes/LiberationSans-Bold.ttf');

        if (! is_file($fuente) || ! is_file($negrita)) {
            return null;
        }

        $imagen = imagecreatetruecolor(1200, 600);
        $blanco = imagecolorallocate($imagen, 255, 255, 255);
        $azul = imagecolorallocate($imagen, 0, 17, 71);
        $verde = imagecolorallocate($imagen, 0, 179, 131);
        imagefill($imagen, 0, 0, $blanco);
        imagesetthickness($imagen, 6);
        imagerectangle($imagen, 20, 20, 1180, 580, $verde);

        imagettftext($imagen, 40, 0, 70, 110, $azul, $negrita, 'ENCARBOX');
        imagettftext($imagen, 26, 0, 860, 105, $verde, $negrita, 'encarbox.org');
        imagettftext($imagen, 44, 0, 70, 300, $azul, $negrita, 'Para');
        imagettftext($imagen, 52, 0, 300, 300, $azul, $fuente, self::NOMBRE);
        imagettftext($imagen, 44, 0, 70, 470, $azul, $negrita, 'Celular');
        imagettftext($imagen, 52, 0, 360, 470, $azul, $fuente, substr(self::CELULAR, 0, 4) . ' ' . substr(self::CELULAR, 4));

        ob_start();
        imagejpeg($imagen, null, 90);
        $jpeg = (string) ob_get_clean();
        imagedestroy($imagen);

        return $jpeg !== '' ? $jpeg : null;
    }
}
