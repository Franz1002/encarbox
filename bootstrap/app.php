<?php

use App\Http\Middleware\CabecerasSeguridad;
use App\Http\Middleware\ContarVisitas;
use App\Http\Middleware\SinWww;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn() => route('filament.admin.auth.login'));

        // En todas las respuestas, también las del panel y las del sitio público
        $middleware->append(CabecerasSeguridad::class);

        // https://www.encarbox.org/… lleva a https://encarbox.org/…: una sola dirección para Google.
        // Va después de las cabeceras, así la redirección también las lleva
        $middleware->append(SinWww::class);

        // El contador de visitas del sitio (App\Services\VisitasSitio): solo cuenta las páginas de su lista
        $middleware->appendToGroup('web', ContarVisitas::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Cada error que se reporta, también para el superusuario: Seguridad → Errores y la campana (3 de diciembre).
        // Sigue al registro de siempre (storage/logs)
        $exceptions->report(function (\Throwable $e): void {
            \App\Services\ErroresSistema::anotar($e);
        });
    })->create();
