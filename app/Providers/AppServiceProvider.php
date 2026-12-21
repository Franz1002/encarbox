<?php

namespace App\Providers;

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        \Carbon\Carbon::setLocale('es');

        // /up es la dirección que mira el aviso externo si el sitio se cae (parte 4 del plan de seguridad).
        // Además de que el sistema arranque, que la base de datos responda: con la base caída, el panel no
        // sirve y /up seguía diciendo que todo andaba bien. Si falla, /up responde 500 sin mostrar el error
        Event::listen(DiagnosingHealth::class, fn () => DB::select('select 1'));

        // La dirección, la ubicación, los celulares y el horario de la oficina salen de la sucursal principal (V4, 21 de
        // diciembre: App\Services\Sucursales). Se leen de nuevo en cada arranque; sin la tabla, queda lo de config
        \App\Services\Sucursales::olvidar();
    }
}