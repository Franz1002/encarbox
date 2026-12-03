<?php

namespace App\Providers;

use App\Filament\Pages\MiRuta;
use App\Services\Avisos\AvisosCelular;
use App\Services\Avisos\AvisosImpresora;
use App\Services\Avisos\AvisosPanel;
use App\Services\SesionInactiva;
use App\Services\UbicacionEnVivo;
use App\Services\UsoMapas;
use App\Support\BarraMovil;
use App\Support\Exito;
use App\Support\Permisos;
use Filament\Support\Facades\FilamentView;
use Filament\View\PanelsRenderHook;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Js;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Hace que el sistema se use como una app en el celular (PWA):
 * - agrega al <head> del panel el manifiesto, el ícono y el service worker, para poder instalarlo;
 * - para quien ya inició sesión, la barra de abajo con los accesos de todos los días
 *   y el aviso para instalar la app;
 * - arranca la ubicación en vivo, que se comparte desde cualquier pantalla mientras hay
 *   paquetes en ruta (public/js/ubicacion-en-vivo.js y App\Services\UbicacionEnVivo);
 * - pone arriba de todas las pantallas el aviso de los mensajes de WhatsApp que no llegaron:
 *   avisos a destinatarios y comprobantes de remitentes (App\Livewire\AvisoComprobantes);
 * - a quienes cobran, les mantiene al día los avisos al celular (public/js/avisos-celular.js);
 * - y les arranca la campana en vivo (public/js/campana.js): lo nuevo flotando, con sonido;
 * - a administradores y caja, con la impresión en espera encendida, les pone arriba, al lado de la campana, el ícono de
 *   la impresora de la oficina (App\Services\Avisos\AvisosImpresora).
 */
class PwaServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_END,
            fn (): string => view('pwa.head')->render(),
        );

        // El mapa detallado (Mapbox), solo con la sesión iniciada y mientras esté en uso: public/js/mapa-encarbox.js
        // lo lee de window.EncarboxMapbox. Sin esto, el mapa es el propio de siempre.
        FilamentView::registerRenderHook(
            PanelsRenderHook::HEAD_END,
            fn (): string => filament()->auth()->check() && ($mapbox = UsoMapas::paraLaPagina())
                ? '<script>window.EncarboxMapbox = ' . Js::from($mapbox) . ';</script>'
                : '',
        );

        // Arriba del contenido, en todas las pantallas: los mensajes de WhatsApp que no llegaron.
        // Es trabajo de la oficina: al repartidor no le aparece (App\Support\Permisos)
        FilamentView::registerRenderHook(
            PanelsRenderHook::CONTENT_START,
            fn (): string => filament()->auth()->check() && Permisos::puede(Permisos::REGISTRAR)
                ? Blade::render("@livewire('aviso-comprobantes')")
                : '',
        );

        // Arriba, justo antes de la campana: el ícono de la impresora de la oficina, verde o rojo
        FilamentView::registerRenderHook(
            PanelsRenderHook::GLOBAL_SEARCH_AFTER,
            fn (): string => self::impresora(),
        );

        FilamentView::registerRenderHook(
            PanelsRenderHook::BODY_END,
            fn (): string => self::barra() . self::ubicacion() . self::sesion() . self::avisos() . self::campana() . self::exito(),
        );
    }

    /**
     * Arranca la ubicación en vivo con lo que hace falta: si la persona está en ruta (al armar la página),
     * a dónde mandarla y cada cuánto. Va en todas las pantallas: así se sigue compartiendo en Entregar
     * paquete, en Paquetes o en cualquier otra, no solo en Mi ruta.
     */
    private static function ubicacion(): string
    {
        if (! filament()->auth()->check()) {
            return '';
        }

        try {
            $config = UbicacionEnVivo::config() + [
                'enRuta' => UbicacionEnVivo::estaEnRuta((int) filament()->auth()->id()),
                'url' => route('filament.admin.ubicacion'),
                // El acceso de la barra de abajo que se marca mientras se comparte
                'miRuta' => MiRuta::canAccess() ? MiRuta::getUrl() : null,
            ];

            return '<script>window.EncarboxUbicacion && window.EncarboxUbicacion.iniciar(' . Js::from($config) . ');</script>';
        } catch (Throwable $e) {
            // Como la barra: si algo falla, queda anotado y el panel sigue funcionando sin ubicación en vivo
            report($e);

            return '';
        }
    }

    /**
     * El check verde que dejó la pantalla de antes al irse (App\Support\Exito): registrar vuelve a la lista, y entregar
     * desde el mapa vuelve al mapa. Lo dibuja public/js/efectos.js.
     */
    private static function exito(): string
    {
        if (! filament()->auth()->check() || ($texto = Exito::pendiente()) === null) {
            return '';
        }

        // efectos.js llega después (defer): lo deja anotado y el guion lo muestra al arrancar
        return '<script>window.EncarboxExitoPendiente = ' . Js::from($texto) . ';</script>';
    }

    /** Arranca el cierre de la sesión sin uso (public/js/sesion-inactiva.js), con los minutos y a dónde avisar. */
    private static function sesion(): string
    {
        if (! filament()->auth()->check()) {
            return '';
        }

        try {
            $config = [
                'minutos' => SesionInactiva::MINUTOS,
                'uso' => route('filament.admin.sesion.uso'),
                'inactiva' => route('filament.admin.sesion.inactiva'),
                'inicio' => SesionInactiva::urlInicio(),
            ];

            return '<script>window.EncarboxSesion && window.EncarboxSesion.iniciar(' . Js::from($config) . ');</script>';
        } catch (Throwable $e) {
            // Sin esto la sesión se cierra igual, desde el servidor (CerrarSesionInactiva)
            report($e);

            return '';
        }
    }

    /**
     * Los avisos al celular (public/js/avisos-celular.js): con la clave del sistema y a dónde avisar, para activarlos en
     * "Mi cuenta" y mantenerlos al día solos. Solo para quienes cobran: al repartidor no le llegan.
     */
    private static function avisos(): string
    {
        if (! filament()->auth()->check() || ! AvisosCelular::puedeRecibir()) {
            return '';
        }

        try {
            return '<script>window.EncarboxAvisos && window.EncarboxAvisos.iniciar(' . Js::from(AvisosCelular::paraLaPagina()) . ');</script>';
        } catch (Throwable $e) {
            // Sin esto los avisos siguen llegando a los equipos que ya los tienen; solo no se ponen al día
            report($e);

            return '';
        }
    }

    /**
     * La campana en vivo (public/js/campana.js): pregunta cada 20 segundos qué hay de nuevo, lo muestra flotando, con
     * sonido, y pone al día el número. Antes, al armar la página, se apaga lo que alguien ya atendió: así la campana
     * (que Filament dibuja después) abre con el número justo. Solo para quienes cobran (App\Services\Avisos\AvisosPanel).
     */
    private static function campana(): string
    {
        if (! filament()->auth()->check() || ! AvisosPanel::puedeVer()) {
            return '';
        }

        try {
            AvisosImpresora::revisar();
            AvisosPanel::apagarResueltos();

            return '<script>window.EncarboxCampana && window.EncarboxCampana.iniciar(' . Js::from([
                'url' => route('filament.admin.avisos.campana'),
                'cada' => 20,
            ]) . ');</script>';
        } catch (Throwable $e) {
            // Sin esto la campana sigue: Filament la pregunta sola cada minuto
            report($e);

            return '';
        }
    }

    /** El ícono de la impresora de la oficina, arriba (resources/views/filament/impresora/icono.blade.php). */
    private static function impresora(): string
    {
        if (! filament()->auth()->check() || ! AvisosImpresora::puedeVer()) {
            return '';
        }

        try {
            return view('filament.impresora.icono', [
                'icono' => AvisosImpresora::paraElIcono(),
                'url' => AvisosImpresora::url(),
            ])->render();
        } catch (Throwable $e) {
            // Sin el ícono, la página "Impresora" sigue en el menú
            report($e);

            return '';
        }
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
