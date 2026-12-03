<?php

namespace App\Support;

use App\Models\Package;
use App\Models\WhatsappBaja;

/**
 * La dirección del último domicilio de un cliente (3 de diciembre, a pedido de Franz): si ya se le llevó un paquete,
 * al tocar «Quiero domicilio» en otro se le ofrece «Sí, ahí mismo» u «Otra dirección», y no tiene que volver a mandar
 * su ubicación y su referencia.
 *
 * Vale el último domicilio de los últimos 6 meses (MESES) con la ubicación y la referencia que mandó el cliente. Si el
 * personal corrigió la ubicación en el mapa, vale la corregida: es la buena.
 */
final class DireccionAnterior
{
    public const MESES = 6;

    /** Hasta cuántas letras de la referencia se le muestran al cliente en la pregunta. */
    private const LETRAS_REFERENCIA = 120;

    private const MARCA = 'Referencia del cliente: ';

    /**
     * La del último domicilio de quien recibe este paquete, sin contar este mismo.
     *
     * @return array{lat: float, lng: float, referencia: string, codigo: string}|null
     */
    public static function de(Package $paquete): ?array
    {
        $telefono = WhatsappBaja::normalizar((string) $paquete->destinatario_telefono);

        if ($telefono === '') {
            return null;
        }

        $anteriores = Package::query()
            ->whereIn('destinatario_telefono', ['+' . $telefono, $telefono])
            ->whereKeyNot($paquete->getKey())
            ->whereNotNull('domicilio_lat')
            ->whereNotNull('domicilio_lng')
            ->whereNotNull('domicilio_direccion')
            ->where('created_at', '>=', now()->subMonths(self::MESES))
            ->latest('id')
            ->limit(5)
            ->get(['id', 'codigo', 'domicilio_lat', 'domicilio_lng', 'domicilio_direccion']);

        foreach ($anteriores as $anterior) {
            $referencia = self::referencia((string) $anterior->domicilio_direccion);

            if ($referencia !== null) {
                return [
                    'lat' => (float) $anterior->domicilio_lat,
                    'lng' => (float) $anterior->domicilio_lng,
                    'referencia' => $referencia,
                    'codigo' => (string) $anterior->codigo,
                ];
            }
        }

        return null;
    }

    /** La referencia que escribió el cliente (la última, si la mandó más de una vez), sin la marca de adelante. */
    public static function referencia(string $direccion): ?string
    {
        $referencia = null;

        foreach (preg_split('/\R/u', $direccion) ?: [] as $renglon) {
            if (str_starts_with(trim($renglon), self::MARCA)) {
                $referencia = trim(mb_substr(trim($renglon), mb_strlen(self::MARCA)));
            }
        }

        return $referencia === null || $referencia === '' ? null : $referencia;
    }

    /** La referencia corta, para la pregunta al cliente. */
    public static function corta(string $referencia): string
    {
        $referencia = trim((string) preg_replace('/\s+/u', ' ', $referencia));

        return mb_strlen($referencia) > self::LETRAS_REFERENCIA
            ? rtrim(mb_substr($referencia, 0, self::LETRAS_REFERENCIA - 1)) . '…'
            : $referencia;
    }
}
