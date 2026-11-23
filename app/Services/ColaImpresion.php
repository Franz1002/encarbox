<?php

namespace App\Services;

use App\Models\Ajuste;
use App\Models\Impresion;
use App\Services\Avisos\AvisosImpresora;
use App\Support\Domicilio;
use App\Support\Horario;
use Filament\Notifications\Notification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Mike42\Escpos\PrintConnectors\FilePrintConnector;
use Mike42\Escpos\PrintConnectors\PrintConnector;
use Mike42\Escpos\PrintConnectors\WindowsPrintConnector;

/**
 * Impresión en la térmica cuando el sistema no corre en la PC que tiene la impresora.
 *
 * Con el sistema en el hosting, el servidor no llega a la impresora de la oficina. Entonces arma
 * el ticket igual que siempre, pero en vez de mandarlo a la impresora lo deja en espera (tabla
 * "impresiones"). En la PC de la oficina, `php artisan impresion:atender` pregunta cada pocos
 * segundos qué hay en espera, lo imprime y avisa cómo le fue.
 *
 * Se enciende con IMPRESION=cola en el .env del hosting. Sin eso, todo imprime directo como antes.
 *
 * Desde el 20 de noviembre, el panel muestra cómo está (la página "Impresora" y el ícono de arriba, a pedido de Franz):
 * si la PC de la oficina está conectada y desde cuándo, los cortes del día y los tickets que no salieron, con "Volver a
 * imprimir" y "Quitar". Y la campana avisa si se desconecta o si un ticket no sale (App\Services\Avisos\AvisosImpresora).
 */
class ColaImpresion
{
    /** Un ticket que esperó más que esto ya no sale solo: hay que pedirlo de nuevo. */
    public const HORAS_DE_ESPERA = 3;

    /**
     * Lo que lleva talones espera mucho más: los talones se pegan en los paquetes, y un paquete registrado
     * desde la calle con la oficina cerrada (de noche, un sábado) los necesita igual al abrir. El tope
     * está para que, después de un cierre largo, no salgan de golpe talones de paquetes que ya se fueron.
     */
    public const DIAS_DE_ESPERA_TALONES = 7;

    /** Intentos fallidos en la PC de la oficina antes de dar un ticket por perdido. */
    public const INTENTOS = 5;

    /** Cuántos tickets se entregan por consulta. */
    public const POR_CONSULTA = 3;

    /** Los tickets llevan datos de clientes: pasado este tiempo se borran de la tabla. */
    private const DIAS_QUE_SE_GUARDAN = 2;

    /**
     * Si la PC de la oficina no preguntó en este tiempo, se la da por desconectada (y es un corte). Pregunta cada 3
     * segundos, pero una consulta sin respuesta la hace esperar hasta 25 y repetir: con 45 segundos, una consulta
     * suelta perdida no cuenta como corte (la ventana de la oficina tampoco la cuenta).
     */
    public const SEGUNDOS_SIN_NOTICIAS = 45;

    /** Los cortes se guardan estos días: la página muestra los de hoy y un resumen de los anteriores. */
    public const DIAS_DE_CORTES = 8;

    /** La última consulta, en la caché: se escribe cada 3 segundos. */
    private const ULTIMA_CONSULTA = 'impresion.ultima_consulta';

    /**
     * Desde cuándo pregunta sin cortes y los cortes, en la base (Ajuste): se escriben pocas veces, y así no se pierden si
     * se borra la caché (`optimize:clear`).
     */
    private const CONECTADA_DESDE = 'impresion.conectada_desde';

    private const CORTES = 'impresion.cortes';

    /**
     * Lo que cuenta la PC de la oficina en cada consulta (ImpresionAtender::paraElSistema): su nombre y el de su
     * impresora, y si hace poco preguntó otra PC. En la caché, y se escribe solo cuando cambia.
     */
    private const PC = 'impresion.pc';

    /** Una PC que pregunta con una clave que no es la del sistema: su nombre y cuándo (nunca la clave). */
    private const CLAVE_MALA = 'impresion.clave_mala';

    /** Cómo ve Windows la impresora, según la última vez que la PC de la oficina miró (ImpresionAtender::mirarWindows). */
    private const WINDOWS = 'impresion.windows';

    /**
     * Un ticket que lleva más de esto en la cola de Windows sin salir: la térmica está apagada, sin papel o trabada.
     * Uno normal sale en segundos.
     */
    public const SEGUNDOS_COLA_TRABADA = 120;

    /** Lo que vio Windows vale si la PC miró hace menos de esto (mira una vez por minuto). */
    private const SEGUNDOS_WINDOWS_VALE = 180;

    /** ¿Este sistema deja los tickets en espera en vez de imprimirlos él mismo? */
    public static function activa(): bool
    {
        return config('encarbox.impresion') === 'cola';
    }

    /**
     * Deja en espera un ticket ya armado (los bytes que irían a la impresora).
     * Con $sinVencer espera hasta que la oficina lo pida: es para lo que lleva talones.
     *
     * Si el mismo ticket ya esperaba, o no había salido (falló o venció), el nuevo lo reemplaza: así "Reimprimir" en
     * Paquetes no lo saca dos veces, y lo que no salió deja de figurar (con su aviso en la campana). El nuevo lleva los
     * datos de ahora (si cambió el casillero, el talón dice el nuevo).
     */
    public static function encolar(string $descripcion, string $bytes, bool $sinVencer = false): Impresion
    {
        $descripcion = Str::limit($descripcion, 150);

        self::limpiar();

        Impresion::where('descripcion', $descripcion)
            ->whereIn('estado', [Impresion::PENDIENTE, ...Impresion::NO_SALIERON])
            ->delete();

        $impresion = Impresion::create([
            'descripcion' => $descripcion,
            'datos' => base64_encode($bytes),
            'estado' => Impresion::PENDIENTE,
            'sin_vencer' => $sinVencer,
            'user_id' => auth()->id(),
        ]);

        self::avisarSiLaOficinaNoEscucha($sinVencer);

        return $impresion;
    }

    /**
     * Borra lo que dejó de servir hace más de 2 días: lo enviado, lo quitado y lo que no salió (llevan datos de clientes).
     * Cuenta desde que dejó de servir (updated_at), no desde que se armó: un talón de hace 3 días que recién falla queda
     * 2 días más en "No salieron", con su aviso. Lo que espera nunca se borra por antiguo: vence (vencer()). Corre al
     * pedir una impresión y, una vez por minuto, con la pregunta de la campana (AvisosImpresora::revisar).
     */
    public static function limpiar(): int
    {
        return Impresion::query()
            ->whereIn('estado', [Impresion::IMPRESA, Impresion::QUITADA, ...Impresion::NO_SALIERON])
            ->where('updated_at', '<', now()->subDays(self::DIAS_QUE_SE_GUARDAN))
            ->delete();
    }

    /**
     * Lo que le toca imprimir a la PC de la oficina, lo más antiguo primero.
     * Lo que esperó demasiado se da por vencido: un ticket que sale horas después solo confunde.
     * Lo que lleva talones es la excepción y espera días.
     */
    public static function pendientes(): Collection
    {
        self::vencer();

        return Impresion::where('estado', Impresion::PENDIENTE)
            ->orderBy('id')
            ->limit(self::POR_CONSULTA)
            ->get();
    }

    /**
     * Da por vencido lo que esperó demasiado (3 horas; lo que lleva talones, 7 días; uno que se volvió a imprimir, desde
     * entonces) y lo avisa en la campana. Corre cuando la PC de la oficina pregunta, al abrir la página "Impresora" y,
     * una vez por minuto, cuando la campana pregunta: así también vence con la PC desconectada. Devuelve los que
     * vencieron ahora.
     */
    public static function vencer(): Collection
    {
        $desde = 'COALESCE(otra_vez_at, created_at) < ?';

        $candidatos = Impresion::query()
            ->where('estado', Impresion::PENDIENTE)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('sin_vencer', false)->whereRaw($desde, [now()->subHours(self::HORAS_DE_ESPERA)]))
                ->orWhere(fn ($q) => $q->where('sin_vencer', true)->whereRaw($desde, [now()->subDays(self::DIAS_DE_ESPERA_TALONES)])))
            ->get(['id', 'descripcion', 'sin_vencer', 'created_at']);

        // Uno por uno, y solo si sigue pendiente: si dos lo vencen a la vez, el aviso sale una sola vez
        $vencidas = $candidatos->filter(fn (Impresion $impresion): bool => Impresion::query()
            ->whereKey($impresion->getKey())
            ->where('estado', Impresion::PENDIENTE)
            ->update(['estado' => Impresion::VENCIDA]) === 1)->values();

        if ($vencidas->isNotEmpty()) {
            AvisosImpresora::tickets(AvisosImpresora::VENCIDO, $vencidas);
        }

        return $vencidas;
    }

    /**
     * La PC de la oficina avisa si el ticket salió. Si falló, queda para otro intento. "Salió" quiere decir que Windows lo
     * recibió: sin papel o con la tapa abierta, Windows lo guarda y sale cuando la arreglan (la página lo explica).
     */
    public static function anotarResultado(Impresion $impresion, bool $impresa, ?string $error = null): void
    {
        // Si la PC dice que salió, salió: también uno que se dio por vencido o fallido mientras no podía avisar (un corte
        // justo después de imprimirlo), o uno que alguien quitó cuando ya estaba saliendo (queda quién lo quitó). Así no
        // figura como que no salió, y nadie lo imprime otra vez. Ya no se puede imprimir: sin sus datos (de clientes)
        if ($impresa && in_array($impresion->estado, [Impresion::PENDIENTE, Impresion::QUITADA, ...Impresion::NO_SALIERON], true)) {
            $impresion->update(['estado' => Impresion::IMPRESA, 'impresa_at' => now(), 'error' => null, 'datos' => '']);

            return;
        }

        // Un aviso repetido, o un fallo que llega tarde, no cambia lo que ya quedó resuelto
        if ($impresa || $impresion->estado !== Impresion::PENDIENTE) {
            return;
        }

        $intentos = $impresion->intentos + 1;

        $impresion->update([
            'intentos' => $intentos,
            'error' => filled($error) ? Str::limit(self::errorEnPalabras((string) $error), 250) : null,
            'estado' => $intentos >= self::INTENTOS ? Impresion::FALLIDA : Impresion::PENDIENTE,
        ]);

        // Ya no sale solo: a la campana de los que imprimen, para que revisen la impresora y lo vuelvan a imprimir
        if ($impresion->estado === Impresion::FALLIDA) {
            AvisosImpresora::tickets(AvisosImpresora::FALLIDO, collect([$impresion]));
        }
    }

    /**
     * El error de la impresora en palabras del personal. Los que llegan los da Windows a través de la biblioteca de la
     * impresora (mike42/escpos-php), en inglés: casi siempre que Windows no encuentra la impresora o su cola no responde.
     * Lo que no se conoce queda tal cual.
     */
    public static function errorEnPalabras(string $error): string
    {
        return match (true) {
            str_contains($error, 'Failed to copy file to printer') => 'Windows no pudo mandarle el ticket a la impresora de la PC de la oficina. Reinicia esa PC; si sigue, revisa que la impresora esté encendida, instalada y compartida.',
            str_contains($error, 'is not a valid printer name') => 'El nombre de la impresora no está bien escrito en la PC de la oficina (IMPRESORA_TICKETS en su .env).',
            str_contains($error, 'Failed to write file to printer') => 'Windows no pudo escribir en el puerto de la impresora de la PC de la oficina.',
            str_contains($error, 'Failed to create temp file') => 'La PC de la oficina no pudo preparar el ticket (puede estar sin espacio en el disco).',
            default => $error,
        };
    }

    /**
     * "Volver a imprimir" un ticket que no salió (falló o venció): vuelve a la fila, con la espera contada desde ahora
     * (si no, uno vencido vencería otra vez enseguida). Queda quién y cuándo, sin pisar cuándo se armó. Revisa y
     * cambia en una sola consulta: si ya no está así (otra persona lo volvió a imprimir o lo quitó), no hace nada y
     * devuelve false.
     */
    public static function otraVez(int $id, ?string $mostrado = null): bool
    {
        // Con $mostrado (lo que la persona vio en la pantalla), solo si sigue así: una pantalla vieja no deshace lo que
        // hizo otra persona mientras tanto
        $estados = $mostrado === null ? Impresion::NO_SALIERON : array_values(array_intersect([$mostrado], Impresion::NO_SALIERON));

        return $estados !== [] && Impresion::query()
            ->whereKey($id)
            ->whereIn('estado', $estados)
            ->update([
                'estado' => Impresion::PENDIENTE,
                'intentos' => 0,
                'error' => null,
                'otra_vez_at' => now(),
                'otra_vez_por' => auth()->id(),
            ]) === 1;
    }

    /**
     * "Quitar" un ticket que ya no hace falta, en espera o que no salió: ya no va a salir. Queda "quitado", con quién
     * (la hora es updated_at), y se borra a los 2 días como los demás. Si la PC de la oficina ya lo estaba imprimiendo,
     * sale igual. False si ya no estaba así.
     */
    public static function quitar(int $id, ?string $mostrado = null): bool
    {
        $permitidos = [Impresion::PENDIENTE, ...Impresion::NO_SALIERON];
        $estados = $mostrado === null ? $permitidos : array_values(array_intersect([$mostrado], $permitidos));

        // Ya no va a salir: sin sus datos (de clientes). La fila queda para decir quién lo quitó
        return $estados !== [] && Impresion::query()
            ->whereKey($id)
            ->whereIn('estado', $estados)
            ->update(['estado' => Impresion::QUITADA, 'quitada_por' => auth()->id(), 'datos' => '']) === 1;
    }

    /** Cuántos tickets no salieron y siguen sin resolver (para el ícono de arriba). */
    public static function problemas(): int
    {
        return Impresion::query()->whereIn('estado', Impresion::NO_SALIERON)->count();
    }

    /**
     * Se anota cada vez que la PC de la oficina pregunta: así se sabe si está conectada. Si antes estuvo callada más de
     * SEGUNDOS_SIN_NOTICIAS (o es la primera vez), está conectada desde ahora. Y si eso pasó el mismo día, con la
     * oficina abierta, fue un corte: se anota para la página "Impresora". La PC apagada de noche, o antes de abrir, no
     * es un corte.
     */
    public static function anotarConsulta(array $desdeLaPc = []): void
    {
        $ahora = now();
        $antes = self::ultimaConsulta();

        // Primero la nueva: si llega otra consulta a la vez, ya ve esta y no anota el mismo corte
        Cache::put(self::ULTIMA_CONSULTA, $ahora->getTimestamp(), $ahora->copy()->addDays(7));
        self::anotarPc($desdeLaPc, $antes);
        self::anotarWindows($desdeLaPc);

        if ($antes !== null && $antes->gte($ahora->copy()->subSeconds(self::SEGUNDOS_SIN_NOTICIAS))) {
            return;
        }

        Ajuste::guardar(self::CONECTADA_DESDE, ['desde' => $ahora->getTimestamp()]);

        // Una sola vez por corte, aunque lleguen dos consultas juntas
        if ($antes !== null && $antes->isSameDay($ahora) && Horario::abierto($antes)
            && Cache::add('impresion.corte.' . $antes->getTimestamp(), true, $ahora->copy()->addDays(2))) {
            $desde = $ahora->copy()->subDays(self::DIAS_DE_CORTES)->getTimestamp();
            $cortes = array_values(array_filter(self::cortesGuardados(), fn (array $corte): bool => $corte[1] >= $desde));
            $cortes[] = [$antes->getTimestamp(), $ahora->getTimestamp(), self::causa($desdeLaPc)];

            Ajuste::guardar(self::CORTES, array_slice($cortes, -300));
        }
    }

    /**
     * Por qué fue un corte, con lo que contó la PC en la consulta que lo cierra (una ventana vieja no lo cuenta: null).
     * El servidor no lo puede saber solo: para él, un corte es un silencio.
     */
    private static function causa(array $desdeLaPc): ?string
    {
        if (blank($desdeLaPc['pc'] ?? null)) {
            return null;
        }

        return match (true) {
            (bool) ($desdeLaPc['primera'] ?? false) => 'se abrió la ventana de nuevo (se cerró, o se reinició la PC)',
            (int) ($desdeLaPc['fallos'] ?? 0) > 0 => Str::limit(trim((string) ($desdeLaPc['motivo'] ?? '')) ?: 'sin conexión con el sistema', 80),
            (int) ($desdeLaPc['silencio'] ?? 0) >= self::SEGUNDOS_SIN_NOTICIAS => 'la PC estuvo suspendida o la ventana en pausa',
            default => null,
        };
    }

    /**
     * El nombre de la PC que pregunta y el de su impresora. Si cambió de una consulta a otra en menos de 2 minutos, son
     * dos PC atendiendo la impresora (la que no tiene la térmica falla, o "imprime" en un archivo): queda anotada la otra.
     */
    private static function anotarPc(array $desdeLaPc, ?Carbon $consultaAnterior): void
    {
        $pc = Str::limit(trim((string) ($desdeLaPc['pc'] ?? '')), 60, '');

        if ($pc === '') {
            return;
        }

        $impresora = Str::limit(self::sinCredenciales(trim((string) ($desdeLaPc['impresora'] ?? ''))), 60, '');
        $guardado = (array) Cache::get(self::PC, []);
        $otra = $guardado['otra'] ?? null;

        if (($guardado['pc'] ?? $pc) !== $pc && $consultaAnterior?->gte(now()->subMinutes(2))) {
            $otra = ['pc' => (string) $guardado['pc'], 'en' => now()->getTimestamp()];
        }

        $nuevo = ['pc' => $pc, 'impresora' => $impresora, 'otra' => $otra];

        if ($nuevo !== $guardado) {
            Cache::put(self::PC, $nuevo, now()->addDays(7));
        }
    }

    /**
     * Lo que contó la PC de cómo ve Windows la impresora (los w_…), con cuándo lo miró. Una ventana vieja, o una PC que
     * no lo puede mirar (no es Windows, el modo de prueba), no manda nada: queda lo de antes, que vence solo.
     */
    private static function anotarWindows(array $desdeLaPc): void
    {
        if (! isset($desdeLaPc['w_existe'])) {
            return;
        }

        $problema = (string) ($desdeLaPc['w_problema'] ?? '');
        $visto = [
            'existe' => (bool) (int) $desdeLaPc['w_existe'],
            'sin_conexion' => (bool) (int) ($desdeLaPc['w_sinconexion'] ?? 0),
            'problema' => in_array($problema, ['papel', 'tapa', 'atascada'], true) ? $problema : null,
            'trabajos' => max(0, min(9999, (int) ($desdeLaPc['w_trabajos'] ?? 0))),
            'espera' => max(0, min(86400 * 7, (int) ($desdeLaPc['w_espera'] ?? 0))),
            'en' => now()->getTimestamp() - max(0, min(3600, (int) ($desdeLaPc['w_edad'] ?? 0))),
        ];
        $antes = (array) Cache::get(self::WINDOWS, []);
        $codigo = self::codigoWindows($visto);

        // Desde cuándo sigue el mismo problema: el aviso de la campana es uno por problema
        $visto['codigo'] = $codigo;
        $visto['desde'] = $codigo !== null && ($antes['codigo'] ?? null) === $codigo ? (int) ($antes['desde'] ?? $visto['en']) : $visto['en'];

        Cache::put(self::WINDOWS, $visto, now()->addDay());
    }

    /** El problema, en una palabra: no_existe, sin_conexion, papel, tapa, atascada, trabada; o null si anda bien. */
    private static function codigoWindows(array $visto): ?string
    {
        return match (true) {
            ! $visto['existe'] => 'no_existe',
            $visto['problema'] !== null => $visto['problema'],
            $visto['trabajos'] > 0 && $visto['espera'] >= self::SEGUNDOS_COLA_TRABADA => 'trabada',
            $visto['sin_conexion'] => 'sin_conexion',
            default => null,
        };
    }

    /**
     * Lo que anda mal con la impresora según Windows, aunque la PC pregunte bien (desde el 23 de noviembre): solo con la
     * PC conectada y lo visto en los últimos 3 minutos. Null si anda bien o no se sabe.
     *
     * @return array{codigo: string, desde: Carbon, titulo: string, texto: string, trabajos: int}|null
     */
    public static function problemaDeWindows(): ?array
    {
        $visto = (array) Cache::get(self::WINDOWS, []);

        if (($visto['codigo'] ?? null) === null || ! self::oficinaConectada()
            || (int) ($visto['en'] ?? 0) < now()->subSeconds(self::SEGUNDOS_WINDOWS_VALE)->getTimestamp()) {
            return null;
        }

        $trabajos = (int) $visto['trabajos'];
        $esperando = $trabajos === 1 ? 'Hay 1 ticket esperando' : "Hay {$trabajos} tickets esperando";
        $minutos = max(1, intdiv((int) $visto['espera'], 60));
        $esperando .= $trabajos > 0 ? ' en la cola de Windows' . ($trabajos === 1 ? '' : ', el más viejo') . " desde hace {$minutos} min" : '';
        $pc = self::laPc();
        $nombre = $pc['impresora'] ? "«{$pc['impresora']}»" : '';

        [$titulo, $texto] = match ($visto['codigo']) {
            'no_existe' => ['La impresora no está en Windows',
                "La PC de la oficina no tiene ninguna impresora {$nombre}. Revisa en Windows (Configuración → Impresoras y escáneres) que la térmica esté instalada y compartida con ese nombre, o el nombre en IMPRESORA_TICKETS del .env de esa PC."],
            'papel' => ['La impresora no tiene papel', 'Windows dice que la térmica se quedó sin papel. Ponle un rollo nuevo: lo que espera sale solo.'],
            'tapa' => ['La impresora tiene la tapa abierta', 'Windows dice que la tapa de la térmica está abierta. Ciérrala bien: lo que espera sale solo.'],
            'atascada' => ['El papel de la impresora está atascado', 'Windows dice que el papel se atascó. Abre la tapa, acomoda el rollo y ciérrala: lo que espera sale solo.'],
            'trabada' => ['La impresora no está sacando los tickets',
                "{$esperando}. Revisa que la térmica esté encendida, con papel y con la tapa cerrada, y su cable USB. No vuelvas a pedirlos ni los canceles en Windows: salen solos cuando la impresora responde."],
            default => ['La impresora está sin conexión en Windows',
                'Windows la tiene «sin conexión». Revisa que la térmica esté encendida y su cable USB. Si sigue así, en Windows abre su cola de impresión (Impresoras y escáneres → la térmica) y, en el menú Impresora, desmarca «Usar impresora sin conexión».'],
        };

        if ($visto['codigo'] !== 'trabada' && $trabajos > 0) {
            $texto .= " {$esperando}.";
        }

        return [
            'codigo' => (string) $visto['codigo'],
            'desde' => self::momento($visto['desde'] ?? $visto['en']) ?? now(),
            'titulo' => $titulo,
            'texto' => $texto,
            'trabajos' => $trabajos,
        ];
    }

    /**
     * El nombre de una impresora sin usuario ni contraseña: la biblioteca acepta "smb://usuario:clave@PC2/TICKET", y eso
     * no va a la página ni a la base.
     */
    public static function sinCredenciales(string $impresora): string
    {
        return (string) preg_replace('#^(smb://)[^@/]*@#i', '$1', $impresora);
    }

    /**
     * Una PC preguntó con una clave que no es la del sistema (ImpresionController): su nombre y cuándo, nunca la clave.
     * Solo si el pedido es de la ventana de la oficina (su agente) y el nombre tiene forma de nombre de equipo: la
     * dirección es pública, y cualquiera podría poner su texto en la página.
     */
    public static function anotarClaveMala(?string $pc, ?string $agente): void
    {
        $pc = trim((string) $pc);

        if (! str_starts_with((string) $agente, 'Encarbox-Impresora/') || preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,62}$/', $pc) !== 1) {
            return;
        }

        Cache::put(self::CLAVE_MALA, ['pc' => $pc, 'en' => now()->getTimestamp()], now()->addHour());
    }

    /**
     * Lo que se sabe de la PC que atiende la impresora, para la página y el ícono: su nombre y el de su impresora, si
     * está en el modo de prueba (guarda los tickets en un archivo: no imprime), otra PC que preguntó en los últimos 2
     * minutos y una que preguntó con la clave equivocada en los últimos 10.
     *
     * @return array{pc: ?string, impresora: ?string, prueba: bool, otra: ?string, claveMala: ?array{pc: string, en: Carbon}}
     */
    public static function laPc(): array
    {
        $guardado = (array) Cache::get(self::PC, []);
        $otra = $guardado['otra'] ?? null;
        $mala = (array) Cache::get(self::CLAVE_MALA, []);

        return [
            'pc' => filled($guardado['pc'] ?? null) ? (string) $guardado['pc'] : null,
            'impresora' => filled($guardado['impresora'] ?? null) ? (string) $guardado['impresora'] : null,
            'prueba' => ($guardado['impresora'] ?? null) === 'archivo',
            'otra' => is_array($otra) && (int) ($otra['en'] ?? 0) >= now()->subMinutes(2)->getTimestamp() ? (string) $otra['pc'] : null,
            // El nombre, solo si es el de la PC que ya funcionó con la clave buena
            'claveMala' => (int) ($mala['en'] ?? 0) >= now()->subMinutes(10)->getTimestamp()
                ? ['pc' => ($mala['pc'] ?? null) === ($guardado['pc'] ?? false) ? (string) $mala['pc'] : null, 'en' => self::momento($mala['en'])]
                : null,
        ];
    }

    /** La última vez que la PC de la oficina preguntó (en la última semana), o null. */
    public static function ultimaConsulta(): ?Carbon
    {
        return self::momento(Cache::get(self::ULTIMA_CONSULTA));
    }

    /** Desde cuándo pregunta sin cortes, o null. Vale solo mientras está conectada. */
    public static function conectadaDesde(): ?Carbon
    {
        return self::momento(Ajuste::obtener(self::CONECTADA_DESDE)['desde'] ?? null);
    }

    public static function oficinaConectada(): bool
    {
        $ultima = self::ultimaConsulta();

        return $ultima !== null && $ultima->gte(now()->subSeconds(self::SEGUNDOS_SIN_NOTICIAS));
    }

    /**
     * Los cortes de hoy, del más viejo al más nuevo, con el que sigue abierto al final (sin "hasta"): lo que la PC estuvo
     * sin preguntar más de SEGUNDOS_SIN_NOTICIAS, con la oficina abierta. El abierto se muestra solo con la oficina
     * abierta: de noche la PC apagada no es un corte.
     *
     * @return list<array{desde: Carbon, hasta: ?Carbon, segundos: int, minutos: int, causa: ?string}>
     */
    public static function cortesDeHoy(): array
    {
        $cortes = array_map(
            fn (array $corte): array => self::corte(self::momento($corte[0]), self::momento($corte[1]), $corte[2]),
            array_values(array_filter(self::cortesGuardados(), fn (array $corte): bool => self::momento($corte[0])->isToday())),
        );

        $ultima = self::ultimaConsulta();

        if ($ultima !== null && $ultima->isToday() && ! self::oficinaConectada() && Horario::abierto(now()) && Horario::abierto($ultima)) {
            $cortes[] = self::corte($ultima, null);
        }

        return $cortes;
    }

    /**
     * Los días anteriores con cortes (hasta DIAS_DE_CORTES - 1 atrás), del más nuevo al más viejo: cuántos y el más
     * largo. Para ver si los cortes siguen, antes de cambiar algo en la ventana de la oficina.
     *
     * @return list<array{dia: Carbon, cuantos: int, segundos: int}>
     */
    public static function cortesDeDiasAnteriores(): array
    {
        $dias = [];

        foreach (self::cortesGuardados() as [$desde, $hasta]) {
            $dia = self::momento($desde)->startOfDay();

            if ($dia->isToday()) {
                continue;
            }

            $clave = $dia->toDateString();
            $dias[$clave] ??= ['dia' => $dia, 'cuantos' => 0, 'segundos' => 0];
            $dias[$clave]['cuantos']++;
            $dias[$clave]['segundos'] = max($dias[$clave]['segundos'], $hasta - $desde);
        }

        krsort($dias);

        return array_values($dias);
    }

    /**
     * Cómo está la impresora, para la página, el ícono de arriba y la campana:
     * - "conectada": la PC de la oficina preguntó en los últimos SEGUNDOS_SIN_NOTICIAS;
     * - "desconectada": se conectó hoy, pero dejó de preguntar ("segundos": hace cuánto);
     * - "sin_conectar": no se conectó hoy (la última vez fue otro día);
     * - "sin_noticias": no hay noticias de ella (no preguntó en la última semana, o se borró la caché).
     * "abierta": si la oficina está abierta ahora. Con la oficina cerrada, que no esté conectada es lo normal: dice
     * "Apagada".
     *
     * @return array{estado: string, abierta: bool, segundos: int, texto: string, detalle: string}
     */
    public static function estado(): array
    {
        $abierta = Horario::abierto(now());
        $ultima = self::ultimaConsulta();
        $segundos = $ultima ? (int) abs($ultima->diffInSeconds(now())) : 0;

        if (self::oficinaConectada()) {
            $desde = self::conectadaDesde() ?? $ultima;

            // Si "conectada desde" quedó de antes (se borró la caché), vale la última consulta
            if ($desde->gt($ultima)) {
                $desde = $ultima;
            }

            return [
                'estado' => 'conectada',
                'abierta' => $abierta,
                'segundos' => $segundos,
                'texto' => 'Conectada',
                'detalle' => 'Desde ' . preg_replace('/^a /', '', self::cuando($desde)) . '.',
            ];
        }

        if ($ultima === null) {
            return [
                'estado' => 'sin_noticias',
                'abierta' => $abierta,
                'segundos' => 0,
                'texto' => $abierta ? 'Sin noticias' : 'Apagada',
                'detalle' => 'No hay noticias de la PC de la oficina.',
            ];
        }

        if (! $ultima->isToday()) {
            return [
                'estado' => 'sin_conectar',
                'abierta' => $abierta,
                'segundos' => $segundos,
                'texto' => $abierta ? 'Todavía no se conectó hoy' : 'Apagada',
                'detalle' => 'La última vez que respondió fue ' . self::cuando($ultima) . '.',
            ];
        }

        return [
            'estado' => 'desconectada',
            'abierta' => $abierta,
            'segundos' => $segundos,
            'texto' => $abierta ? 'Desconectada' : 'Apagada',
            'detalle' => 'Dejó de responder ' . self::cuando($ultima) . '.',
        ];
    }

    /** "a las 08:02" hoy, "ayer a las 19:30", o "el 18 de noviembre a las 19:30". */
    public static function cuando(Carbon $momento): string
    {
        return match (true) {
            $momento->isToday() => 'a las ' . $momento->format('H:i'),
            $momento->isYesterday() => 'ayer a las ' . $momento->format('H:i'),
            default => 'el ' . Domicilio::fechaLegible($momento) . ' a las ' . $momento->format('H:i'),
        };
    }

    /** "38 s", "3 min" o "1 h 20 min": lo que duró un corte. */
    public static function duracion(int $segundos): string
    {
        if ($segundos < 60) {
            return $segundos . ' s';
        }

        $minutos = (int) ceil($segundos / 60);

        return $minutos < 60 ? $minutos . ' min' : intdiv($minutos, 60) . ' h' . ($minutos % 60 ? ' ' . ($minutos % 60) . ' min' : '');
    }

    /** Cuándo terminó el corte que empezó en $desde (en segundos), o null si no terminó o no se anotó. */
    public static function finDelCorte(int $desde): ?Carbon
    {
        foreach (self::cortesGuardados() as [$inicio, $fin]) {
            if ($inicio === $desde) {
                return self::momento($fin);
            }
        }

        return null;
    }

    /**
     * @return list<array{0: int, 1: int, 2: ?string}> los cortes guardados, [desde, hasta] en segundos y su causa, del más
     *                                                  viejo al más nuevo
     */
    private static function cortesGuardados(): array
    {
        return array_values(array_filter(
            array_map(fn ($corte): array => is_array($corte)
                ? [(int) ($corte[0] ?? 0), (int) ($corte[1] ?? 0), is_string($corte[2] ?? null) ? $corte[2] : null]
                : [0, 0, null], (array) Ajuste::obtener(self::CORTES, [])),
            fn (array $corte): bool => $corte[0] > 0 && $corte[1] >= $corte[0],
        ));
    }

    private static function momento(mixed $segundos): ?Carbon
    {
        return is_numeric($segundos) && (int) $segundos > 0
            ? Carbon::createFromTimestamp((int) $segundos, config('app.timezone'))
            : null;
    }

    /** @return array{desde: Carbon, hasta: ?Carbon, segundos: int, minutos: int, causa: ?string} */
    private static function corte(Carbon $desde, ?Carbon $hasta, ?string $causa = null): array
    {
        $segundos = (int) abs($desde->diffInSeconds($hasta ?? now()));

        return [
            'desde' => $desde,
            'hasta' => $hasta,
            'segundos' => $segundos,
            'minutos' => max(1, (int) ceil($segundos / 60)),
            'causa' => $causa,
        ];
    }

    /**
     * La impresora de ESTA PC. La usa el sistema cuando imprime directo y también
     * `impresion:atender` en la PC de la oficina.
     * Con IMPRESORA_TICKETS=archivo:C:/ruta/ticket.bin no imprime: guarda en ese archivo
     * lo que iría a la impresora. Sirve para probar sin gastar papel.
     */
    public static function conector(): PrintConnector
    {
        $impresora = (string) config('encarbox.impresora_tickets');

        return str_starts_with($impresora, 'archivo:')
            ? new FilePrintConnector(substr($impresora, 8))
            : new WindowsPrintConnector($impresora);
    }

    /** En el panel, quien pidió el ticket se entera si en la oficina no hay quien lo imprima. */
    private static function avisarSiLaOficinaNoEscucha(bool $sinVencer): void
    {
        if (app()->runningInConsole() || self::oficinaConectada()) {
            return;
        }

        Notification::make()
            ->title('La impresora de la oficina no está conectada')
            ->body($sinVencer
                ? 'Queda en espera y sale solo cuando abran "Impresora de Encarbox" en la PC de la oficina, aunque sea mañana.'
                : 'El ticket queda en espera. Sale solo cuando abran "Impresora de Encarbox" en la PC de la oficina. Si pasan más de ' . self::HORAS_DE_ESPERA . ' horas, vuelve a imprimirlo en «Impresora».')
            ->warning()
            ->persistent()
            ->send();
    }
}
