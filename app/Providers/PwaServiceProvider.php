<?php

namespace App\Providers;

use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\ServiceProvider;

/**
 * Hace que el sistema se pueda instalar como app en el celular (PWA):
 * agrega al <head> del panel el manifiesto, el ícono y el service worker.
 */
class PwaServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_END,
            fn (): string => view('pwa.head')->render(),
        );
    }
}