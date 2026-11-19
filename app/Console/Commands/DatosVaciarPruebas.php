<?php

namespace App\Console\Commands;

use App\Models\Ajuste;
use App\Models\Bitacora;
use App\Models\User;
use App\Services\EstadoRespaldo;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Deja el sistema listo para atender: vacía los datos de prueba del hosting, una sola vez. Lo pidió Franz el 19 de
 * noviembre de 2026, cuando todo lo que había en el hosting era de prueba.
 *
 * Borra los paquetes, la caja (los movimientos y los cierres, juntos), lo de WhatsApp (los mensajes, las bajas y
 * lo leído), los vendedores y sus recojos, las incidencias, las colas de la impresora y de los avisos, y los
 * archivos que van con eso: los comprobantes de pago y las fotos de las incidencias. Los paquetes nuevos se numeran
 * desde el #1001 (recibo R-01001): así ninguno repite el número de un talón de prueba que haya quedado pegado.
 *
 * Quedan las cuentas con sus roles, el QR de cobro, la tarifa y los demás ajustes, el uso de los mapas, las
 * distancias por calle, el registro de accesos, la bitácora y las sesiones abiertas (nadie vuelve a entrar).
 *
 * El libro de caja nunca se borra: esta es la única vez, y queda en la bitácora con lo que se vació. Por eso:
 * - Sin --confirmar solo muestra lo que borraría. Para borrar hay que escribir dónde corre: --confirmar=encarbox.org.
 * - Pide un respaldo bueno de los últimos 30 minutos (el guion de cada noche, corrido a mano). En el hosting no se
 *   pueden lanzar otros procesos (proc_open), así que el comando no lo puede hacer solo.
 * - Es de una sola vez: después, todo lo que hay es de verdad. La marca queda en el ajuste datos.vaciados.
 * - Todo o nada: si algo falla, no se borra nada.
 *
 * No pregunta nada mientras corre (como los demás comandos del hosting): todo va en la línea del comando.
 */
class DatosVaciarPruebas extends Command
{
    protected $signature = 'datos:vaciar-pruebas
        {--confirmar= : Dónde corre el sistema (encarbox.org). Sin esto, solo muestra lo que borraría}';

    protected $description = 'Vacía los datos de prueba antes de empezar a atender (una sola vez y con un respaldo recién hecho)';

    /**
     * Tabla => cómo se llama. Se vacían en este orden: primero lo que apunta a otra tabla, y los paquetes al final,
     * porque casi todo apunta a ellos.
     */
    public const TABLAS = [
        'recojos' => 'Recojos de vendedores',
        'vendedores' => 'Vendedores',
        'incidencias' => 'Incidencias',
        'movimientos' => 'Movimientos de caja',
        'cierres_caja' => 'Cierres de caja',
        'whatsapp_mensajes' => 'Mensajes de WhatsApp',
        'whatsapp_vistos' => 'Conversaciones leídas',
        'whatsapp_bajas' => 'Bajas de WhatsApp',
        'whatsapp_conversations' => 'Conversaciones del WhatsApp viejo',
        'impresiones' => 'Impresiones (tickets y talones)',
        'posiciones_repartidor' => 'Ubicaciones en vivo',
        'jobs' => 'Pendientes en la cola (avisos y rutas)',
        'failed_jobs' => 'Fallidos de la cola',
        'packages' => 'Paquetes',
    ];

    /** Las carpetas de los archivos privados (disco local) que van con esos datos. La del QR de cobro (cobro/) no. */
    public const CARPETAS = [
        'comprobantes' => 'Comprobantes de pago',
        'incidencias' => 'Fotos de incidencias',
    ];

    /** El número del primer paquete de verdad. */
    public const PRIMER_NUMERO = 1001;

    /** Qué tan reciente tiene que ser el respaldo. */
    public const MINUTOS_RESPALDO = 30;

    /** El ajuste que dice cuándo se vació (y que no deja hacerlo de nuevo). */
    public const MARCA = 'datos.vaciados';

    public const DESCRIPCION = 'Vació los datos de prueba';

    public function handle(): int
    {
        // Leída de la base, sin la caché de los ajustes: es lo que impide borrar datos de verdad
        $vaciados = Ajuste::query()->find(self::MARCA)?->valor;

        if (filled($vaciados)) {
            $this->error('Los datos de prueba ya se vaciaron el ' . EstadoRespaldo::cuando(Carbon::parse($vaciados)) . '.');
            $this->line('Este comando es para una sola vez: desde entonces, todo lo que hay en el sistema es de verdad.');

            return self::FAILURE;
        }

        $donde = mb_strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        $respaldo = EstadoRespaldo::ultimoBueno();
        $tablas = $this->contarTablas();
        $archivos = $this->contarArchivos();
        $siguiente = $this->siguienteNumero();

        if ($this->option('confirmar') === null) {
            $this->mostrar($donde, $respaldo, $tablas, $archivos, $siguiente);

            return self::SUCCESS;
        }

        if ($donde === '' || mb_strtolower(trim((string) $this->option('confirmar'))) !== $donde) {
            $this->error('No se borró nada: hay que escribir dónde corre este sistema' . ($donde !== '' ? ", --confirmar={$donde}" : '') . '.');
            $this->line('Corre primero el comando sin --confirmar: muestra lo que se borraría y la línea exacta.');

            return self::FAILURE;
        }

        if (! self::respaldoSirve($respaldo)) {
            $this->error('No se borró nada: hace falta un respaldo de los últimos ' . self::MINUTOS_RESPALDO . ' minutos.');
            $this->line($this->textoRespaldo($respaldo));

            return self::FAILURE;
        }

        $momento = now();

        try {
            // Antes de borrar: es un cambio de la tabla, que MySQL guarda en el momento (no espera a la transacción).
            // Si después algo falla, solo queda saltada la numeración, y ningún número se repite
            $this->numerarDesde($siguiente);

            $borrados = DB::transaction(fn (): array => $this->vaciar($archivos, $respaldo, $siguiente, $momento));
        } catch (\Throwable $e) {
            report($e);
            $this->error('No se borró nada: ' . $e->getMessage());

            return self::FAILURE;
        }

        // Los archivos, recién con la base vaciada: si algo hubiera fallado antes, los paquetes seguirían
        // apuntando a sus comprobantes
        $quedaron = $this->borrarArchivos();

        // El resumen de Inicio guarda sus números un minuto
        Cache::forget('dashboard.stats');
        Cache::forget('dashboard.chart30');

        $this->info('Listo: se vaciaron los datos de prueba.');
        $this->table(['Se borró', 'Cuánto'], $this->filas($borrados, $archivos));

        foreach ($quedaron as $carpeta) {
            $this->warn("No se pudo borrar la carpeta {$carpeta}: bórrala a mano, con rm -r storage/app/private/{$carpeta}");
        }

        $this->line('El próximo paquete es el #' . $siguiente . ' (recibo R-' . str_pad((string) $siguiente, 5, '0', STR_PAD_LEFT) . ').');

        if ($this->contador() < $siguiente) {
            $this->warn('La base de datos no confirma el número del próximo paquete: revisa el primero que registres.');
        }

        $this->line('Quedó anotado en la bitácora (Seguridad → Bitácora), con lo que se borró.');
        $this->newLine();
        $this->line('Falta, a mano:');
        // Solo lo de antes de vaciar (--min-age, por la fecha del archivo, que el respaldo conserva en el Drive): si
        // esta línea se corre otro día, los comprobantes de verdad que subió el respaldo después se quedan donde están
        $this->line('1. En el Drive, aparta los archivos de prueba que guardó el respaldo (el QR de cobro se queda):');
        $this->line('   ~/bin/rclone move "drive-encarbox:Respaldos Encarbox/archivos" "drive-encarbox:Respaldos Encarbox/antes-de-atender"'
            . ' --exclude "cobro/**" --min-age "' . $momento->toIso8601String() . '" --delete-empty-src-dirs');
        $this->line('2. En el primer cierre de caja, el sistema te pide el fondo inicial: el cambio con el que empieza la caja.');

        return self::SUCCESS;
    }

    /** Sin --confirmar: dónde corre, lo que se borraría, lo que queda y cómo seguir. */
    private function mostrar(string $donde, ?Carbon $respaldo, array $tablas, array $archivos, int $siguiente): void
    {
        $this->info('Vaciar los datos de prueba de ' . ($donde !== '' ? $donde : 'este sistema') . ' (todavía no se borró nada)');
        $this->table(['Se borraría', 'Cuánto'], $this->filas($tablas, $archivos));

        $this->line('Se quedan las cuentas (' . User::query()->count() . ') con sus roles, el QR de cobro, la tarifa y los demás ajustes,'
            . ' el uso de los mapas, las distancias por calle, el registro de accesos, la bitácora y las sesiones abiertas.');
        $this->line('El próximo paquete será el #' . $siguiente . ' (recibo R-' . str_pad((string) $siguiente, 5, '0', STR_PAD_LEFT) . ').');
        $this->newLine();

        if (self::respaldoSirve($respaldo)) {
            $this->line($this->textoRespaldo($respaldo));
        } else {
            $this->warn($this->textoRespaldo($respaldo));
        }

        $this->newLine();
        $this->line('Para vaciar (no se puede deshacer; solo se vuelve atrás con el respaldo):');
        $this->line('   php artisan datos:vaciar-pruebas --confirmar=' . ($donde !== '' ? $donde : '…'));
    }

    /** Cómo está el respaldo, y qué hacer si no sirve. */
    private function textoRespaldo(?Carbon $respaldo): string
    {
        $hacer = 'Antes de vaciar, haz uno: bash scripts/hosting/respaldo-encarbox.sh';

        if ($respaldo === null) {
            return 'Respaldo: todavía no hay ninguno bueno. ' . $hacer;
        }

        $texto = 'Respaldo: el último bueno es del ' . EstadoRespaldo::cuando($respaldo) . ' (' . self::hace($respaldo) . ')';

        return self::respaldoSirve($respaldo) ? $texto . ': sirve.' : $texto . '. ' . $hacer;
    }

    /** Un respaldo bueno, de los últimos 30 minutos. */
    private static function respaldoSirve(?Carbon $respaldo): bool
    {
        return $respaldo !== null
            && $respaldo->gte(now()->subMinutes(self::MINUTOS_RESPALDO))
            // Uno "del futuro" no se entiende: no sirve
            && $respaldo->lte(now()->addMinutes(5));
    }

    /** "hace 3 minutos", "hace 4 horas", "hace 2 días" */
    private static function hace(Carbon $fecha): string
    {
        $minutos = (int) floor(max(0, $fecha->diffInMinutes(now(), false)));

        return match (true) {
            $minutos < 1 => 'recién',
            $minutos < 120 => 'hace ' . $minutos . ($minutos === 1 ? ' minuto' : ' minutos'),
            $minutos < 48 * 60 => 'hace ' . intdiv($minutos, 60) . ' horas',
            default => 'hace ' . intdiv($minutos, 24 * 60) . ' días',
        };
    }

    /** Cuántas filas tiene cada tabla que se vacía. */
    private function contarTablas(): array
    {
        $cuantas = [];

        foreach (array_keys(self::TABLAS) as $tabla) {
            $cuantas[$tabla] = Schema::hasTable($tabla) ? DB::table($tabla)->count() : 0;
        }

        return $cuantas;
    }

    /** Cuántos archivos tiene cada carpeta que se borra, y cuánto ocupan. */
    private function contarArchivos(): array
    {
        $disco = Storage::disk('local');
        $cuantos = [];

        foreach (array_keys(self::CARPETAS) as $carpeta) {
            $lista = $disco->allFiles($carpeta);
            $cuantos[$carpeta] = [
                'cantidad' => count($lista),
                'bytes' => array_sum(array_map(fn (string $archivo): int => (int) $disco->size($archivo), $lista)),
            ];
        }

        return $cuantos;
    }

    /** Las filas para mostrar: los paquetes primero, después lo demás y los archivos. */
    private function filas(array $tablas, array $archivos): array
    {
        $filas = [];

        foreach (self::enOrden() as $tabla => $nombre) {
            $filas[] = [$nombre, (string) ($tablas[$tabla] ?? 0)];
        }

        foreach (self::CARPETAS as $carpeta => $nombre) {
            $cantidad = $archivos[$carpeta]['cantidad'];
            $filas[] = [$nombre . ' (archivos)', $cantidad . ($cantidad > 0 ? ' (' . self::tamano($archivos[$carpeta]['bytes']) . ')' : '')];
        }

        return $filas;
    }

    /** Las tablas como se muestran: los paquetes primero (se vacían al final). */
    private static function enOrden(): array
    {
        return ['packages' => self::TABLAS['packages']] + self::TABLAS;
    }

    /** "4,5 MB", "120 KB" */
    private static function tamano(int $bytes): string
    {
        return $bytes >= 1024 * 1024
            ? number_format($bytes / 1024 / 1024, 1, ',', '.') . ' MB'
            : max(1, (int) round($bytes / 1024)) . ' KB';
    }

    /**
     * Borra todo, revisa que quedó vacío y deja la marca y la bitácora. Devuelve cuántas filas borró de cada tabla.
     * Va dentro de una transacción: si algo falla (también la bitácora), no queda nada borrado.
     */
    private function vaciar(array $archivos, Carbon $respaldo, int $siguiente, Carbon $momento): array
    {
        $borrados = [];

        foreach (array_keys(self::TABLAS) as $tabla) {
            // Por la base, sin los modelos: Movimiento y CierreCaja no dejan borrar, y esta es la única excepción.
            // Lo que apunta a otra tabla va antes, así cada fila se cuenta donde estaba
            $borrados[$tabla] = Schema::hasTable($tabla) ? DB::table($tabla)->delete() : 0;
        }

        foreach (self::TABLAS as $tabla => $nombre) {
            if (Schema::hasTable($tabla) && DB::table($tabla)->exists()) {
                throw new RuntimeException("\"{$nombre}\" no quedó vacío.");
            }
        }

        Ajuste::guardar(self::MARCA, $momento->toIso8601String());

        $cambios = [];

        foreach (self::enOrden() as $tabla => $nombre) {
            if ($borrados[$tabla] > 0) {
                $cambios[] = Bitacora::dato($nombre, $borrados[$tabla]);
            }
        }

        foreach (self::CARPETAS as $carpeta => $nombre) {
            $cantidad = $archivos[$carpeta]['cantidad'];

            if ($cantidad > 0) {
                $cambios[] = Bitacora::dato($nombre, $cantidad . ($cantidad === 1 ? ' archivo' : ' archivos'));
            }
        }

        $cambios[] = Bitacora::dato('Respaldo de antes', EstadoRespaldo::cuando($respaldo));
        $cambios[] = Bitacora::dato('Próximo paquete', '#' . $siguiente);

        // Directo y no con Bitacora::anotar, que nunca frena: aquí, si no queda anotado, no se borra nada
        Bitacora::create([
            'user_id' => null,
            'area' => 'sistema',
            'descripcion' => self::DESCRIPCION,
            'cambios' => $cambios,
            'ip' => null,
        ]);

        return $borrados;
    }

    /** Borra las carpetas de los archivos de prueba. Devuelve las que no se pudieron borrar. */
    private function borrarArchivos(): array
    {
        $disco = Storage::disk('local');
        $quedaron = [];

        foreach (array_keys(self::CARPETAS) as $carpeta) {
            $disco->deleteDirectory($carpeta);

            if ($disco->allFiles($carpeta) !== []) {
                $quedaron[] = $carpeta;
            }
        }

        return $quedaron;
    }

    /**
     * El número del próximo paquete: el #1001, o el que sigue al más alto que se haya usado, aunque ese paquete ya
     * no esté (un talón con ese número puede seguir pegado en algún lado).
     */
    private function siguienteNumero(): int
    {
        return max(self::PRIMER_NUMERO, (int) DB::table('packages')->max('id') + 1, $this->contador());
    }

    /** El número que la base le daría al próximo paquete (0 si no se sabe). */
    private function contador(): int
    {
        $base = DB::connection();
        $tabla = $base->getTablePrefix() . 'packages';

        try {
            if (in_array($base->getDriverName(), ['mysql', 'mariadb'], true)) {
                // MySQL 8 guarda este dato en caché hasta un día: que lo lea al momento. MariaDB no tiene esa opción
                try {
                    $base->statement('SET SESSION information_schema_stats_expiry = 0');
                } catch (\Throwable) {
                }

                return (int) ($base->selectOne(
                    'SELECT AUTO_INCREMENT AS siguiente FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
                    [$tabla],
                )->siguiente ?? 0);
            }

            if ($base->getDriverName() === 'sqlite') {
                return (int) ($base->selectOne('SELECT seq FROM sqlite_sequence WHERE name = ?', [$tabla])->seq ?? 0) + 1;
            }
        } catch (\Throwable) {
        }

        return 0;
    }

    /** Hace que el próximo paquete tenga ese número. Borrar no cambia la numeración: la sigue la base. */
    private function numerarDesde(int $numero): void
    {
        $base = DB::connection();
        $tabla = $base->getTablePrefix() . 'packages';

        match ($base->getDriverName()) {
            'mysql', 'mariadb' => $base->statement('ALTER TABLE `' . $tabla . '` AUTO_INCREMENT = ' . $numero),
            'sqlite' => $base->update('UPDATE sqlite_sequence SET seq = ? WHERE name = ?', [$numero - 1, $tabla]) > 0
                || $base->insert('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', [$tabla, $numero - 1]),
            default => throw new RuntimeException('Solo se sabe cambiar la numeración de los paquetes en MySQL y SQLite.'),
        };
    }
}
