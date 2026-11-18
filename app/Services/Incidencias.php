<?php

namespace App\Services;

use App\Models\Incidencia;
use App\Models\Package;
use App\Models\User;
use App\Support\Domicilio;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Las incidencias y reclamos (parte 6 del plan; lo aprobó Franz el 18 de noviembre): un problema con un paquete
 * (dañado, perdido, entregado a otra persona, le falta algo o llegó abierto, demora, cobro equivocado u otro), con qué
 * pasó, quién avisó y hasta 3 fotos. Lo anota el personal, no hay reclamos desde la web: administradores y caja desde
 * Paquetes o el Mapa de domicilios, el repartidor desde Mi ruta, en sus paquetes (Permisos::puedeAnotarIncidencia).
 * Queda abierta hasta que un administrador escribe cómo se resolvió, en la página Incidencias
 * (App\Filament\Resources\IncidenciaResource).
 *
 * Las fotos van fuera de la carpeta pública (storage/app/private/incidencias/{número}/), derechas y sin los datos que les
 * agrega la cámara: se ven por una ruta con sesión (App\Http\Controllers\IncidenciaFotoController) y entran en el
 * respaldo de cada noche, como los comprobantes.
 */
final class Incidencias
{
    public const MAX_FOTOS = 3;

    /** Peso máximo de cada foto, en MB. Antes de subirla, el navegador ya la achica (LADO_FOTO). */
    public const MAX_MB = 10;

    /** Lado mayor de la foto, en píxeles: si es más grande, el navegador la achica antes de subirla. */
    public const LADO_FOTO = 1600;

    /** Formatos de foto que se aceptan, con la extensión con la que se guardan. */
    public const TIPOS_FOTO = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

    /** Lo más largo que se puede escribir en "Qué pasó" y en "Cómo se resolvió". */
    public const MAX_TEXTO = 1000;

    /** Con más píxeles que esto, la foto no se vuelve a guardar (no entraría en la memoria): queda como llegó. */
    private const MAX_PIXELES = 16_000_000;

    private const DISCO = 'local';

    private const CARPETA = 'incidencias';

    private const RUTA = 'filament.admin.incidencia.foto';

    /**
     * Anota una incidencia del paquete, con sus fotos. La anota la persona de la sesión, salvo que se diga otra.
     * Quién puede anotarla lo revisa la pantalla (Permisos::puedeAnotarIncidencia).
     *
     * @param  array<int|string, mixed>  $fotos  las fotos subidas (UploadedFile); lo demás no se mira
     *
     * @throws InvalidArgumentException si falta algo o una foto no sirve (el texto dice qué)
     * @throws RuntimeException si no se pudo guardar una foto: entonces no queda nada anotado
     */
    public static function anotar(Package $paquete, string $tipo, string $aviso, string $descripcion, array $fotos = [], ?User $usuario = null): Incidencia
    {
        $usuario ??= auth()->user();
        $descripcion = trim($descripcion);
        $fotos = array_values(array_filter($fotos, fn (mixed $foto): bool => $foto instanceof UploadedFile));

        if (! isset(Incidencia::TIPOS[$tipo])) {
            throw new InvalidArgumentException('Elige el problema.');
        }

        if (! isset(Incidencia::AVISOS[$aviso])) {
            throw new InvalidArgumentException('Elige quién avisó.');
        }

        if ($descripcion === '') {
            throw new InvalidArgumentException('Escribe qué pasó.');
        }

        if (mb_strlen($descripcion) > self::MAX_TEXTO) {
            throw new InvalidArgumentException('Lo que pasó tiene que caber en ' . self::MAX_TEXTO . ' letras.');
        }

        if (count($fotos) > self::MAX_FOTOS) {
            throw new InvalidArgumentException('Como mucho ' . self::MAX_FOTOS . ' fotos.');
        }

        foreach ($fotos as $foto) {
            if ($problema = self::problemaFoto($foto)) {
                throw new InvalidArgumentException($problema);
            }
        }

        $incidencia = Incidencia::create([
            'package_id' => $paquete->getKey(),
            'codigo' => $paquete->codigo,
            'tipo' => $tipo,
            'aviso' => $aviso,
            'descripcion' => $descripcion,
            'anotada_por' => $usuario?->getKey(),
        ]);

        if ($fotos !== []) {
            try {
                $guardadas = [];

                foreach ($fotos as $i => $foto) {
                    $guardadas[] = self::guardarFoto($incidencia, $foto, $i + 1);
                }

                $incidencia->forceFill(['fotos' => $guardadas])->save();
            } catch (Throwable $e) {
                // No queda a medias, sin alguna de sus fotos: se borra todo y quien la anotaba vuelve a intentarlo
                report($e);
                Storage::disk(self::DISCO)->deleteDirectory(self::carpeta($incidencia));
                $incidencia->delete();

                throw new RuntimeException('No se pudieron guardar las fotos. Vuelve a intentarlo.', 0, $e);
            }
        }

        // Sin nombres ni celulares: el número de la incidencia, el del paquete y quién
        logger()->info('Incidencia anotada', ['incidencia' => $incidencia->getKey(), 'paquete' => $paquete->getKey(), 'usuario' => $usuario?->getKey()]);

        return $incidencia;
    }

    /** Revisa que el archivo sea una foto que se pueda guardar. Devuelve el problema, o null si está bien. */
    public static function problemaFoto(UploadedFile $archivo): ?string
    {
        $info = @getimagesize((string) $archivo->getRealPath());

        if (! $info || ! isset(self::TIPOS_FOTO[$info['mime'] ?? ''])) {
            return 'Las fotos tienen que ser JPG, PNG o WEBP.';
        }

        if ($archivo->getSize() > self::MAX_MB * 1000 * 1000) {
            return 'Una foto pesa demasiado: el máximo es ' . self::MAX_MB . ' MB.';
        }

        return null;
    }

    /**
     * La cierra con cómo se resolvió. Solo si sigue abierta: si dos la resuelven a la vez, cuenta la primera.
     *
     * @throws InvalidArgumentException si no se escribió cómo se resolvió
     */
    public static function resolver(Incidencia $incidencia, string $resolucion, ?User $usuario = null): bool
    {
        $usuario ??= auth()->user();
        $resolucion = trim($resolucion);

        if ($resolucion === '') {
            throw new InvalidArgumentException('Escribe cómo se resolvió.');
        }

        if (mb_strlen($resolucion) > self::MAX_TEXTO) {
            throw new InvalidArgumentException('Cómo se resolvió tiene que caber en ' . self::MAX_TEXTO . ' letras.');
        }

        $hecho = Incidencia::query()
            ->whereKey($incidencia->getKey())
            ->where('estado', Incidencia::ABIERTA)
            ->update([
                'estado' => Incidencia::RESUELTA,
                'resolucion' => $resolucion,
                'resuelta_at' => now(),
                'resuelta_por' => $usuario?->getKey(),
                'updated_at' => now(),
            ]) === 1;

        if ($hecho) {
            $incidencia->refresh();
            logger()->info('Incidencia resuelta', ['incidencia' => $incidencia->getKey(), 'usuario' => $usuario?->getKey()]);
        }

        return $hecho;
    }

    /**
     * La vuelve a abrir: se resolvió por error, o el problema volvió. Lo que se escribió al resolverla queda, y
     * aparece ya escrito la próxima vez que se resuelva.
     */
    public static function reabrir(Incidencia $incidencia, ?User $usuario = null): bool
    {
        $usuario ??= auth()->user();

        $hecho = Incidencia::query()
            ->whereKey($incidencia->getKey())
            ->where('estado', Incidencia::RESUELTA)
            ->update([
                'estado' => Incidencia::ABIERTA,
                'resuelta_at' => null,
                'resuelta_por' => null,
                'updated_at' => now(),
            ]) === 1;

        if ($hecho) {
            $incidencia->refresh();
            logger()->info('Incidencia abierta otra vez', ['incidencia' => $incidencia->getKey(), 'usuario' => $usuario?->getKey()]);
        }

        return $hecho;
    }

    /** Cuántas siguen abiertas: el número rojo del menú. */
    public static function abiertas(): int
    {
        return Incidencia::query()->abiertas()->count();
    }

    /**
     * Las direcciones para ver sus fotos en el panel, en orden. Piden sesión y permiso (VER_INCIDENCIAS).
     *
     * @return array<int, string>
     */
    public static function urlsFotos(Incidencia $incidencia): array
    {
        $cantidad = count(self::fotos($incidencia));

        if ($cantidad === 0 || ! Route::has(self::RUTA)) {
            return [];
        }

        return array_map(
            fn (int $numero): string => route(self::RUTA, ['incidencia' => $incidencia->getKey(), 'foto' => $numero]),
            range(1, $cantidad),
        );
    }

    /** Dónde está en el disco la foto número $numero (desde 1), o null si no la tiene o ya no está. */
    public static function rutaFoto(Incidencia $incidencia, int $numero): ?string
    {
        $archivo = self::fotos($incidencia)[$numero - 1] ?? null;
        $disco = Storage::disk(self::DISCO);

        // Solo dentro de su carpeta: lo que diga la base no saca a nadie de ahí
        if (! is_string($archivo) || ! str_starts_with($archivo, self::carpeta($incidencia) . '/') || str_contains($archivo, '..') || ! $disco->exists($archivo)) {
            return null;
        }

        return $disco->path($archivo);
    }

    /** "Avisó el destinatario", "Avisó el remitente" o "Lo notó el personal". */
    public static function quienAviso(Incidencia $incidencia): string
    {
        return match ($incidencia->aviso) {
            'destinatario' => 'Avisó el destinatario',
            'remitente' => 'Avisó el remitente',
            'personal' => 'Lo notó el personal',
            default => 'Avisó: ' . $incidencia->aviso,
        };
    }

    /** "18 de noviembre a las 14:05", con el año si no es este. */
    public static function cuando(CarbonInterface $fecha): string
    {
        return Domicilio::fechaLegible($fecha) . ($fecha->isCurrentYear() ? '' : ' de ' . $fecha->year) . ' a las ' . $fecha->format('H:i');
    }

    /** Cuándo y quién la anotó: "18 de noviembre a las 14:05, por Ana". */
    public static function anotada(Incidencia $incidencia): string
    {
        return self::cuandoYQuien($incidencia->created_at, $incidencia->anotadaPor?->name);
    }

    /** Cuándo y quién la resolvió ("19 de noviembre a las 09:10, por Franz"), o null si sigue abierta. */
    public static function resuelta(Incidencia $incidencia): ?string
    {
        if ($incidencia->abierta() || $incidencia->resuelta_at === null) {
            return null;
        }

        return self::cuandoYQuien($incidencia->resuelta_at, $incidencia->resueltaPor?->name);
    }

    /**
     * Las fotos guardadas, en orden.
     *
     * @return array<int, string>
     */
    private static function fotos(Incidencia $incidencia): array
    {
        return array_values(array_filter((array) $incidencia->fotos, 'is_string'));
    }

    private static function guardarFoto(Incidencia $incidencia, UploadedFile $foto, int $numero): string
    {
        $info = getimagesize((string) $foto->getRealPath()) ?: [0, 0, 'mime' => ''];
        $nombre = 'foto-' . $numero . '-' . Str::lower(Str::random(8)) . '.' . (self::TIPOS_FOTO[$info['mime'] ?? ''] ?? 'jpg');
        $carpeta = self::carpeta($incidencia);
        $limpia = self::sinDatosDeCamara((string) $foto->getRealPath(), $info);

        if ($limpia !== null) {
            $ruta = Storage::disk(self::DISCO)->put($carpeta . '/' . $nombre, $limpia) ? $carpeta . '/' . $nombre : false;
        } else {
            $ruta = $foto->storeAs($carpeta, $nombre, ['disk' => self::DISCO]);
        }

        if (! is_string($ruta) || ! Storage::disk(self::DISCO)->exists($ruta)) {
            throw new RuntimeException('No se pudo guardar la foto ' . $numero . '.');
        }

        return $ruta;
    }

    /**
     * La foto vuelta a guardar sin los datos que le agrega la cámara: a veces traen dónde se tomó (la casa de un
     * cliente), y una foto se le puede mostrar a otro, por ejemplo al remitente. El navegador ya la achica y la
     * endereza, pero esos datos los deja. Si llegó de costado (la cámara guarda el giro aparte y el navegador no la
     * enderezó), se endereza aquí. Null si no se puede (sin GD, muy grande, un formato que GD no escribe): entonces se
     * guarda tal como llegó.
     *
     * @param  array<int|string, mixed>  $info  lo que dice getimagesize()
     */
    private static function sinDatosDeCamara(string $ruta, array $info): ?string
    {
        $mime = (string) ($info['mime'] ?? '');
        $escribe = ['image/jpeg' => 'imagejpeg', 'image/png' => 'imagepng', 'image/webp' => 'imagewebp'][$mime] ?? null;

        if ($escribe === null || ! function_exists($escribe) || ! function_exists('imagecreatefromstring')
            || (int) $info[0] * (int) $info[1] > self::MAX_PIXELES) {
            return null;
        }

        $imagen = @imagecreatefromstring((string) @file_get_contents($ruta));

        if ($imagen === false) {
            return null;
        }

        // El giro que guardó la cámara (Orientation, del 1 al 8): sin ese dato, la foto quedaría de costado
        $giro = $mime === 'image/jpeg' && function_exists('exif_read_data') ? (int) (@exif_read_data($ruta)['Orientation'] ?? 1) : 1;
        $imagen = self::enderezar($imagen, $giro);

        if ($mime !== 'image/jpeg') {
            imagesavealpha($imagen, true);
        }

        ob_start();
        $hecho = match ($mime) {
            'image/png' => imagepng($imagen, null, 6),
            'image/webp' => imagewebp($imagen, null, 85),
            default => imagejpeg($imagen, null, 85),
        };
        $binario = (string) ob_get_clean();
        imagedestroy($imagen);

        return $hecho && $binario !== '' ? $binario : null;
    }

    /**
     * Endereza la imagen según el giro que guardó la cámara: 3, 6 y 8 son girada 180°, 90° a la derecha y 90° a la
     * izquierda; 2, 4, 5 y 7, lo mismo pero espejada (la cámara de adelante de algunos celulares).
     */
    private static function enderezar(\GdImage $imagen, int $giro): \GdImage
    {
        if (in_array($giro, [2, 4, 5, 7], true)) {
            imageflip($imagen, IMG_FLIP_HORIZONTAL);
        }

        // imagerotate gira hacia la izquierda: -90 es 90° a la derecha
        $grados = match ($giro) {
            3, 4 => 180,
            5, 8 => 90,
            6, 7 => -90,
            default => 0,
        };

        if ($grados === 0) {
            return $imagen;
        }

        $girada = imagerotate($imagen, $grados, 0);

        if ($girada === false) {
            return $imagen;
        }

        imagedestroy($imagen);

        return $girada;
    }

    private static function cuandoYQuien(CarbonInterface $fecha, ?string $quien): string
    {
        return self::cuando($fecha) . (filled($quien) ? ', por ' . $quien : '');
    }

    private static function carpeta(Incidencia $incidencia): string
    {
        return self::CARPETA . '/' . $incidencia->getKey();
    }
}
