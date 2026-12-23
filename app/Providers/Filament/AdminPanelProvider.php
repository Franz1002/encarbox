<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Auth\IniciarSesion;
use App\Filament\Pages\Auth\MiCuenta;
use App\Http\Controllers\AvisosController;
use App\Http\Controllers\CampanaController;
use App\Http\Controllers\CapturaEtiquetasController;
use App\Http\Controllers\CompraSeguraController;
use App\Http\Controllers\DemoTicketController;
use App\Http\Controllers\ComprobanteController;
use App\Http\Controllers\ComprobanteRemitenteController;
use App\Http\Controllers\EtiquetasCasillerosController;
use App\Http\Controllers\EtiquetasVendedoresController;
use App\Http\Controllers\IncidenciaFotoController;
use App\Http\Controllers\LogoVendedorController;
use App\Http\Controllers\WhatsappArchivoController;
use App\Http\Controllers\ListaEntregasController;
use App\Http\Controllers\ListaEntregasExcelController;
use App\Http\Controllers\QrCobroController;
use App\Http\Controllers\SesionController;
use App\Http\Controllers\CargaMapaController;
use App\Http\Controllers\UbicacionController;
use App\Http\Middleware\CerrarSesionInactiva;
use App\Services\Avisos\AvisosPanel;
use App\Services\EstadoRespaldo;
use App\Support\Demo;
use App\Support\Permisos;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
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
            // Con el bloqueo por contraseñas equivocadas: 5 intentos, 5 minutos (App\Services\BloqueoCuentas)
            ->login(IniciarSesion::class)
            // "Mi cuenta": cada persona cambia su contraseña. Va dentro del panel (con su menú), no en una página suelta
            ->profile(MiCuenta::class, isSimple: false)
            ->brandName('EncarBox')
            ->brandLogo(fn() => view('filament.admin.logo'))
            ->brandLogoHeight('2rem')
            // El ícono de la pestaña: el de la app, como en el sitio. ?v= cambia si cambia el archivo
            ->favicon(asset('img/pwa/icono-192.png') . '?v=' . (@filemtime(public_path('img/pwa/icono-192.png')) ?: 1))
            ->font('Inter', provider: LocalFontProvider::class, url: asset('css/fonts.css'))
            ->theme(asset('css/filament/admin/theme.css'))
            ->darkMode(true)
            ->defaultThemeMode(ThemeMode::Dark)
            ->sidebarCollapsibleOnDesktop()
            // La campana de arriba, con los avisos de quienes cobran (App\Services\Avisos\AvisosPanel). La pone al día
            // public/js/campana.js, cada 20 segundos; Filament la pregunta además cada minuto, por si el guion fallara
            ->databaseNotifications(fn (): bool => AvisosPanel::puedeVer())
            ->databaseNotificationsPolling('60s')
            // El buscador de arriba: paquetes, clientes y vendedores (3 de diciembre). Lo ven quienes ven Paquetes
            // (PackageResource es buscable: sin eso Filament no lo muestra); el repartidor, no. Ctrl+K lo abre
            ->globalSearch(\App\Filament\Busqueda\BusquedaGeneral::class)
            ->globalSearchKeyBindings(['mod+k'])
            ->globalSearchDebounce('400ms')
            ->colors([
                'primary' => self::escala('#e8a33d', ['162, 94, 7', '131, 73, 7', '102, 56, 10', '80, 44, 12', '44, 23, 7']),
                'danger' => self::escala('#c9736f', ['171, 60, 54', '142, 46, 41', '112, 39, 35', '91, 35, 32', '50, 18, 17']),
                'success' => self::escala('#7fae87', ['52, 111, 66', '41, 91, 55', '34, 73, 45', '29, 58, 37', '14, 32, 20']),
                'warning' => self::escala('#e8a33d', ['162, 94, 7', '131, 73, 7', '102, 56, 10', '80, 44, 12', '44, 23, 7']),
                'info' => Color::Slate,
                // Gris neutro, el mismo de los fondos propios del panel. Con el azulado de antes,
                // las tablas y los campos quedaban de otro color que el resto.
                'gray' => Color::Zinc,
            ])
            // El menú (21 de diciembre, lo aprobó Franz): arriba, sin grupo, lo de todos los días (Inicio, Entregar
            // paquete, Paquetes, Mapa de domicilios, Vendedores); después WhatsApp, Caja y Reportes; y abajo, cerrados al
            // abrir, Configuración (lo que se arma una vez: casilleros, impresora, zonas, QR, sucursales, usuarios…) y
            // Seguridad. Filament recuerda en cada navegador si un grupo se dejó abierto
            ->navigationGroups([
                NavigationGroup::make('WhatsApp'),
                NavigationGroup::make('Caja'),
                NavigationGroup::make('Reportes'),
                NavigationGroup::make('Configuración')->collapsed(),
                NavigationGroup::make('Seguridad')->collapsed(),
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
            // La sesión se cierra a las 2 horas y 2 minutos sin uso si la página no lo hizo a las 2 horas (App\Services\SesionInactiva).
            // Persistente: también en los pedidos de Livewire, que de otro modo la mantendrían viva
            ->authMiddleware([CerrarSesionInactiva::class], isPersistent: true)
            // Cada oficina ve solo sus paquetes (V4, parte 4b: App\Services\Sucursales::filtro). Persistente: también en
            // los pedidos de Livewire, que son los que buscan, entregan y cobran
            ->middleware([\App\Http\Middleware\PanelPorSucursal::class], isPersistent: true)
            // Arriba, al lado del buscador: el selector de sucursal del administrador general, o el nombre de la sucursal
            // de los demás. Solo con más de una sucursal activa
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn (): string => \App\Services\Sucursales::hayVarias()
                    ? view('filament.sucursal-selector', [
                        'general' => Permisos::esAdminGeneral(),
                        'activas' => \App\Services\Sucursales::activas(),
                        'elegida' => \App\Services\Sucursales::filtro(),
                        'suya' => auth()->user()?->sucursal?->nombre,
                    ])->render()
                    : '',
            )
            // Si el respaldo de cada noche falla o deja de correr, el superusuario lo ve arriba de todas las pantallas
            ->renderHook(
                PanelsRenderHook::CONTENT_START,
                fn (): string => Permisos::esSuperusuario() && ($aviso = EstadoRespaldo::aviso())
                    ? view('filament.aviso-respaldo', ['aviso' => $aviso])->render()
                    : '',
            )
            // La demo (App\Support\Demo): la franja de arriba, los botones para entrar por rol y lo que muestra en la
            // pantalla en vez de abrir WhatsApp o llamar (public/js/demo.js). Fuera de la demo no agrega nada
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => Demo::activo() ? view('demo.head')->render() : '',
            )
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn (): string => Demo::activo() ? view('demo.franja')->render() : '',
            )
            // Registrar paquetes: los colores de cada paquete, la barra fija de abajo, "agregar rápido" y que no se pierda
            // lo escrito mientras el servidor responde (también en Editar, que corrige las mayúsculas igual)
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): string => view('filament.paquetes.registro-head')->render(),
                scopes: [
                    \App\Filament\Resources\PackageResource\Pages\CreatePackage::class,
                    \App\Filament\Resources\PackageResource\Pages\EditPackage::class,
                    // Recojo grande: las sugerencias de vendedores al anotar quién los trae
                    \App\Filament\Pages\RecojoGrande::class,
                ],
            )
            ->renderHook(
                PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE,
                fn (): string => Demo::activo() ? view('demo.entrar')->render() : '',
                scopes: IniciarSesion::class,
            )
            ->authenticatedRoutes(function (): void {
                // La demo: el ticket que habría salido en la térmica, como en el papel
                Route::get('demo/tickets/{ticket}', DemoTicketController::class)
                    ->where('ticket', '[a-z0-9]{16}')
                    ->name('demo.ticket');
                // El QR de cobro no está en la carpeta pública: solo lo ve quien inició sesión
                Route::get('qr-cobro/imagen', QrCobroController::class)->name('qr-cobro.imagen');
                // El comprobante de pago que envió el cliente por WhatsApp
                Route::get('domicilios/{paquete}/comprobante', ComprobanteController::class)
                    ->whereNumber('paquete')
                    ->name('domicilio.comprobante');
                // El comprobante del remitente: el PDF de un recibo, con los datos de sus destinatarios
                Route::get('paquetes/{paquete}/comprobante-remitente', ComprobanteRemitenteController::class)
                    ->whereNumber('paquete')
                    ->name('paquete.comprobante-remitente');
                // La lista de entregas de un día, para imprimir y hacer firmar a quien recibe
                Route::get('domicilios/lista-entregas', ListaEntregasController::class)
                    ->name('domicilios.lista-entregas');
                Route::get('domicilios/lista-entregas/excel', ListaEntregasExcelController::class)
                    ->name('domicilios.lista-entregas-excel');
                // Las fotos de una incidencia (un paquete dañado, abierto…): fuera de la carpeta pública
                Route::get('incidencias/{incidencia}/fotos/{foto}', IncidenciaFotoController::class)
                    ->whereNumber(['incidencia', 'foto'])
                    ->name('incidencia.foto');
                // Las fotos, audios y documentos de Conversaciones (App\Services\WhatsApp\ArchivosWhatsapp)
                Route::get('whatsapp/archivos/{mensaje}', WhatsappArchivoController::class)
                    ->whereNumber('mensaje')
                    ->name('whatsapp.archivo');
                // Las etiquetas de los casilleros, para pegarlas en el mueble (App\Filament\Pages\Casilleros)
                Route::get('casilleros/etiquetas', EtiquetasCasillerosController::class)->name('casilleros.etiquetas');
                // Las etiquetas en blanco para regalarles a los vendedores (App\Filament\Pages\EtiquetasVendedores)
                Route::get('vendedores/etiquetas/pdf', EtiquetasVendedoresController::class)->name('vendedores.etiquetas');
                // La hoja de recojo en blanco, para hacer firmar cuántos paquetes se recogen
                Route::get('vendedores/hoja-recojo/pdf', \App\Http\Controllers\HojaRecojoController::class)->name('vendedores.hoja-recojo');
                // El logo de un vendedor en la lista de Vendedores (App\Services\LogoVendedor)
                Route::get('vendedores/{vendedor}/logo', [LogoVendedorController::class, 'panel'])
                    ->whereNumber('vendedor')
                    ->name('vendedor.logo');
                // La imagen «Compra segura con Encarbox» para los estados de WhatsApp (App\Services\CompraSegura): la de
                // un vendedor, con su nombre y su logo, o la de Encarbox, sin vendedor
                Route::get('vendedores/compra-segura/{vendedor?}', CompraSeguraController::class)
                    ->whereNumber('vendedor')
                    ->middleware('throttle:30,1,compra-segura')
                    ->name('vendedores.compra-segura');
                // La foto del recibo de un gasto o un retiro de caja (App\Services\SalidasCaja): fuera de la carpeta pública
                Route::get('caja/salidas/{movimiento}/recibo', \App\Http\Controllers\SalidaComprobanteController::class)
                    ->whereNumber('movimiento')
                    ->name('caja.salida.recibo');
                // El selector de sucursal del administrador general (V4, parte 4b)
                Route::post('sucursal/vista', \App\Http\Controllers\SucursalVistaController::class)
                    ->middleware('throttle:30,1,sucursal-vista')
                    ->name('sucursal.vista');
                // La ubicación del celular de quien está en ruta, desde cualquier pantalla de la app
                Route::post('ubicacion', UbicacionController::class)->name('ubicacion');
                // Cada vez que el mapa de Mapbox se abre en una pantalla, para contar las cargas del mes
                Route::post('mapa/carga', CargaMapaController::class)->name('mapa.carga');
                // El uso del sistema (tocar, escribir) y el cierre de la sesión a las 2 horas sin uso
                Route::post('sesion/uso', [SesionController::class, 'uso'])->name('sesion.uso');
                Route::post('sesion/inactiva', [SesionController::class, 'inactiva'])->name('sesion.inactiva');
                // Los avisos al celular de quienes cobran (App\Services\Avisos\AvisosCelular): activarlos en este equipo,
                // quitarlos y mandar uno de prueba. Se piden solos, como la ubicación: no cuentan como uso de la sesión.
                // Cada límite lleva su nombre (el tercer número): sin él, todos los de una persona cuentan juntos, y la
                // campana, que pregunta sola, gastaría los de "Enviar un aviso de prueba"
                Route::middleware('throttle:30,1,avisos')->group(function (): void {
                    Route::post('avisos/guardar', [AvisosController::class, 'guardar'])->name('avisos.guardar');
                    Route::post('avisos/quitar', [AvisosController::class, 'quitar'])->name('avisos.quitar');
                });
                // Cada prueba sale por internet hasta el servicio de avisos: pocas por minuto
                Route::post('avisos/probar', [AvisosController::class, 'probar'])->middleware('throttle:10,1,avisos-probar')->name('avisos.probar');
                // La campana (App\Services\Avisos\AvisosPanel): lo nuevo, para mostrarlo flotando, y el número al día. La pide
                // cada página abierta, sola: como la ubicación, no cuenta como uso de la sesión
                // Registrar paquete: las sugerencias del remitente al escribir su nombre (vendedores anotados)
                Route::get('registro/remitentes', \App\Http\Controllers\RemitentesController::class)
                    ->middleware('throttle:120,1,remitentes')->name('registro.remitentes');
                // Y las del destinatario: los clientes de ese remitente, y los de los demás
                Route::get('registro/destinatarios', \App\Http\Controllers\DestinatariosController::class)
                    ->middleware('throttle:120,1,destinatarios')->name('registro.destinatarios');
                Route::get('avisos/campana', CampanaController::class)->middleware('throttle:60,1,campana')->name('avisos.campana');
                // El precio del domicilio al enviar un paquete a domicilio a mano (App\Services\DomicilioAMano)
                Route::post('enviar-domicilio/cotizar', \App\Http\Controllers\CotizarDomicilioPanelController::class)
                    ->middleware('throttle:60,1,enviar-domicilio-cotizar')->name('enviar-domicilio.cotizar');
                // Registrar con la cámara del celular (App\Services\CapturaEtiquetas): la página de la cámara que abre el QR, las
                // fotos que manda (cada una se lee: pocas por minuto), «Deshacer», lo que pregunta la PC cada 2 segundos (solo,
                // como la campana: no cuenta como uso de la sesión) y la foto de cada etiqueta, al lado de su paquete
                Route::get('registro/camara/foto/{captura}', [CapturaEtiquetasController::class, 'foto'])
                    ->whereNumber('captura')->middleware('throttle:600,1,captura-foto')->name('registro.camara.foto');
                Route::get('registro/camara/{token}', [CapturaEtiquetasController::class, 'celular'])
                    ->where('token', '[A-Za-z0-9]{20,64}')->name('registro.camara');
                Route::post('registro/camara/{token}', [CapturaEtiquetasController::class, 'subir'])
                    ->where('token', '[A-Za-z0-9]{20,64}')->middleware('throttle:40,1,captura-fotos')->name('registro.camara.subir');
                Route::post('registro/camara/{token}/deshacer/{captura}', [CapturaEtiquetasController::class, 'deshacer'])
                    ->where('token', '[A-Za-z0-9]{20,64}')->whereNumber('captura')->middleware('throttle:60,1,captura-deshacer')
                    ->name('registro.camara.deshacer');
                Route::get('registro/camara/{token}/pc', [CapturaEtiquetasController::class, 'pc'])
                    ->where('token', '[A-Za-z0-9]{20,64}')->middleware('throttle:120,1,captura-pc')->name('registro.camara.pc');
                // Registrar entre varios: lo escrito a mano en el celular («Escribir»: rápido, uno detrás de otro) y lo que
                // pregunta cada celular cada 5 segundos (cómo va el recibo; tampoco cuenta como uso de la sesión)
                Route::post('registro/camara/{token}/escribir', [CapturaEtiquetasController::class, 'escribir'])
                    ->where('token', '[A-Za-z0-9]{20,64}')->middleware('throttle:90,1,captura-escribir')->name('registro.camara.escribir');
                Route::get('registro/camara/{token}/estado', [CapturaEtiquetasController::class, 'estado'])
                    ->where('token', '[A-Za-z0-9]{20,64}')->middleware('throttle:60,1,captura-estado')->name('registro.camara.estado');
            });
    }

    /**
     * La escala de un color del panel. Los tonos claros (50 a 500) salen solos del color base.
     * Los oscuros (600, 700, 800, 900 y 950) van a mano: el tema claro los usa para textos,
     * etiquetas y enlaces, y los automáticos quedaban tan pálidos que no se leían sobre blanco.
     *
     * @param  array<int, string>  $oscuros  cinco colores "r, g, b", del 600 al 950
     * @return array<int, string>
     */
    private static function escala(string $base, array $oscuros): array
    {
        return array_replace(Color::hex($base), array_combine([600, 700, 800, 900, 950], $oscuros));
    }
}
