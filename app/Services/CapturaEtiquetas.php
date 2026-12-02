<?php

namespace App\Services;

use App\Models\Captura;
use App\Models\CapturaConexion;
use App\Models\User;
use App\Support\Telefono;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Registrar con la cámara del celular (2 de diciembre, a pedido de Franz: «me llegan como 20 paquetes y uno por uno
 * enfoco el nombre y el celular»). En Registrar paquete, «Capturar con el celular» abre una conexión y muestra su QR. El
 * celular que lo escanea (con una cuenta que registra) fotografía cada etiqueta. El sistema lee el nombre y el celular
 * (App\Services\LecturaEtiquetas) y el paquete aparece en la lista de la PC, con «Varios» en qué es, para corregirlo si
 * algo está mal.
 *
 * Lo que eligió Franz, con las opciones recomendadas:
 * - El celular se conecta con un QR en la PC: sirve también si fotografía otra persona, con su cuenta.
 * - Cada foto se agrega sola, con «Deshacer» en el celular, y lo que está mal se corrige en la PC.
 * - La foto se guarda solo mientras se registra: en la PC se ve al lado de su paquete, y se borra al registrar el
 *   recibo, o al día siguiente si no se registra. Va al disco local (storage/app/private/capturas), fuera de git, de la
 *   carpeta pública y del respaldo de cada noche.
 *
 * La PC no tiene una conexión abierta con el celular (el hosting no deja procesos corriendo): pregunta cada 2 segundos
 * cómo va, con un pedido liviano, y solo vuelve a dibujar el formulario cuando hay algo nuevo.
 */
class CapturaEtiquetas
{
    /** Un QR sirve este rato: después hay que tocar «Capturar con el celular» de nuevo. */
    public const HORAS_CONEXION = 12;

    /** La PC pregunta cada 2 segundos: sin noticias en este rato, el celular avisa que nadie mira el registro. */
    public const SEGUNDOS_PC = 30;

    /** El celular mandó algo en este rato: en la PC dice «Celular conectado». */
    public const SEGUNDOS_CELULAR = 180;

    /**
     * Al volver a abrir Registrar (la página se recargó, o se volvió a ella) se retoma la conexión de la misma persona
     * si tuvo movimiento en este rato y ninguna otra pestaña la está mirando.
     */
    public const MINUTOS_RETOMAR = 30;

    /** Así de largo queda el lado mayor de cada foto: alcanza para leer la letra a mano y pesa unos 300 KB. */
    public const LADO_MAXIMO = 1568;

    /** Una foto más grande no se abre para achicarla (ocuparía demasiada memoria): se guarda como llegó. */
    private const MAX_PIXELES = 40_000_000;

    public const KB_FOTO = 10240;

    public const CARPETA = 'capturas';

    /** Lo que va en «Descripción» de cada paquete de una foto: la etiqueta no dice qué es (lo pidió Franz). */
    public const DESCRIPCION = 'Varios';

    /** Abre una conexión nueva para el registro que esta persona tiene abierto en la PC. */
    public static function abrir(User $pc): CapturaConexion
    {
        self::olvidarViejas();

        $conexion = new CapturaConexion();
        $conexion->forceFill([
            'token' => Str::random(40),
            'user_id' => $pc->getKey(),
            'pc_visto_at' => now(),
        ])->save();

        return $conexion;
    }

    /**
     * La conexión que esta persona tenía en su registro, si se recargó la página o se volvió a ella: abierta, con
     * movimiento en la última media hora y sin otra pestaña que la esté mirando. Lo que ya estaba en la lista de la
     * página de antes (y se perdió con ella) vuelve a traerse.
     */
    public static function retomar(User $pc): ?CapturaConexion
    {
        $conexion = self::abiertas()
            ->where('user_id', $pc->getKey())
            ->latest('id')
            ->first();

        if ($conexion === null) {
            return null;
        }

        $movimiento = collect([$conexion->created_at, $conexion->pc_visto_at, $conexion->celular_visto_at])->filter()->max();

        if ($movimiento === null || $movimiento->lt(now()->subMinutes(self::MINUTOS_RETOMAR))) {
            return null;
        }

        // Otra pestaña la está mirando: esa la sigue
        if ($conexion->pc_visto_at !== null && $conexion->pc_visto_at->gt(now()->subSeconds(15))) {
            return null;
        }

        Captura::query()
            ->where('conexion_id', $conexion->getKey())
            ->whereIn('estado', [Captura::LEIDA, Captura::SIN_LEER])
            ->whereNotNull('tomada_at')
            ->whereNull('usada_at')
            ->update(['tomada_at' => null]);

        $conexion->forceFill(['pc_visto_at' => now()])->save();

        return $conexion;
    }

    /** Las conexiones que todavía sirven: sin cerrar y de las últimas horas. */
    private static function abiertas()
    {
        return CapturaConexion::query()
            ->whereNull('cerrada_at')
            ->where('created_at', '>=', now()->subHours(self::HORAS_CONEXION));
    }

    /** La conexión de ese QR, si todavía sirve. */
    public static function conexion(?string $token): ?CapturaConexion
    {
        $token = trim((string) $token);

        if ($token === '' || strlen($token) > 64) {
            return null;
        }

        return self::abiertas()->where('token', $token)->first();
    }

    /** La conexión de ese QR, si todavía sirve y es del registro que esta persona tiene abierto en la PC. */
    public static function deLaPc(?string $token, ?User $pc): ?CapturaConexion
    {
        $conexion = self::conexion($token);

        return $conexion !== null && $pc !== null && (int) $conexion->user_id === (int) $pc->getKey() ? $conexion : null;
    }

    /** La dirección que va en el QR: la página de la cámara en el celular. */
    public static function url(CapturaConexion $conexion): string
    {
        return route('filament.admin.registro.camara', ['token' => $conexion->token]);
    }

    /**
     * Una foto que llega del celular: se guarda (derecha, achicada y sin los datos de la cámara), se lee y queda lista
     * para la PC. Si el celular la deshizo mientras se leía, queda deshecha. Cada lectura gasta del cupo gratis de
     * OCR.space: pasado el tope del día no se lee ninguna más, y la foto llega igual a la PC.
     */
    public static function recibir(CapturaConexion $conexion, UploadedFile $foto, User $quien): Captura
    {
        [$bytes, $tipo] = self::prepararFoto($foto);

        $captura = new Captura();
        $captura->forceFill([
            'conexion_id' => $conexion->getKey(),
            'user_id' => $quien->getKey(),
            'estado' => Captura::LEYENDO,
        ])->save();

        $ruta = self::CARPETA . '/' . $conexion->getKey() . '/' . $captura->getKey() . '-' . Str::lower(Str::random(10))
            . ($tipo === 'image/png' ? '.png' : '.jpg');
        Storage::disk('local')->put($ruta, $bytes);
        $captura->forceFill(['foto' => $ruta])->save();

        $conexion->forceFill(['celular_visto_at' => now(), 'celular_por' => $quien->getKey()])->save();

        $tope = (int) config('encarbox.capturas.lecturas_por_dia', 400);

        $lectura = LecturaEtiquetas::gastaCupo() && self::lecturasDeHoy() >= $tope
            ? ['leida' => false, 'nombre' => null, 'celular' => null, 'dudas' => [], 'modelo' => null,
                'motivo' => "Hoy ya se leyeron {$tope} etiquetas, el tope del día: escribe los datos mirando la foto."]
            : LecturaEtiquetas::leer($bytes, $tipo);

        // Solo si sigue leyéndose: si el celular la deshizo mientras tanto, queda deshecha
        Captura::query()
            ->whereKey($captura->getKey())
            ->where('estado', Captura::LEYENDO)
            ->update([
                'estado' => $lectura['leida'] ? Captura::LEIDA : Captura::SIN_LEER,
                'nombre' => $lectura['nombre'],
                'celular' => $lectura['celular'],
                'dudas' => json_encode(array_values($lectura['dudas'])),
                'motivo' => $lectura['motivo'] !== null ? Str::limit($lectura['motivo'], 200, '') : null,
                'leida_con' => $lectura['modelo'],
                'updated_at' => now(),
            ]);

        return $captura->refresh();
    }

    /** Cuántas fotos se leyeron hoy con OCR.space (cada una gasta del cupo gratis). */
    public static function lecturasDeHoy(): int
    {
        return Captura::query()
            ->where('created_at', '>=', now()->startOfDay())
            ->whereNotNull('leida_con')
            ->where('leida_con', '!=', 'demo')
            ->count();
    }

    /**
     * El celular tocó «Deshacer»: si todavía no estaba en la lista de la PC, no llega; si ya estaba, la PC la quita en
     * su próxima pregunta. La foto se borra en el momento. Devuelve null si ya no se puede (se registró o ya se quitó).
     */
    public static function deshacer(CapturaConexion $conexion, int $id): ?Captura
    {
        $captura = Captura::query()->where('conexion_id', $conexion->getKey())->whereKey($id)->first();

        if ($captura === null) {
            return null;
        }

        if ($captura->estado === Captura::DESHECHA) {
            return $captura;
        }

        $cambio = Captura::query()
            ->whereKey($captura->getKey())
            ->whereIn('estado', [Captura::LEYENDO, Captura::LEIDA, Captura::SIN_LEER])
            ->whereNull('usada_at')
            ->update(['estado' => Captura::DESHECHA, 'updated_at' => now()]);

        if ($cambio === 0) {
            return null;
        }

        self::borrarFoto($captura->refresh());

        return $captura->refresh();
    }

    /**
     * Las fotos que la PC todavía no puso en su lista: se marcan como tomadas en la misma consulta (una que otro pedido
     * ya tomó no se repite), en el orden en que llegaron.
     *
     * @return Collection<int, Captura>
     */
    public static function tomar(CapturaConexion $conexion): Collection
    {
        self::sinTerminar($conexion);

        $candidatas = Captura::query()
            ->where('conexion_id', $conexion->getKey())
            ->whereIn('estado', [Captura::LEIDA, Captura::SIN_LEER])
            ->whereNull('tomada_at')
            ->orderBy('id')
            ->get();

        return $candidatas->filter(fn (Captura $c): bool => Captura::query()
            ->whereKey($c->getKey())
            ->whereIn('estado', [Captura::LEIDA, Captura::SIN_LEER])
            ->whereNull('tomada_at')
            ->update(['tomada_at' => now()]) === 1)
            ->values();
    }

    /** Las que el celular deshizo y están en la lista de la PC: hay que quitarlas. @return array<int, int> */
    public static function porQuitar(CapturaConexion $conexion): array
    {
        return Captura::query()
            ->where('conexion_id', $conexion->getKey())
            ->where('estado', Captura::DESHECHA)
            ->whereNotNull('tomada_at')
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /** Ya salieron de la lista de la PC. @param  array<int, int>  $ids */
    public static function quitadas(CapturaConexion $conexion, array $ids): void
    {
        if ($ids === []) {
            return;
        }

        Captura::query()
            ->where('conexion_id', $conexion->getKey())
            ->whereIn('id', $ids)
            ->where('estado', Captura::DESHECHA)
            ->update(['estado' => Captura::QUITADA, 'updated_at' => now()]);
    }

    /**
     * Cómo va, para la PC, que pregunta cada 2 segundos: si el celular está conectado, cuántas se están leyendo y si hay
     * algo para su lista (fotos nuevas, o una que el celular deshizo). Anota que la PC sigue mirando.
     */
    public static function paraLaPc(CapturaConexion $conexion): array
    {
        CapturaConexion::query()->whereKey($conexion->getKey())->update(['pc_visto_at' => now()]);
        self::sinTerminar($conexion);

        // Las del recibo que se está llenando: con «Registrar y empezar otro recibo», las ya registradas no cuentan
        $porEstado = Captura::query()
            ->where('conexion_id', $conexion->getKey())
            ->whereNull('usada_at')
            ->selectRaw('estado, count(*) as cuantas, sum(case when tomada_at is null then 1 else 0 end) as sin_tomar')
            ->groupBy('estado')
            ->get()
            ->keyBy('estado');

        $cuenta = fn (string $estado, string $campo = 'cuantas'): int => (int) ($porEstado[$estado]->{$campo} ?? 0);
        $conectado = $conexion->celular_visto_at !== null && $conexion->celular_visto_at->gt(now()->subSeconds(self::SEGUNDOS_CELULAR));

        return [
            'cerrada' => false,
            'celular' => $conectado,
            'quien' => $conectado ? self::primerNombre($conexion->celularDe?->name) : null,
            'leyendo' => $cuenta(Captura::LEYENDO),
            'fotos' => $cuenta(Captura::LEIDA) + $cuenta(Captura::SIN_LEER),
            'nuevas' => $cuenta(Captura::LEIDA, 'sin_tomar') + $cuenta(Captura::SIN_LEER, 'sin_tomar'),
            'quitar' => $cuenta(Captura::DESHECHA) - $cuenta(Captura::DESHECHA, 'sin_tomar'),
        ];
    }

    /** ¿La PC está mirando este registro? Si no, el celular lo avisa. */
    public static function pcMirando(CapturaConexion $conexion): bool
    {
        return $conexion->pc_visto_at !== null && $conexion->pc_visto_at->gt(now()->subSeconds(self::SEGUNDOS_PC));
    }

    /** Lo que el celular muestra de una foto: lo leído, o por qué no se leyó. */
    public static function paraElCelular(Captura $captura): array
    {
        return [
            'id' => $captura->getKey(),
            'estado' => $captura->estado,
            'nombre' => $captura->nombre,
            'celular' => filled($captura->celular) ? Telefono::corto($captura->celular) : null,
            'dudas' => $captura->dudas(),
            'motivo' => $captura->motivo,
        ];
    }

    /**
     * Lo que va en la lista de la PC por cada foto: el nombre, el celular como lo escribe el personal, «Varios» en qué
     * es, de qué foto viene y lo que no se leía bien.
     *
     * @return array<string, mixed>
     */
    public static function paraLaLista(Captura $captura): array
    {
        return [
            'destinatario_nombre' => $captura->nombre,
            'destinatario_telefono' => filled($captura->celular) ? Telefono::corto($captura->celular) : null,
            'descripcion' => self::DESCRIPCION,
            'captura_id' => $captura->getKey(),
            'captura_dudas' => implode(',', $captura->dudas()),
            'captura_motivo' => $captura->estado === Captura::SIN_LEER ? (string) $captura->motivo : null,
        ];
    }

    /**
     * Se registró el recibo: cada foto queda unida a su paquete y se borra (lo eligió Franz: solo mientras se registra).
     * También las que estuvieron en la lista y se quitaron a mano. Las que llegaron después de la última pregunta de la
     * PC se quedan para el recibo que sigue. Sin «Registrar y empezar otro recibo», la conexión se cierra, salvo que
     * hayan llegado fotos que la PC todavía no trajo (se estaba fotografiando al registrar): esas no se pierden, vuelven a
     * la lista al abrir Registrar paquete de nuevo (retomar). Devuelve cuántas quedaron así.
     *
     * @param  array<int, int>  $usadas  [id de la foto => id del paquete]
     */
    public static function alRegistrar(CapturaConexion $conexion, array $usadas, bool $cerrar): int
    {
        foreach ($usadas as $id => $paquete) {
            Captura::query()
                ->where('conexion_id', $conexion->getKey())
                ->whereKey((int) $id)
                ->whereNull('usada_at')
                ->update(['usada_at' => now(), 'package_id' => (int) $paquete, 'updated_at' => now()]);
        }

        // Las que estaban en la lista de la PC y no se registraron (se quitaron a mano) ya no sirven
        Captura::query()
            ->where('conexion_id', $conexion->getKey())
            ->whereNotNull('tomada_at')
            ->whereNull('usada_at')
            ->whereIn('estado', [Captura::LEIDA, Captura::SIN_LEER])
            ->update(['estado' => Captura::QUITADA, 'updated_at' => now()]);

        Captura::query()
            ->where('conexion_id', $conexion->getKey())
            ->whereNotNull('foto')
            ->where(fn ($q) => $q->whereNotNull('usada_at')->orWhereIn('estado', [Captura::DESHECHA, Captura::QUITADA]))
            ->get()
            ->each(fn (Captura $c) => self::borrarFoto($c));

        $pendientes = self::porTraer($conexion);

        if ($cerrar && $pendientes === 0) {
            self::cerrar($conexion);
        } elseif ($cerrar) {
            // Esta página se va: así la próxima que se abra la retoma enseguida
            CapturaConexion::query()->whereKey($conexion->getKey())->update(['pc_visto_at' => null]);
        }

        return $pendientes;
    }

    /** Las fotos que todavía no están en la lista de la PC: las que se están leyendo y las que llegaron después. */
    public static function porTraer(CapturaConexion $conexion): int
    {
        return Captura::query()
            ->where('conexion_id', $conexion->getKey())
            ->whereIn('estado', [Captura::LEYENDO, Captura::LEIDA, Captura::SIN_LEER])
            ->whereNull('tomada_at')
            ->count();
    }

    /**
     * Lo que se ve arriba de cada paquete que salió de una foto: la foto chiquita (se toca para verla grande, en otra
     * pestaña) y qué revisar. Lo que no se leía bien va en ámbar. Todo escapado: los datos vienen del formulario.
     */
    public static function enLaLista(int $id, ?string $dudas, ?string $motivo): HtmlString
    {
        $foto = e(route('filament.admin.registro.camara.foto', ['captura' => $id]));
        $dudas = array_values(array_filter(explode(',', (string) $dudas)));
        $nombre = in_array('nombre', $dudas, true);
        $celular = in_array('celular', $dudas, true);

        $nota = match (true) {
            filled($motivo) => (string) $motivo,
            $nombre && $celular => 'Revisa el nombre y el celular: no se leían bien.',
            $celular => 'Revisa el celular: no se leía bien.',
            $nombre => 'Revisa el nombre: no se leía bien.',
            default => 'Revisa que el nombre y el celular estén bien.',
        };

        $duda = filled($motivo) || $dudas !== [];

        return new HtmlString(
            '<div class="eb-captura' . ($duda ? ' eb-captura--duda' : '') . '">'
            . '<a class="eb-captura__foto" href="' . $foto . '" target="_blank" rel="noopener" title="Ver la foto grande">'
            . '<img src="' . $foto . '" alt="Foto de la etiqueta" loading="lazy"></a>'
            . '<p class="eb-captura__texto"><strong>De la foto del celular.</strong> ' . e($nota) . '</p>'
            . '</div>'
        );
    }

    /**
     * «Terminar» en la PC, o el recibo registrado sin empezar otro: el celular ya no manda más fotos. Las fotos de la
     * lista se quedan hasta registrar (se ven al lado de cada paquete); las que no se registren se van al día siguiente.
     */
    public static function cerrar(CapturaConexion $conexion): void
    {
        CapturaConexion::query()->whereKey($conexion->getKey())->whereNull('cerrada_at')->update(['cerrada_at' => now()]);
    }

    /**
     * Lo de antes de hoy se borra: las fotos que no se registraron, sus datos y las conexiones viejas. Corre al abrir
     * una conexión, al abrir Registrar y, de vez en cuando, con la campana del panel.
     */
    public static function olvidarViejas(): void
    {
        try {
            $hoy = now()->startOfDay();

            Captura::query()
                ->where('created_at', '<', $hoy)
                ->orderBy('id')
                ->limit(500)
                ->get()
                ->each(function (Captura $captura): void {
                    self::borrarFoto($captura);
                    $captura->delete();
                });

            CapturaConexion::query()
                ->where('created_at', '<', now()->subHours(self::HORAS_CONEXION))
                ->where('created_at', '<', $hoy)
                ->whereDoesntHave('capturas')
                ->get()
                ->each(function (CapturaConexion $conexion): void {
                    Storage::disk('local')->deleteDirectory(self::CARPETA . '/' . $conexion->getKey());
                    $conexion->delete();
                });
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** Dónde está la foto, si todavía está. */
    public static function rutaFoto(Captura $captura): ?string
    {
        return filled($captura->foto) && Storage::disk('local')->exists($captura->foto)
            ? Storage::disk('local')->path($captura->foto)
            : null;
    }

    private static function borrarFoto(Captura $captura): void
    {
        if (filled($captura->foto)) {
            Storage::disk('local')->delete($captura->foto);
        }

        Captura::query()->whereKey($captura->getKey())->update(['foto' => null]);
    }

    /**
     * Una foto que lleva más de 2 minutos «leyendo» ya no se va a terminar de leer (el pedido se cortó): va a la PC sin
     * leer, para escribir los datos mirándola.
     */
    private static function sinTerminar(CapturaConexion $conexion): void
    {
        Captura::query()
            ->where('conexion_id', $conexion->getKey())
            ->where('estado', Captura::LEYENDO)
            ->where('created_at', '<', now()->subMinutes(2))
            ->update([
                'estado' => Captura::SIN_LEER,
                'motivo' => 'No se terminó de leer: escribe los datos mirando la foto.',
                'updated_at' => now(),
            ]);
    }

    /**
     * La foto como se guarda y se manda a leer: derecha, con el lado mayor de hasta LADO_MAXIMO y sin los datos de la
     * cámara (a veces dicen dónde se tomó), en JPEG. Sin GD, o si no se puede abrir, como llegó.
     *
     * @return array{0: string, 1: string} los bytes y su tipo
     */
    private static function prepararFoto(UploadedFile $foto): array
    {
        $ruta = (string) $foto->getRealPath();
        $bytes = (string) @file_get_contents($ruta);
        $info = @getimagesize($ruta) ?: [0, 0, 'mime' => (string) $foto->getMimeType()];
        $tipo = ($info['mime'] ?? '') === 'image/png' ? 'image/png' : 'image/jpeg';

        if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')
            || (int) $info[0] * (int) $info[1] > self::MAX_PIXELES) {
            return [$bytes, $tipo];
        }

        $imagen = @imagecreatefromstring($bytes);

        if ($imagen === false) {
            return [$bytes, $tipo];
        }

        // El giro que guardó la cámara (lo de la página ya llega derecho; lo que se sube sin pasar por ella, no siempre)
        $giro = ($info['mime'] ?? '') === 'image/jpeg' && function_exists('exif_read_data') ? (int) (@exif_read_data($ruta)['Orientation'] ?? 1) : 1;
        $imagen = Incidencias::enderezar($imagen, $giro);

        $ancho = imagesx($imagen);
        $alto = imagesy($imagen);
        $escala = min(1, self::LADO_MAXIMO / max($ancho, $alto, 1));

        if ($escala < 1) {
            $chica = imagescale($imagen, max(1, (int) round($ancho * $escala)), max(1, (int) round($alto * $escala)), IMG_BICUBIC);

            if ($chica !== false) {
                imagedestroy($imagen);
                $imagen = $chica;
            }
        }

        // Un PNG con transparencia, sobre blanco: el JPEG no la tiene
        $fondo = imagecreatetruecolor(imagesx($imagen), imagesy($imagen));
        imagefill($fondo, 0, 0, imagecolorallocate($fondo, 255, 255, 255));
        imagecopy($fondo, $imagen, 0, 0, 0, 0, imagesx($imagen), imagesy($imagen));
        imagedestroy($imagen);

        // OCR.space gratis no acepta más de 1 MB: se baja la calidad hasta que entre (casi siempre entra a la primera)
        $jpeg = '';

        foreach ([85, 75, 65, 55] as $calidad) {
            ob_start();
            $hecho = imagejpeg($fondo, null, $calidad);
            $jpeg = $hecho ? (string) ob_get_clean() : (string) (ob_get_clean() ?: '');

            if ($jpeg !== '' && strlen($jpeg) <= LecturaEtiquetas::BYTES_MAXIMO) {
                break;
            }
        }

        imagedestroy($fondo);

        return $jpeg !== '' ? [$jpeg, 'image/jpeg'] : [$bytes, $tipo];
    }

    /** El primer nombre de una cuenta, como se dice en la oficina. */
    public static function primerNombre(?string $nombre): ?string
    {
        $nombre = trim((string) $nombre);

        return $nombre !== '' ? (string) strtok($nombre, ' ') : null;
    }
}
