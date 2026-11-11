<?php

namespace App\Providers\Filament;

use App\Http\Controllers\ComprobanteController;
use App\Http\Controllers\QrCobroController;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Filament\FontProviders\LocalFontProvider;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->profile()
            ->brandName('EncarBox')
            ->brandLogo(fn() => view('filament.admin.logo'))
            ->brandLogoHeight('1.5rem')
            ->font('Inter', provider: LocalFontProvider::class, url: asset('css/fonts.css'))
            ->theme(asset('css/filament/admin/theme.css'))
            ->darkMode(true)
            ->defaultThemeMode(ThemeMode::Dark)
            ->sidebarCollapsibleOnDesktop()
            ->colors([
                'primary' => Color::hex('#e8a33d'),
                'danger' => Color::hex('#c9736f'),
                'success' => Color::hex('#7fae87'),
                'warning' => Color::hex('#e8a33d'),
                'info' => Color::Slate,
                'gray' => Color::Slate,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->authenticatedRoutes(function (): void {
                // El QR de cobro no está en la carpeta pública: solo lo ve quien inició sesión
                Route::get('qr-cobro/imagen', QrCobroController::class)->name('qr-cobro.imagen');
                // El comprobante de pago que envió el cliente por WhatsApp
                Route::get('domicilios/{paquete}/comprobante', ComprobanteController::class)
                    ->whereNumber('paquete')
                    ->name('domicilio.comprobante');
            });
    }
}
