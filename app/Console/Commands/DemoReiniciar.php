<?php

namespace App\Console\Commands;

use App\Support\Demo;
use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Deja la demo como al principio (App\Support\Demo): borra su base entera, la vuelve a armar y carga los datos de
 * ejemplo (DemoSeeder). Lo corre Franz cuando quiere, en la copia de la demo (Franz eligió "solo cuando yo lo pida").
 *
 * Solo corre con DEMO=true: en el sistema de verdad (encarbox.org), en la laptop o en la oficina, no hace nada y lo
 * dice. Y pregunta antes de borrar, salvo con --si.
 */
class DemoReiniciar extends Command
{
    protected $signature = 'demo:reiniciar {--si : No preguntar antes de borrar}';

    protected $description = 'Solo en la demo (DEMO=true): borra todo y la deja con los datos de ejemplo';

    /** Lo privado que dejan los clientes simulados, el QR de ejemplo y los logos de los vendedores: se borra con la base. */
    private const CARPETAS = ['comprobantes', 'incidencias', 'cobro', 'whatsapp', 'capturas', 'vendedores'];

    public function handle(): int
    {
        if (! Demo::activo()) {
            $this->error('Esto es solo para la demo: este sistema no tiene DEMO=true en su .env. No se borró nada.');

            return self::FAILURE;
        }

        $base = (string) DB::connection()->getDatabaseName();

        $this->warn("Se va a borrar TODO lo de la base «{$base}» y se va a cargar la demo de nuevo.");

        if (! $this->option('si') && ! $this->confirm('¿Seguro? Es la base de la demo, no la de verdad', false)) {
            $this->info('No se borró nada.');

            return self::SUCCESS;
        }

        $this->line('Armando la base de nuevo…');
        Artisan::call('migrate:fresh', ['--force' => true]);

        foreach (self::CARPETAS as $carpeta) {
            Storage::disk('local')->deleteDirectory($carpeta);
        }

        Cache::flush();

        $this->line('Cargando los datos de ejemplo…');
        (new DemoSeeder())->setCommand($this)->run();

        $this->info('Listo: la demo quedó como al principio. Se entra con los botones de cada rol en ' . url('/admin') . '.');

        return self::SUCCESS;
    }
}
