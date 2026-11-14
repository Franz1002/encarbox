<?php

namespace App\Support;

use App\Models\Package;

/**
 * Dónde se entregó un domicilio: la ubicación del celular de quien lo entregó, tomada al tocar
 * "Confirmar entrega" (Entregar paquete, con lugarDeEntrega de public/js/ubicacion-en-vivo.js).
 * Se compara con la ubicación del cliente para ver que el paquete se dejó donde vive.
 *
 * Las columnas (entrega_lat, entrega_lng, entrega_exactitud) no están en $fillable: se guardan
 * con forceFill() en EntregaPaquete::confirmarEntrega().
 */
class LugarDeEntrega
{
    /** A más de esta distancia de la ubicación del cliente, la entrega se marca para revisarla. */
    public const METROS_LEJOS = 250;

    /**
     * null si no hay lugar guardado: entregas en la oficina, confirmadas desde una computadora,
     * anteriores al 14 de noviembre de 2026 o sin ubicación del celular.
     *
     * @return array{lat: float, lng: float, exactitud: ?int, metros: ?int, lejos: bool, texto: string, frase: string, mapa: string}|null
     */
    public static function de(Package $paquete): ?array
    {
        if ($paquete->estado !== 'entregado' || ! $paquete->domicilio || $paquete->entrega_lat === null || $paquete->entrega_lng === null) {
            return null;
        }

        $lat = (float) $paquete->entrega_lat;
        $lng = (float) $paquete->entrega_lng;
        $metros = $paquete->domicilio_lat !== null && $paquete->domicilio_lng !== null
            ? (int) round(Ruta::km([$lat, $lng], [(float) $paquete->domicilio_lat, (float) $paquete->domicilio_lng]) * 1000)
            : null;

        return [
            'lat' => $lat,
            'lng' => $lng,
            'exactitud' => $paquete->entrega_exactitud !== null ? (int) $paquete->entrega_exactitud : null,
            'metros' => $metros,
            'lejos' => $metros !== null && $metros > self::METROS_LEJOS,
            // Para una etiqueta ("Dónde se entregó: A 25 m…") y para una oración ("Se entregó a 25 m…")
            'texto' => $metros === null
                ? 'Se guardó dónde se entregó'
                : 'A ' . self::distancia($metros) . ' de la ubicación del cliente',
            'frase' => $metros === null
                ? 'Se guardó dónde se entregó'
                : 'Se entregó a ' . self::distancia($metros) . ' de la ubicación del cliente',
            // Para verlo en Google Maps
            'mapa' => 'https://www.google.com/maps/search/?api=1&query=' . $lat . ',' . $lng,
        ];
    }

    /** "35 m" o "1,2 km". */
    public static function distancia(int $metros): string
    {
        return $metros < 1000 ? $metros . ' m' : number_format($metros / 1000, 1, ',', '.') . ' km';
    }
}
