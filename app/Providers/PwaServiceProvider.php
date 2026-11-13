<?php

namespace App\Providers;

use App\Support\BarraMovil;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Hace que el sistema se use como una app en el celular (PWA):
 * - agrega al <head> del panel el manifiesto, el ícono y el service worker, para poder instalarlo;
 * - y, para quien ya inició sesión, la barra de abajo con los accesos de todos los días
 *   y el aviso para instalar la app.
 */
class PwaServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_END,
            fn (): string => view('pwa.head')->render(),
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            fn (): string => self::barra(),
        );
    }

    /** La barra de abajo y el aviso para instalar. En la pantalla de inicio de sesión no van: todavía no hay a dónde ir. */
    private static function barra(): string
    {
        if (! filament()->auth()->check()) {
            return '';
        }

        try {
            return view('pwa.barra', ['botones' => BarraMovil::botones()])->render();
        } catch (Throwable $e) {
            // La barra es una ayuda: si algo falla al armarla, queda anotado y el panel sigue funcionando sin ella
            report($e);

            return '';
        }
    }
}
