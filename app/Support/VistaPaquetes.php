<?php

namespace App\Support;

use App\Models\Package;
use Filament\Support\Colors\Color;
use Illuminate\Database\Eloquent\Builder;

/**
 * Las secciones de la lista de paquetes: son los submenús de "Paquetes" en el panel.
 *
 * Un paquete está en una sola sección, así los números del menú no se pisan: lo que ya está
 * "En ruta" no se cuenta otra vez en "A domicilio". Los abandonados solo se ven en "Todos"; los devueltos al remitente,
 * también en "Entregados".
 */
class VistaPaquetes
{
    public const TODOS = 'todos';

    public const OFICINA = 'oficina';

    public const DOMICILIO = 'domicilio';

    public const EN_RUTA = 'en_ruta';

    public const ENTREGADOS = 'entregados';

    /**
     * clave => etiqueta (menú), título (página), ayuda (debajo del título), ícono, ruta (dirección web)
     * y lo que se dice cuando la sección está vacía. El orden es el del menú.
     */
    public const VISTAS = [
        self::TODOS => [
            'etiqueta' => 'Todos',
            'titulo' => 'Paquetes',
            'ayuda' => null,
            'icono' => 'heroicon-o-rectangle-stack',
            'ruta' => '/',
            'vacio' => ['No hay paquetes', 'Cuando registres un paquete, aparece aquí.'],
        ],
        self::OFICINA => [
            'etiqueta' => 'Retiro en oficina',
            'titulo' => 'Paquetes para retirar en oficina',
            'ayuda' => 'Están guardados y esperan a que el destinatario venga a retirarlos.',
            'icono' => 'heroicon-o-building-storefront',
            'ruta' => '/retiro-en-oficina',
            'vacio' => ['Nada por retirar', 'No hay paquetes esperando retiro en la oficina.'],
        ],
        self::DOMICILIO => [
            'etiqueta' => 'A domicilio',
            'titulo' => 'Paquetes a domicilio',
            'ayuda' => 'Pidieron entrega a domicilio y todavía no salieron de la oficina.',
            'icono' => 'heroicon-o-home',
            'ruta' => '/a-domicilio',
            'vacio' => ['Ningún domicilio pendiente', 'Los paquetes que pidan entrega a domicilio aparecen aquí.'],
        ],
        self::EN_RUTA => [
            'etiqueta' => 'En ruta',
            'titulo' => 'Paquetes en ruta',
            'ayuda' => 'Salieron con el repartidor y todavía no se entregaron.',
            'icono' => 'heroicon-o-truck',
            'ruta' => '/en-ruta',
            'vacio' => ['Ningún paquete en ruta', 'Cuando un repartidor salga a ruta, sus paquetes aparecen aquí.'],
        ],
        self::ENTREGADOS => [
            'etiqueta' => 'Entregados',
            'titulo' => 'Paquetes entregados',
            'ayuda' => 'Ya se entregaron, en la oficina o a domicilio, o se devolvieron al remitente.',
            'icono' => 'heroicon-o-check-circle',
            'ruta' => '/entregados',
            'vacio' => ['Todavía no hay entregas', 'Los paquetes entregados aparecen aquí.'],
        ],
    ];

    /** Un dato de una sección; si la clave no existe, el de "Todos". */
    public static function dato(string $vista, string $dato): mixed
    {
        return (self::VISTAS[$vista] ?? self::VISTAS[self::TODOS])[$dato] ?? null;
    }

    /** Deja en la consulta solo los paquetes de esa sección. */
    public static function filtrar(Builder $consulta, string $vista): Builder
    {
        return match ($vista) {
            self::OFICINA => $consulta
                ->where('estado', 'pendiente')
                ->where('domicilio', false),

            // Un domicilio cargado a mano no tiene estado todavía (null): también va aquí
            self::DOMICILIO => $consulta
                ->where('estado', 'pendiente')
                ->where('domicilio', true)
                ->where(fn (Builder $q) => $q->whereNull('domicilio_estado')->orWhere('domicilio_estado', '!=', 'en_ruta')),

            self::EN_RUTA => $consulta
                ->where('estado', 'pendiente')
                ->where('domicilio', true)
                ->where('domicilio_estado', 'en_ruta'),

            // Con los devueltos al remitente (App\Services\DevolucionRemitente) y los enviados a otro lugar
            // (App\Services\EnvioAOtroLugar), que llevan su marca
            self::ENTREGADOS => $consulta->whereIn('estado', ['entregado', 'devuelto', 'enviado']),

            default => $consulta,
        };
    }

    /**
     * Cuántos paquetes pendientes hay en cada sección, para los números del menú.
     * Se cuentan todos en una sola consulta.
     *
     * @return array<string, int>
     */
    public static function cantidades(): array
    {
        $fila = Package::query()
            ->where('estado', 'pendiente')
            ->selectRaw('count(*) as pendientes')
            ->selectRaw('sum(case when domicilio = 0 then 1 else 0 end) as oficina')
            ->selectRaw("sum(case when domicilio = 1 and domicilio_estado = 'en_ruta' then 1 else 0 end) as en_ruta")
            ->toBase()
            ->first();

        $oficina = (int) ($fila->oficina ?? 0);
        $enRuta = (int) ($fila->en_ruta ?? 0);

        return [
            self::OFICINA => $oficina,
            self::DOMICILIO => max(0, (int) ($fila->pendientes ?? 0) - $oficina - $enRuta),
            self::EN_RUTA => $enRuta,
        ];
    }

    /**
     * Cómo se muestra el estado de un paquete en la lista: [etiqueta, color, ícono].
     * Un domicilio pendiente lleva el mismo nombre y el mismo color que en el Mapa de domicilios.
     *
     * @return array{0: string, 1: string|array<int, string>, 2: ?string}
     */
    public static function estado(Package $paquete): array
    {
        if ($paquete->estado === 'entregado') {
            return ['Entregado', 'success', null];
        }

        if ($paquete->estado === 'abandonado') {
            return ['Abandonado', 'danger', null];
        }

        if ($paquete->estado === 'devuelto') {
            return ['Devuelto', 'gray', 'heroicon-m-arrow-uturn-left'];
        }

        if (\App\Services\EnvioAOtroLugar::enviado($paquete)) {
            return [\App\Services\EnvioAOtroLugar::etiqueta($paquete), 'gray', 'heroicon-m-paper-airplane'];
        }

        // Viaja entre oficinas (App\Services\Traslados): no es el «En ruta» del repartidor
        if ($paquete->enCamino()) {
            return [\App\Services\Traslados::enCaminoA($paquete), 'info', 'heroicon-m-arrows-right-left'];
        }

        if (! $paquete->domicilio) {
            return ['Pendiente', 'warning', null];
        }

        $clave = EstadoDomicilio::enMapa($paquete);

        $color = match ($clave) {
            'en_ruta' => Color::Violet,
            'programado' => Color::Blue,
            // El 600 es el tono del texto en el tema claro: un punto más oscuro para que se lea.
            // Va con array_replace y no con [...]: los tonos tienen claves numéricas (50, 100… 950) y
            // "..." las cambia por 0, 1, 2…, con lo que la tabla no encuentra el tono y la página falla.
            EstadoDomicilio::POR_CONFIRMAR => array_replace(Color::Cyan, [600 => '14, 116, 144']),
            'no_estaba' => 'danger',
            'vencido' => 'gray',
            default => 'warning',
        };

        return [EstadoDomicilio::ESTADOS[$clave][0], $color, 'heroicon-m-home'];
    }

    /**
     * El día de la entrega a domicilio ("13 de noviembre"), que va debajo del estado.
     * Solo cuando la entrega ya está pagada y tiene día; antes la fecha es tentativa y confunde.
     */
    public static function entrega(Package $paquete): ?string
    {
        if ($paquete->estado !== 'pendiente' || ! $paquete->domicilio || $paquete->domicilio_fecha === null) {
            return null;
        }

        return in_array(EstadoDomicilio::de($paquete), EstadoDomicilio::EN_RUTA, true)
            ? Domicilio::fechaLegible($paquete->domicilio_fecha)
            : null;
    }
}
