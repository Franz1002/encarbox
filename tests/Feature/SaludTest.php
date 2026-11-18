<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Tests\TestCase;

/**
 * /up, la dirección que mira el aviso externo si el sitio se cae (parte 4 del plan de seguridad): responde
 * bien solo si el sistema arranca y la base de datos responde.
 */
class SaludTest extends TestCase
{
    public function test_con_todo_bien_responde_que_anda(): void
    {
        $this->get('/up')->assertOk()->assertSee('Application up');
    }

    public function test_con_la_base_de_datos_caida_avisa_sin_mostrar_el_error(): void
    {
        Exceptions::fake();
        // Como en el hosting: sin el modo de depuración, que mostraría el error entero
        config(['app.debug' => false]);

        // Una base que no existe: como si el servidor de la base no respondiera
        config(['database.connections.sqlite.database' => '/no-existe/encarbox-' . uniqid() . '.sqlite']);
        DB::purge('sqlite');

        $this->get('/up')
            ->assertStatus(500)
            ->assertSee('experiencing problems')
            ->assertDontSee('no-existe');
    }
}
