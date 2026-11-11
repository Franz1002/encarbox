<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Support\Domicilio;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * El QR con el que los clientes pagan el domicilio por adelantado.
 * La imagen se sube y se reemplaza en Domicilios > QR de cobro.
 *
 * Se guarda fuera de la carpeta pública (storage/app): en el panel se ve por una ruta
 * que pide haber iniciado sesión, y a WhatsApp se envía leyendo el archivo.
 */
class QrCobro
{
    public const CLAVE = 'cobro.qr';

    /** Formatos que WhatsApp acepta como imagen, con la extensión con la que se guardan. */
    public const TIPOS = ['image/png' => 'png', 'image/jpeg' => 'jpg'];

    /** Peso máximo en MB (WhatsApp admite imágenes de hasta 5 MB). */
    public const MAX_MB = 4;

    /** Con menos píxeles de lado que esto, el QR puede no leerse. */
    public const LADO_MINIMO = 300;

    /** Desde cuántos días antes se avisa que el QR está por vencer. */
    public const DIAS_DE_AVISO = 7;

    private const DISCO = 'local';

    private const CARPETA = 'cobro';

    private const RUTA = 'filament.admin.qr-cobro.imagen';

    /**
     * Datos del QR vigente, o null si todavía no se subió ninguno (o si el archivo ya no está).
     *
     * @return array{archivo: string, mime: string, ancho: int, alto: int, peso: int, subido_at: ?string, subido_por: ?string, vence: ?string}|null
     */
    public static function datos(): ?array
    {
        $qr = Ajuste::obtener(self::CLAVE);

        if (! is_array($qr) || blank($qr['archivo'] ?? null) || ! Storage::disk(self::DISCO)->exists($qr['archivo'])) {
            return null;
        }

        return $qr + ['mime' => 'image/png', 'ancho' => 0, 'alto' => 0, 'peso' => 0, 'subido_at' => null, 'subido_por' => null, 'vence' => null];
    }

    public static function existe(): bool
    {
        return self::datos() !== null;
    }

    /** Ruta completa del archivo en el disco, para enviarlo. Null si no hay QR. */
    public static function ruta(): ?string
    {
        $qr = self::datos();

        return $qr ? Storage::disk(self::DISCO)->path($qr['archivo']) : null;
    }

    /** Dirección para ver el QR en el panel (o para descargarlo). Null si no hay QR. */
    public static function url(bool $descargar = false): ?string
    {
        $qr = self::datos();

        if ($qr === null || ! Route::has(self::RUTA)) {
            return null;
        }

        // ?v= cambia con cada QR nuevo, así el navegador no muestra el anterior
        return route(self::RUTA, array_filter([
            'v' => substr(md5($qr['archivo']), 0, 8),
            'descargar' => $descargar ? 1 : null,
        ]));
    }

    /** Nombre con el que se descarga: "qr-encarbox.png". */
    public static function nombreDescarga(): string
    {
        $qr = self::datos();

        return 'qr-encarbox.' . (self::TIPOS[$qr['mime'] ?? ''] ?? 'png');
    }

    /** Último día en que el QR sirve, si se anotó. */
    public static function vence(): ?Carbon
    {
        $vence = self::datos()['vence'] ?? null;

        return filled($vence) ? Carbon::parse($vence)->startOfDay() : null;
    }

    /** El QR ya venció: no hay que enviarlo. */
    public static function vencido(): bool
    {
        return self::vence()?->lt(today()) ?? false;
    }

    /**
     * Cómo está el QR, para avisar en pantalla.
     * nivel: "falta" (no hay), "vencido", "por_vencer" (queda una semana o menos) o "vigente".
     *
     * @return array{nivel: string, texto: ?string}
     */
    public static function estado(): array
    {
        if (! self::existe()) {
            return ['nivel' => 'falta', 'texto' => 'Todavía no hay un QR cargado.'];
        }

        $vence = self::vence();

        if ($vence === null) {
            return ['nivel' => 'vigente', 'texto' => null];
        }

        $dias = (int) round(today()->diffInDays($vence, false));
        $fecha = self::fecha($vence);

        return match (true) {
            $dias < 0 => ['nivel' => 'vencido', 'texto' => "Venció el {$fecha}. Sube el QR nuevo."],
            $dias === 0 => ['nivel' => 'por_vencer', 'texto' => 'Vence hoy.'],
            $dias === 1 => ['nivel' => 'por_vencer', 'texto' => 'Vence mañana.'],
            $dias <= self::DIAS_DE_AVISO => ['nivel' => 'por_vencer', 'texto' => "Vence en {$dias} días, el {$fecha}."],
            default => ['nivel' => 'vigente', 'texto' => "Válido hasta el {$fecha}."],
        };
    }

    /** Revisa que la imagen sirva como QR. Devuelve el problema, o null si está bien. */
    public static function problema(UploadedFile $archivo): ?string
    {
        $info = @getimagesize((string) $archivo->getRealPath());

        if (! $info || ! isset(self::TIPOS[$info['mime'] ?? ''])) {
            return 'La imagen tiene que ser PNG o JPG.';
        }

        if ($archivo->getSize() > self::MAX_MB * 1000 * 1000) {
            return 'La imagen pesa demasiado: el máximo es ' . self::MAX_MB . ' MB.';
        }

        if (min($info[0], $info[1]) < self::LADO_MINIMO) {
            return 'La imagen es muy pequeña y el QR podría no leerse: tiene que medir al menos '
                . self::LADO_MINIMO . ' píxeles de lado.';
        }

        return null;
    }

    /**
     * Guarda la imagen como el QR vigente y borra la anterior.
     *
     * @throws InvalidArgumentException si la imagen no sirve
     * @throws RuntimeException si no se pudo guardar
     */
    public static function guardar(UploadedFile $archivo, ?CarbonInterface $vence = null, ?string $usuario = null): array
    {
        if ($problema = self::problema($archivo)) {
            throw new InvalidArgumentException($problema);
        }

        $disco = Storage::disk(self::DISCO);
        $info = getimagesize((string) $archivo->getRealPath());
        $anterior = Ajuste::obtener(self::CLAVE);

        $nombre = 'qr-' . now()->format('Ymd-His') . '-' . Str::lower(Str::random(6)) . '.' . self::TIPOS[$info['mime']];
        $ruta = $archivo->storeAs(self::CARPETA, $nombre, ['disk' => self::DISCO]);

        if (! $ruta || ! $disco->exists($ruta)) {
            throw new RuntimeException('No se pudo guardar la imagen del QR.');
        }

        $datos = [
            'archivo' => $ruta,
            'mime' => $info['mime'],
            'ancho' => (int) $info[0],
            'alto' => (int) $info[1],
            'peso' => (int) $disco->size($ruta),
            'subido_at' => now()->toDateTimeString(),
            'subido_por' => $usuario,
            'vence' => $vence?->toDateString(),
        ];

        Ajuste::guardar(self::CLAVE, $datos);

        if (is_array($anterior) && filled($anterior['archivo'] ?? null) && $anterior['archivo'] !== $ruta) {
            $disco->delete($anterior['archivo']);
        }

        return $datos;
    }

    /** Cambia solo la fecha de vencimiento del QR vigente (null = sin fecha). */
    public static function cambiarVencimiento(?CarbonInterface $vence): bool
    {
        $qr = self::datos();

        if ($qr === null) {
            return false;
        }

        Ajuste::guardar(self::CLAVE, ['vence' => $vence?->toDateString()] + $qr);

        return true;
    }

    /** "Subido el 11 de noviembre a las 12:15 por Franz." Null si no hay QR. */
    public static function textoSubido(): ?string
    {
        $qr = self::datos();

        if ($qr === null || blank($qr['subido_at'])) {
            return null;
        }

        $cuando = Carbon::parse($qr['subido_at']);

        return 'Subido el ' . self::fecha($cuando) . ' a las ' . $cuando->format('H:i')
            . (filled($qr['subido_por']) ? ' por ' . $qr['subido_por'] : '') . '.';
    }

    /** "11 de noviembre", y con el año si no es el actual: "5 de enero de 2027". */
    private static function fecha(CarbonInterface $fecha): string
    {
        return Domicilio::fechaLegible($fecha) . ($fecha->year !== now()->year ? ' de ' . $fecha->year : '');
    }
}
