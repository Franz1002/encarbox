<?php

namespace App\Support;

/**
 * Los enlaces de los mensajes que el sistema le responde al cliente por WhatsApp (4 de diciembre, a pedido de Franz: en
 * el celular del cliente se veían como texto y no se podían tocar). En vez de escribir la dirección:
 *
 * - el seguimiento del paquete va en un botón debajo del mensaje («Ver mi paquete»), y la frase dice «con el botón de
 *   abajo» (CloudApi::enviarBotonEnlace);
 * - la oficina va como un pin de mapa de WhatsApp, que se toca y abre Google Maps (CloudApi::enviarUbicacion).
 *
 * Los textos se siguen escribiendo con la dirección completa (Respuestas, CobroDomicilio, DevolucionDomicilio): así
 * sirven igual cuando el personal los manda a mano por wa.me, desde su WhatsApp, donde los enlaces sí se tocan. Esta
 * clase los parte recién al enviarlos.
 */
final class EnlacesWhatsapp
{
    /** WhatsApp deja hasta 20 letras en el botón. */
    private const LARGO_BOTON = 20;

    /**
     * El texto listo para mandar, el botón (si llevaba el seguimiento) y si va el pin de la oficina.
     *
     * @return array{texto: string, boton: ?array{texto: string, url: string}, oficina: bool}
     */
    public static function partir(string $texto): array
    {
        $oficina = false;
        $mapa = (string) config('encarbox.sitio.mapa_url');

        // «Ver en el mapa: https://…»: el renglón se va, y la oficina llega como pin debajo
        if ($mapa !== '' && str_contains($texto, $mapa)) {
            $texto = preg_replace('/^Ver en el mapa: ' . preg_quote($mapa, '/') . '\R?/mu', '', $texto) ?? $texto;
            $oficina = true;
        }

        $boton = null;

        // «… aquí: https://encarbox.org/seguimiento/ENB-…»: el último del mensaje va en el botón
        if (preg_match_all('#(?<frase>[^\n.?!]*)\saquí:\s(?<url>https?://\S+/seguimiento/[A-Za-z0-9-]+)#u', $texto, $hallados, PREG_SET_ORDER)) {
            $ultimo = end($hallados);
            $boton = ['texto' => self::textoDelBoton($ultimo['frase']), 'url' => $ultimo['url']];

            $texto = str_replace(' aquí: ' . $ultimo['url'], ' con el botón de abajo.', $texto);
        }

        return ['texto' => trim($texto), 'boton' => $boton, 'oficina' => $oficina];
    }

    /** Lo que dice el botón, según lo que se le invita a hacer. */
    private static function textoDelBoton(string $frase): string
    {
        $frase = mb_strtolower($frase);

        $texto = match (true) {
            str_contains($frase, 'cuéntenos') => 'Calificar la entrega',
            str_contains($frase, 'por dónde va') => 'Ver por dónde va',
            default => 'Ver mi paquete',
        };

        return mb_substr($texto, 0, self::LARGO_BOTON);
    }
}
