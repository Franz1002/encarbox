<?php

use App\Http\Middleware\CabecerasSeguridad;
use App\Http\Middleware\ContarVisitas;
use App\Http\Middleware\SinWww;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

        // «Seguir mi paquete», desde una página que quedó abierta horas (el inicio en un celular, 22 de diciembre): en vez
        // de «419 Page Expired», el formulario otra vez, con el número que ya escribió. No se saltea la comprobación
        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() !== 419 || ! $request->routeIs('seguimiento.consultar')) {
                return null;
            }

            $codigo = $request->input('codigo');

            return redirect()->route('seguimiento')
                ->withInput(['codigo' => is_string($codigo) ? mb_substr($codigo, 0, 20) : null])
                ->withErrors(['digitos' => 'La página estuvo abierta mucho rato. Escriba otra vez los 4 dígitos.']);
        });
    })->create();
