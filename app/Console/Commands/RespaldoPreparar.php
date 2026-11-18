<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Arma ~/.encarbox-respaldo.cnf, el archivo con el usuario y la contraseña de MySQL que usa el respaldo de
 * cada noche (scripts/hosting/respaldo-encarbox.sh). Se corre una vez en el hosting, y otra vez si cambia la
 * contraseña de la base de datos.
 *
 * Los saca de la configuración del sistema (el .env), sin mostrarlos: así nadie tiene que copiarlos a mano ni
 * pegarlos en ningún lado. El archivo queda legible solo para la cuenta del hosting (permisos 600), y la
 * contraseña va ahí y no en la línea de mysqldump, donde la vería cualquiera que liste los procesos.
 */
class RespaldoPreparar extends Command
{
    protected $signature = 'respaldo:preparar
        {--archivo= : Dónde guardarlo (si no se dice, ~/.encarbox-respaldo.cnf)}
        {--conexion= : La conexión de la base de datos (si no se dice, la del sistema)}';

    protected $description = 'Prepara el acceso a la base de datos para el respaldo de cada noche, sin mostrar la contraseña';

    public function handle(): int
    {
        $nombre = (string) ($this->option('conexion') ?: config('database.default'));
        $conexion = config("database.connections.{$nombre}");

        if (! is_array($conexion) || ! in_array($conexion['driver'] ?? null, ['mysql', 'mariadb'], true)) {
            $this->error("El respaldo es para MySQL y la conexión \"{$nombre}\" no lo es.");

            return self::FAILURE;
        }

        $ruta = (string) ($this->option('archivo') ?: $this->carpetaPersonal() . '/.encarbox-respaldo.cnf');

        if (str_starts_with($ruta, '/.encarbox')) {
            $this->error('No se sabe cuál es la carpeta de esta cuenta: di dónde guardarlo con --archivo=');

            return self::FAILURE;
        }

        try {
            $contenido = implode("\n", [
                '# Para el respaldo de cada noche (scripts/hosting/respaldo-encarbox.sh). Lo armó `php artisan respaldo:preparar`.',
                '# Tiene la contraseña de la base de datos: solo lo puede leer esta cuenta. No lo muestres ni lo copies.',
                '[client]',
                'user=' . self::valor((string) ($conexion['username'] ?? '')),
                'password=' . self::valor((string) ($conexion['password'] ?? '')),
                'host=' . self::valor((string) ($conexion['host'] ?? 'localhost')),
                'port=' . (int) ($conexion['port'] ?? 3306),
                '',
                // mysqldump no lee este grupo: es para que el guion sepa qué base copiar
                '[encarbox]',
                'base=' . (string) ($conexion['database'] ?? ''),
                '',
            ]);
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        // Primero los permisos y después la contraseña: no hay un instante en que otro lo pueda leer
        $temporal = $ruta . '.tmp';
        @unlink($temporal);
        touch($temporal);
        chmod($temporal, 0600);
        file_put_contents($temporal, $contenido);
        rename($temporal, $ruta);

        $this->info("Listo: {$ruta}");
        $this->line('Solo lo puede leer esta cuenta. Si un día cambia la contraseña de la base de datos, vuelve a correr este comando.');

        return self::SUCCESS;
    }

    /** La carpeta de la cuenta del hosting (/home/u…). */
    private function carpetaPersonal(): string
    {
        return rtrim((string) (getenv('HOME') ?: ($_SERVER['HOME'] ?? '')), '/');
    }

    /**
     * Un valor para el archivo de opciones de MySQL, entre comillas: así un "#" no se lee como comentario.
     * Dentro, la barra invertida se escribe doble.
     */
    private static function valor(string $valor): string
    {
        if (str_contains($valor, "\n") || str_contains($valor, "\r")) {
            throw new \InvalidArgumentException('Un dato de la conexión tiene un salto de línea: no se puede guardar así.');
        }

        $comilla = ! str_contains($valor, '"') ? '"' : (! str_contains($valor, "'") ? "'" : null);

        if ($comilla === null) {
            throw new \InvalidArgumentException('La contraseña tiene comillas simples y dobles a la vez: no se puede guardar en el archivo de MySQL.');
        }

        return $comilla . str_replace('\\', '\\\\', $valor) . $comilla;
    }
}
