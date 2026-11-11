<?php

namespace App\Support;

use App\Models\Package;

/**
 * Estados del domicilio tal como se ven en el mapa.
 * El orden de la lista es el orden en que aparecen: primero lo que está en curso.
 */
class EstadoDomicilio
{
    /** clave => [etiqueta, color, hueco]. Hueco: solo contorno, falta algo del cliente. */
    public const ESTADOS = [
        'en_ruta' => ['En ruta', '#7c3aed', false],
        'programado' => ['Por entregar', '#2563eb', false],
        'solicitado' => ['Por cobrar', '#d97706', false],
        'esperando_pago' => ['Esperando pago', '#d97706', true],
        'no_estaba' => ['No estaba', '#dc2626', false],
        'entregado' => ['Entregado', '#059669', false],
        'vencido' => ['Pago vencido', '#6b7280', true],
    ];

    /** Ya está pagado y va en la ruta del repartidor. */
    public const EN_RUTA = ['en_ruta', 'programado'];

    /**
     * Lo entregado manda. El domicilio se paga antes de la entrega: uno cargado a mano
     * (sin estado) o con un estado desconocido todavía está "Por cobrar".
     */
    public static function de(Package $paquete): string
    {
        if ($paquete->estado === 'entregado') {
            return 'entregado';
        }

        $estado = (string) $paquete->domicilio_estado;

        return array_key_exists($estado, self::ESTADOS) ? $estado : 'solicitado';
    }

    public static function orden(string $estado): int
    {
        $posicion = array_search($estado, array_keys(self::ESTADOS), true);

        return $posicion === false ? 99 : $posicion;
    }

    /** Para el mapa: [['clave' => 'en_ruta', 'etiqueta' => 'En ruta', 'color' => '#7c3aed', 'hueco' => false], ...] */
    public static function paraMapa(): array
    {
        return collect(self::ESTADOS)
            ->map(fn (array $e, string $clave) => [
                'clave' => $clave,
                'etiqueta' => $e[0],
                'color' => $e[1],
                'hueco' => $e[2],
            ])
            ->values()
            ->all();
    }
}