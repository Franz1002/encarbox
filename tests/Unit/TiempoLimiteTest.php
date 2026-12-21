<?php

namespace Tests\Unit;

use App\Support\TiempoLimite;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;

/** Un tope de tiempo puesto en la consola corta la cola o las pruebas enteras (App\Support\TiempoLimite). */
class TiempoLimiteTest extends TestCase
{
    public function test_en_la_consola_no_pone_un_tope(): void
    {
        $antes = ini_get('max_execution_time');
        ini_set('max_execution_time', '0');
        TiempoLimite::alMenos(90);
        $sinTope = (int) ini_get('max_execution_time');

        // Uno que ya existe y es menor, sí se sube; uno mayor queda como está
        set_time_limit(30);
        TiempoLimite::alMenos(90);
        $subido = (int) ini_get('max_execution_time');
        set_time_limit(300);
        TiempoLimite::alMenos(90);
        $mayor = (int) ini_get('max_execution_time');
        set_time_limit((int) $antes);

        $this->assertSame([0, 90, 300], [$sinTope, $subido, $mayor]);
    }

    public function test_nadie_llama_a_set_time_limit_por_su_cuenta(): void
    {
        $archivos = [];

        foreach (Finder::create()->files()->in(dirname(__DIR__, 2) . '/app')->name('*.php')->notName('TiempoLimite.php')->contains('/\bset_time_limit\(/') as $archivo) {
            $archivos[] = $archivo->getRelativePathname();
        }

        $this->assertSame([], $archivos);
    }
}
