<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\Vendedor;
use App\Support\Telefono;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * El logo de cada vendedor (2 de diciembre, a pedido de Franz: «queremos poner a sus aplicaciones su logo una vez me
 * pasen, sería más fácil subirlo al sistema y hacerle el cambio automáticamente»).
 *
 * Lo que eligió Franz: lo sube el personal en Vendedores o el vendedor desde su página; va en el ícono de la app de su
 * página, arriba en su página y en la lista de Vendedores; y sin logo, todo sigue con el cubo de Encarbox.
 *
 * Del logo que llega se arman los íconos con GD (armar()): se endereza, se le recorta el borde vacío y se pone al
 * centro de un cuadrado de su mismo fondo (blanco si es transparente; azul si el logo es claro), con aire alrededor
 * para que el celular no le corte las puntas al redondearlo. Una foto (sin un fondo parejo) llena el cuadrado. Se
 * guardan solo los íconos, sin los datos de la cámara, en storage/app/private/vendedores/{id}/{versión}: cada logo nuevo
 * va en una carpeta nueva, y su versión va en la dirección, así el celular no se queda con el de antes.
 *
 * Se sirven por su enlace (ruta vendedor.icono, para el manifiesto y su página, que se abren sin sesión) y, en el panel,
 * por su número con la sesión (filament.admin.vendedor.logo). Quién lo subió queda en el vendedor (`logo_por`; sin
 * nadie, el propio vendedor) y lo que hace el personal, en la bitácora («vendedores»).
 */
final class LogoVendedor
{
    public const TIPOS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    public const MAX_MB = 5;

    /** Los íconos que se arman de cada logo, con su lado en píxeles. */
    public const ICONOS = [
        'icono-180' => 180,             // el del iPhone (apple-touch-icon)
        'icono-192' => 192,             // el de la pestaña, su página y la lista de Vendedores
        'icono-512' => 512,             // el de la app y la imagen «Compra segura»
        'icono-maskable-512' => 512,    // el de la app en Android, que lo recorta con la forma del celular
    ];

    /** Una imagen de más píxeles no se abre: GD la tendría entera en memoria. */
    private const MAX_PIXELES = 16_000_000;

    /** El logo se achica a este lado antes de trabajarlo: más que suficiente para un ícono de 512, y se recorta rápido. */
    private const LADO_TRABAJO = 1024;

    /**
     * Cuánto del ícono ocupa el logo, como el diámetro de un círculo: el logo entra entero en ese círculo, así no se le
     * cortan las puntas cuando el celular redondea el ícono. El de Android (maskable) deja más aire: el celular puede
     * recortarlo hasta un círculo del 80 %.
     */
    private const OCUPA = 0.84;

    private const OCUPA_MASKABLE = 0.7;

    private const DISCO = 'local';

    private const CARPETA = 'vendedores';

    /** El azul de Encarbox, de fondo para un logo claro y transparente: sobre blanco no se vería. */
    private const AZUL = [0, 17, 71];

    /** Qué tiene de malo el archivo, en palabras del personal y del vendedor; null si sirve. */
    public static function problema(UploadedFile $archivo): ?string
    {
        if ((int) $archivo->getSize() > self::MAX_MB * 1024 * 1024) {
            return 'La imagen pesa más de ' . self::MAX_MB . ' MB. Pruebe con una más liviana.';
        }

        $info = @getimagesize((string) $archivo->getRealPath());

        if ($info === false || ! isset(self::TIPOS[$info['mime'] ?? ''])) {
            return 'Tiene que ser una imagen PNG, JPG o WEBP.';
        }

        if ((int) $info[0] * (int) $info[1] > self::MAX_PIXELES) {
            return 'La imagen es demasiado grande. Pruebe con una de menos de 4000 píxeles de lado.';
        }

        return null;
    }

    /**
     * Guarda el logo nuevo del vendedor y deja de usar el de antes. Lanza InvalidArgumentException con lo que tiene de
     * malo la imagen (para mostrarlo tal cual) y RuntimeException si no se pudo guardar.
     */
    public static function guardar(Vendedor $vendedor, UploadedFile $archivo): void
    {
        if (($problema = self::problema($archivo)) !== null) {
            throw new InvalidArgumentException($problema);
        }

        $iconos = self::armar((string) @file_get_contents((string) $archivo->getRealPath()));
        $version = Str::lower(Str::random(10));
        $disco = Storage::disk(self::DISCO);

        foreach ($iconos as $nombre => $png) {
            if (! $disco->put(self::carpeta($vendedor, $version) . "/{$nombre}.png", $png)) {
                $disco->deleteDirectory(self::carpeta($vendedor, $version));

                throw new RuntimeException('No se pudo guardar el logo. Vuelva a intentarlo en un momento.');
            }
        }

        // La versión de antes se lee en la misma consulta que la cambia: si dos lo cambian a la vez, cada uno borra la
        // carpeta que de verdad dejó de usarse
        $antes = DB::transaction(function () use ($vendedor, $version): ?string {
            $antes = Vendedor::query()->whereKey($vendedor->getKey())->lockForUpdate()->value('logo');

            $vendedor->forceFill(['logo' => $version, 'logo_at' => now(), 'logo_por' => auth()->id()])->saveQuietly();

            return $antes;
        });

        if (filled($antes) && $antes !== $version) {
            $disco->deleteDirectory(self::carpeta($vendedor, $antes));
        }

        // Lo que hace el personal va a la bitácora; lo que sube el vendedor desde su página queda en él (logo_por)
        if (auth()->check()) {
            Bitacora::anotar('vendedores', (filled($antes) ? 'Cambió el logo de ' : 'Puso el logo de ') . $vendedor->nombre, $vendedor, [
                Bitacora::dato('Celular', Telefono::corto($vendedor->telefono)),
            ]);
        }
    }

    /** Le quita el logo: su app y su página vuelven al cubo de Encarbox. False si no tenía. */
    public static function quitar(Vendedor $vendedor): bool
    {
        $antes = DB::transaction(function () use ($vendedor): ?string {
            $antes = Vendedor::query()->whereKey($vendedor->getKey())->lockForUpdate()->value('logo');

            if (blank($antes)) {
                return null;
            }

            $vendedor->forceFill(['logo' => null, 'logo_at' => now(), 'logo_por' => auth()->id()])->saveQuietly();

            return $antes;
        });

        if ($antes === null) {
            return false;
        }

        Storage::disk(self::DISCO)->deleteDirectory(self::carpeta($vendedor, $antes));

        if (auth()->check()) {
            Bitacora::anotar('vendedores', 'Quitó el logo de ' . $vendedor->nombre, $vendedor, [
                Bitacora::dato('Celular', Telefono::corto($vendedor->telefono)),
            ]);
        }

        return true;
    }

    public static function tiene(Vendedor $vendedor): bool
    {
        return filled($vendedor->logo);
    }

    /** Dónde está un ícono de su logo de ahora; null sin logo o si el archivo no está. */
    public static function archivo(Vendedor $vendedor, string $nombre = 'icono-512'): ?string
    {
        if (! self::tiene($vendedor) || ! isset(self::ICONOS[$nombre])) {
            return null;
        }

        $ruta = self::carpeta($vendedor, (string) $vendedor->logo) . "/{$nombre}.png";
        $disco = Storage::disk(self::DISCO);

        return $disco->exists($ruta) ? $disco->path($ruta) : null;
    }

    /** La dirección de un ícono para su página y su app (con su enlace, sin sesión); null sin logo. */
    public static function url(Vendedor $vendedor, string $nombre = 'icono-192'): ?string
    {
        if (! self::tiene($vendedor) || ! isset(self::ICONOS[$nombre])) {
            return null;
        }

        return route('vendedor.icono', ['enlace' => $vendedor->enlace, 'archivo' => $nombre, 'v' => $vendedor->logo]);
    }

    /** La dirección de su logo en el panel (con la sesión); null sin logo. */
    public static function urlPanel(Vendedor $vendedor): ?string
    {
        if (! self::tiene($vendedor)) {
            return null;
        }

        return route('filament.admin.vendedor.logo', ['vendedor' => $vendedor->getKey(), 'v' => $vendedor->logo]);
    }

    /**
     * Los íconos del manifiesto de su app: los de su logo o, sin logo, el cubo de Encarbox, como hasta ahora.
     *
     * @return list<array{src: string, sizes: string, type: string, purpose: string}>
     */
    public static function iconosDelManifiesto(Vendedor $vendedor): array
    {
        if (! self::tiene($vendedor)) {
            return [
                ['src' => asset('img/pwa/icono-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => asset('img/pwa/icono-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => asset('img/pwa/icono-maskable-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ];
        }

        return [
            ['src' => self::url($vendedor, 'icono-192'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => self::url($vendedor, 'icono-512'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ['src' => self::url($vendedor, 'icono-maskable-512'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ];
    }

    /** Para el personal: «Lo subió Ana el 2 de diciembre» o «Lo puso el vendedor desde su página». Null sin logo. */
    public static function quien(Vendedor $vendedor): ?string
    {
        if (! self::tiene($vendedor)) {
            return null;
        }

        $cuando = $vendedor->logo_at instanceof CarbonInterface ? ' el ' . EnlaceVendedor::fecha($vendedor->logo_at) : '';

        if ($vendedor->logo_por === null) {
            return 'Lo puso el vendedor desde su página' . $cuando;
        }

        $nombre = trim((string) ($vendedor->logoPor?->name ?? ''));

        return 'Lo subió ' . (Str::before($nombre, ' ') ?: 'el personal') . $cuando;
    }

    /**
     * Arma los íconos de una imagen: [nombre => PNG]. Lanza InvalidArgumentException si la imagen no se puede leer o
     * no tiene nada (toda de un color).
     *
     * @return array<string, string>
     */
    public static function armar(string $binario): array
    {
        $original = $binario !== '' ? @imagecreatefromstring($binario) : false;

        if ($original === false) {
            throw new InvalidArgumentException('No se pudo leer la imagen. Pruebe con otra, en PNG o JPG.');
        }

        // El giro que guardó la cámara: una foto del logo tomada con el celular saldría de costado
        if (str_starts_with($binario, "\xFF\xD8") && function_exists('exif_read_data')) {
            $flujo = fopen('php://memory', 'r+');
            fwrite($flujo, $binario);
            rewind($flujo);
            $giro = (int) (@exif_read_data($flujo)['Orientation'] ?? 1);
            fclose($flujo);
            $original = Incidencias::enderezar($original, $giro);
        }

        $logo = self::achicar($original, self::LADO_TRABAJO);
        imagedestroy($original);

        $fondo = self::fondo($logo);

        if ($fondo['tipo'] === 'foto') {
            // Sin un fondo parejo (una foto, un logo que llega hasta el borde): llena el ícono, recortado al centro
            $iconos = [];

            foreach (self::ICONOS as $nombre => $lado) {
                $iconos[$nombre] = self::png(self::cubrir($logo, $lado));
            }

            imagedestroy($logo);

            return $iconos;
        }

        $caja = self::contenido($logo, $fondo);

        if ($caja === null) {
            imagedestroy($logo);

            throw new InvalidArgumentException('La imagen está vacía: no encontramos un logo en ella.');
        }

        $recortado = self::recortar($logo, $caja);
        imagedestroy($logo);

        // Un logo claro sin fondo (letras blancas) iría sobre el azul de Encarbox: sobre blanco no se vería
        $color = $fondo['tipo'] === 'transparente'
            ? (self::esClaro($recortado) ? self::AZUL : [255, 255, 255])
            : $fondo['color'];

        $iconos = [];

        foreach (self::ICONOS as $nombre => $lado) {
            $iconos[$nombre] = self::png(self::componer($recortado, $lado, $color, str_contains($nombre, 'maskable') ? self::OCUPA_MASKABLE : self::OCUPA));
        }

        imagedestroy($recortado);

        return $iconos;
    }

    private static function carpeta(Vendedor $vendedor, string $version): string
    {
        return self::CARPETA . '/' . $vendedor->getKey() . '/' . $version;
    }

    /** Una copia de la imagen con transparencia, achicada si pasa de $lado. */
    private static function achicar(\GdImage $imagen, int $lado): \GdImage
    {
        $ancho = imagesx($imagen);
        $alto = imagesy($imagen);
        $escala = min(1, $lado / max($ancho, $alto));
        $nuevoAncho = max(1, (int) round($ancho * $escala));
        $nuevoAlto = max(1, (int) round($alto * $escala));

        $copia = self::lienzo($nuevoAncho, $nuevoAlto);
        imagecopyresampled($copia, $imagen, 0, 0, 0, 0, $nuevoAncho, $nuevoAlto, $ancho, $alto);

        return $copia;
    }

    /** Un lienzo transparente que guarda la transparencia de lo que se le copia. */
    private static function lienzo(int $ancho, int $alto): \GdImage
    {
        $lienzo = imagecreatetruecolor($ancho, $alto);
        imagealphablending($lienzo, false);
        imagesavealpha($lienzo, true);
        imagefill($lienzo, 0, 0, imagecolorallocatealpha($lienzo, 0, 0, 0, 127));

        return $lienzo;
    }

    /**
     * El fondo del logo, por sus cuatro esquinas: transparente, de un color parejo o, si las esquinas no se parecen,
     * una foto.
     *
     * @return array{tipo: 'transparente'|'color'|'foto', color: array{int, int, int}}
     */
    private static function fondo(\GdImage $imagen): array
    {
        $ancho = imagesx($imagen);
        $alto = imagesy($imagen);
        $lado = max(1, min(6, intdiv(min($ancho, $alto), 10)));
        $esquinas = [];

        foreach ([[0, 0], [$ancho - $lado, 0], [0, $alto - $lado], [$ancho - $lado, $alto - $lado]] as [$x0, $y0]) {
            $suma = [0, 0, 0, 0];
            $n = 0;

            for ($y = $y0; $y < $y0 + $lado; $y++) {
                for ($x = $x0; $x < $x0 + $lado; $x++) {
                    $c = imagecolorat($imagen, $x, $y);
                    $suma[0] += ($c >> 16) & 0xFF;
                    $suma[1] += ($c >> 8) & 0xFF;
                    $suma[2] += $c & 0xFF;
                    $suma[3] += ($c >> 24) & 0x7F;
                    $n++;
                }
            }

            $esquinas[] = array_map(fn (int $v): float => $v / $n, $suma);
        }

        // Alguna esquina transparente: el logo no tiene fondo
        if (max(array_column($esquinas, 3)) >= 64) {
            return ['tipo' => 'transparente', 'color' => [255, 255, 255]];
        }

        $distancia = 0.0;

        foreach ($esquinas as $i => $a) {
            foreach (array_slice($esquinas, $i + 1) as $b) {
                $distancia = max($distancia, self::distancia($a, $b));
            }
        }

        if ($distancia > 48) {
            return ['tipo' => 'foto', 'color' => [255, 255, 255]];
        }

        $color = array_map(
            fn (int $canal): int => (int) round(array_sum(array_column($esquinas, $canal)) / count($esquinas)),
            [0, 1, 2],
        );

        return ['tipo' => 'color', 'color' => $color];
    }

    /**
     * El rectángulo donde está el logo, sin el borde vacío: [x, y, ancho, alto]. Null si no hay nada.
     *
     * @param  array{tipo: string, color: array{int, int, int}}  $fondo
     * @return array{int, int, int, int}|null
     */
    private static function contenido(\GdImage $imagen, array $fondo): ?array
    {
        $ancho = imagesx($imagen);
        $alto = imagesy($imagen);

        $esLogo = function (int $x, int $y) use ($imagen, $fondo): bool {
            $c = imagecolorat($imagen, $x, $y);

            // Casi transparente: es fondo
            if ((($c >> 24) & 0x7F) > 100) {
                return false;
            }

            // Con un fondo de color, lo que se le parece también es fondo (los JPG lo dejan un poco manchado)
            return $fondo['tipo'] === 'transparente'
                || self::distancia([($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF], $fondo['color']) > 40;
        };

        $filaConLogo = function (int $y) use ($ancho, $esLogo): bool {
            for ($x = 0; $x < $ancho; $x++) {
                if ($esLogo($x, $y)) {
                    return true;
                }
            }

            return false;
        };

        $arriba = 0;
        while ($arriba < $alto && ! $filaConLogo($arriba)) {
            $arriba++;
        }

        if ($arriba === $alto) {
            return null;
        }

        $abajo = $alto - 1;
        while ($abajo > $arriba && ! $filaConLogo($abajo)) {
            $abajo--;
        }

        $columnaConLogo = function (int $x) use ($arriba, $abajo, $esLogo): bool {
            for ($y = $arriba; $y <= $abajo; $y++) {
                if ($esLogo($x, $y)) {
                    return true;
                }
            }

            return false;
        };

        $izquierda = 0;
        while ($izquierda < $ancho - 1 && ! $columnaConLogo($izquierda)) {
            $izquierda++;
        }

        $derecha = $ancho - 1;
        while ($derecha > $izquierda && ! $columnaConLogo($derecha)) {
            $derecha--;
        }

        return [$izquierda, $arriba, $derecha - $izquierda + 1, $abajo - $arriba + 1];
    }

    /** @param  array{int, int, int, int}  $caja */
    private static function recortar(\GdImage $imagen, array $caja): \GdImage
    {
        [$x, $y, $ancho, $alto] = $caja;
        $recorte = self::lienzo($ancho, $alto);
        imagecopy($recorte, $imagen, 0, 0, $x, $y, $ancho, $alto);

        return $recorte;
    }

    /**
     * El ícono: un cuadrado de $lado del color de fondo, con el logo al centro, entero dentro de un círculo que ocupa
     * $ocupa del lado.
     *
     * @param  array{int, int, int}  $color
     */
    private static function componer(\GdImage $logo, int $lado, array $color, float $ocupa): \GdImage
    {
        $icono = imagecreatetruecolor($lado, $lado);
        imagefill($icono, 0, 0, imagecolorallocate($icono, $color[0], $color[1], $color[2]));
        imagealphablending($icono, true);

        $ancho = imagesx($logo);
        $alto = imagesy($logo);
        $escala = ($ocupa * $lado) / sqrt($ancho ** 2 + $alto ** 2);
        $nuevoAncho = max(1, (int) round($ancho * $escala));
        $nuevoAlto = max(1, (int) round($alto * $escala));

        imagecopyresampled(
            $icono, $logo,
            intdiv($lado - $nuevoAncho, 2), intdiv($lado - $nuevoAlto, 2), 0, 0,
            $nuevoAncho, $nuevoAlto, $ancho, $alto,
        );

        return $icono;
    }

    /** Una foto que llena el ícono: el cuadrado del centro. */
    private static function cubrir(\GdImage $imagen, int $lado): \GdImage
    {
        $ancho = imagesx($imagen);
        $alto = imagesy($imagen);
        $corte = min($ancho, $alto);

        $icono = imagecreatetruecolor($lado, $lado);
        imagefill($icono, 0, 0, imagecolorallocate($icono, 255, 255, 255));
        imagealphablending($icono, true);
        imagecopyresampled($icono, $imagen, 0, 0, intdiv($ancho - $corte, 2), intdiv($alto - $corte, 2), $lado, $lado, $corte, $corte);

        return $icono;
    }

    /** ¿Lo que se ve del logo es claro (letras blancas)? Por el brillo promedio de sus partes que no son transparentes. */
    private static function esClaro(\GdImage $logo): bool
    {
        $ancho = imagesx($logo);
        $alto = imagesy($logo);
        $paso = max(1, intdiv(max($ancho, $alto), 120));
        $brillo = 0.0;
        $peso = 0.0;

        for ($y = 0; $y < $alto; $y += $paso) {
            for ($x = 0; $x < $ancho; $x += $paso) {
                $c = imagecolorat($logo, $x, $y);
                $opaco = 1 - ((($c >> 24) & 0x7F) / 127);

                if ($opaco < 0.2) {
                    continue;
                }

                $brillo += $opaco * (0.299 * (($c >> 16) & 0xFF) + 0.587 * (($c >> 8) & 0xFF) + 0.114 * ($c & 0xFF));
                $peso += $opaco;
            }
        }

        return $peso > 0 && $brillo / $peso > 215;
    }

    /** @param  array<int, float|int>  $a  @param  array<int, float|int>  $b */
    private static function distancia(array $a, array $b): float
    {
        return sqrt(($a[0] - $b[0]) ** 2 + ($a[1] - $b[1]) ** 2 + ($a[2] - $b[2]) ** 2);
    }

    private static function png(\GdImage $imagen): string
    {
        ob_start();
        imagepng($imagen, null, 6);
        $binario = (string) ob_get_clean();
        imagedestroy($imagen);

        if ($binario === '') {
            throw new RuntimeException('No se pudo armar el ícono del logo.');
        }

        return $binario;
    }
}
