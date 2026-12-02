<?php

namespace App\Support;

use App\Filament\Pages\AyudarARegistrar;
use App\Filament\Pages\EntregaPaquete;
use App\Filament\Pages\MapaDomicilios;
use App\Filament\Pages\MiRuta;
use App\Filament\Resources\PackageResource;
use App\Services\CapturaEtiquetas;

/**
 * La barra de abajo que se ve en el celular: los accesos de todos los días, a un toque.
 * Cada rol ve lo suyo (App\Support\Permisos), y un acceso que la persona no puede abrir no se muestra:
 * - Administrador: Mi ruta, Mapa, Entregar, Paquetes y "Más", que abre el menú completo.
 * - Caja: Mapa (cobra y asigna), Entregar, Paquetes y "Más". No reparte.
 * - Repartidor: Mi ruta y Mi cuenta (para su contraseña). Entrega desde cada parada de Mi ruta.
 * - Mientras alguien registra con celulares en una PC (Registrar entre varios), quienes registran ven además «Ayudar»,
 *   antes de «Más», con cuántos registros esperan ayuda: con un toque entran a ayudar desde su celular.
 */
class BarraMovil
{
    /**
     * @return array<int, array{etiqueta: string, icono: string, icono_activo: string, url: ?string, activo: bool, insignia: ?string, aviso: ?string, menu: bool}>
     */
    public static function botones(): array
    {
        $usuario = auth()->user();

        if (! $usuario) {
            return [];
        }

        // Quien atiende la oficina tiene más pantallas que las de la barra: "Más" abre el menú
        $oficina = Permisos::puede(Permisos::REGISTRAR);

        $botones = [
            MiRuta::canAccess()
                ? self::boton('Mi ruta', 'truck', MiRuta::getUrl(), request()->routeIs(MiRuta::getRouteName()))
                : null,

            // El mapa es de quien cobra y asigna. Lleva el mismo número que en el menú: cobros que piden atención
            MapaDomicilios::canAccess()
                ? self::boton(
                    'Mapa',
                    'map-pin',
                    MapaDomicilios::getUrl(),
                    request()->routeIs(MapaDomicilios::getRouteName()),
                    MapaDomicilios::getNavigationBadge(),
                    MapaDomicilios::getNavigationBadgeTooltip(),
                )
                : null,

            // El repartidor entrega desde cada parada de Mi ruta: no necesita buscar paquetes
            $oficina && EntregaPaquete::canAccess()
                ? self::boton('Entregar', 'check-circle', EntregaPaquete::getUrl(), request()->routeIs(EntregaPaquete::getRouteName()))
                : null,

            PackageResource::canViewAny()
                ? self::boton('Paquetes', 'rectangle-stack', PackageResource::getUrl(), request()->routeIs(PackageResource::getRouteBaseName() . '.*'))
                : null,

            // Alguien registra con celulares en una PC: «Ayudar», con cuántos registros esperan ayuda
            $oficina && ($ayudar = CapturaEtiquetas::cuantosParaAyudar($usuario)) > 0
                ? self::boton(
                    'Ayudar',
                    'user-group',
                    AyudarARegistrar::getUrl(),
                    request()->routeIs(AyudarARegistrar::getRouteName()),
                    (string) $ayudar,
                    AyudarARegistrar::getNavigationBadgeTooltip(),
                )
                : null,

            $oficina
                // "Más" no lleva a ninguna página: abre el menú completo
                ? self::boton('Más', 'bars-3', null, false, menu: true)
                : self::boton('Mi cuenta', 'user-circle', filament()->getProfileUrl(), request()->routeIs('filament.admin.auth.profile')),
        ];

        return array_values(array_filter($botones));
    }

    /** $icono: el nombre en Heroicons, sin prefijo. Con el acceso activo se usa el relleno; si no, el de línea. */
    private static function boton(string $etiqueta, string $icono, ?string $url, bool $activo, ?string $insignia = null, ?string $aviso = null, bool $menu = false): array
    {
        return [
            'etiqueta' => $etiqueta,
            'icono' => 'heroicon-o-' . $icono,
            'icono_activo' => 'heroicon-s-' . $icono,
            'url' => $url,
            'activo' => $activo,
            'insignia' => $insignia,
            'aviso' => $aviso,
            'menu' => $menu,
        ];
    }
}
