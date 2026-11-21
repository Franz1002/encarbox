<?php

namespace Tests\Feature;

use App\Console\Commands\SitioRevisar;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

/**
 * php artisan sitio:revisar: comprueba que el sitio responde (/up). Lo corre el guion de actualizar al terminar
 * (21 de noviembre), para que una actualización que rompe algo se vea en ese mismo momento.
 * Termina con 0 si responde bien, con 1 si respondió con un error del sistema y con 2 si desde ahí no se pudo
 * comprobar (no llegó al sitio, o algo de adelante rechazó el pedido): eso no es una alarma.
 */
class SitioRevisarTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Como en el hosting: la dirección sale de APP_URL, se escriba con la barra del final o sin ella
        config(['app.url' => 'https://encarbox.test/']);
        Sleep::fake();
    }

    public function test_con_el_sitio_andando_lo_dice(): void
    {
        Http::fake(['https://encarbox.test/up' => Http::response('Application up', 200)]);

        $this->artisan('sitio:revisar')
            ->expectsOutput('El sitio responde bien: https://encarbox.test/up')
            ->assertExitCode(0);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $pedido) => $pedido->method() === 'GET'
            && $pedido->url() === 'https://encarbox.test/up'
            // Se presenta con su nombre: un pedido sin él es más fácil que lo rechace un cortafuegos
            && $pedido->header('User-Agent') === ['Encarbox sitio:revisar']);
        Sleep::assertNeverSlept();
    }

    public function test_si_responde_con_error_insiste_y_despues_avisa(): void
    {
        Http::fake(['*' => Http::response('Server Error', 500)]);

        $this->artisan('sitio:revisar')
            ->expectsOutput('El sitio no responde bien: respondió 500 en https://encarbox.test/up, en los 3 intentos.')
            ->assertExitCode(1);

        // Tres pedidos, con su espera entre uno y otro
        Http::assertSentCount(SitioRevisar::INTENTOS);
        Sleep::assertSleptTimes(SitioRevisar::INTENTOS - 1);
    }

    public function test_un_tropiezo_de_un_instante_no_es_una_caida(): void
    {
        // Recién actualizado, el primer pedido puede fallar: si el siguiente sale bien, el sitio anda
        Http::fake(['*' => Http::sequence()->push('Service Unavailable', 503)->push('Application up', 200)]);

        $this->artisan('sitio:revisar')
            ->expectsOutput('El sitio responde bien: https://encarbox.test/up (al segundo intento)')
            ->assertExitCode(0);

        Http::assertSentCount(2);
    }

    public function test_si_no_puede_llegar_al_sitio_lo_dice_aparte(): void
    {
        // No es lo mismo que una caída: puede ser que el servidor no logre llamarse a sí mismo
        Http::fake(['*' => Http::failedConnection('cURL error 28: Operation timed out after 15001 milliseconds with 0 bytes received (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://encarbox.test/up')]);

        $this->artisan('sitio:revisar')
            ->expectsOutput('No se pudo llegar al sitio desde aquí (https://encarbox.test/up): tardó demasiado en responder (cURL error 28).')
            ->assertExitCode(SitioRevisar::NO_SE_PUDO_LLEGAR);

        Http::assertSentCount(SitioRevisar::INTENTOS);
    }

    public function test_si_alguna_vez_contesto_con_error_cuenta_como_error(): void
    {
        // Un intento sin llegar y dos con error: el sitio está, y responde mal
        Http::fake(['*' => Http::sequence()
            ->pushResponse(Http::failedConnection('cURL error 7: Failed to connect'))
            ->push('Server Error', 500)
            ->push('Server Error', 500)]);

        $this->artisan('sitio:revisar')
            ->expectsOutput('El sitio no responde bien: respondió 500 en https://encarbox.test/up, en 2 de los 3 intentos.')
            ->assertExitCode(1);
    }

    public function test_sin_la_pagina_de_up_tambien_es_un_error(): void
    {
        // Un 404 en /up: el sistema no está sirviendo sus rutas (o contesta otro sitio)
        Http::fake(['*' => Http::response('Not Found', 404)]);

        $this->artisan('sitio:revisar')
            ->expectsOutput('El sitio no responde bien: respondió 404 en https://encarbox.test/up, en los 3 intentos.')
            ->assertExitCode(1);
    }

    public function test_un_pedido_rechazado_no_es_una_caida(): void
    {
        // Un cortafuegos o un límite de pedidos adelante del sitio: el sistema puede estar andando perfecto
        Http::fake(['*' => Http::response('Forbidden', 403)]);

        $this->artisan('sitio:revisar')
            ->expectsOutput('El sitio contestó 403 a este pedido (https://encarbox.test/up): desde aquí no se pudo comprobar.')
            ->assertExitCode(SitioRevisar::NO_SE_PUDO_LLEGAR);

        Http::assertSentCount(SitioRevisar::INTENTOS);
    }

    public function test_un_error_de_conexion_que_no_conoce_lo_muestra_corto(): void
    {
        Http::fake(['*' => Http::failedConnection('cURL error 56: Recv failure: Connection reset by peer (see https://curl.haxx.se/libcurl/c/libcurl-errors.html) for https://encarbox.test/up')]);

        $this->artisan('sitio:revisar')
            ->expectsOutput('No se pudo llegar al sitio desde aquí (https://encarbox.test/up): cURL error 56: Recv failure: Connection reset by peer.')
            ->assertExitCode(SitioRevisar::NO_SE_PUDO_LLEGAR);
    }
}
