<?php

namespace App\Services\WhatsApp;

use App\Models\Package;
use App\Services\PagoRemitente;

/**
 * Las plantillas nuevas del aviso al destinatario (28 de noviembre, a pedido de Franz): el horario nuevo, el domicilio
 * primero (en el texto y en los botones) y dos variables que llena el sistema, {{almacenaje}} y {{horario}}, para no
 * tener que crear otra plantilla cuando cambie el horario o cuando el almacenaje lo pagó el remitente. Las crea en Meta
 * el comando whatsapp:crear-plantillas, con la clave del hosting, sin mostrarla. Hasta que Meta las apruebe y el
 * sistema pase a usarlas, siguen saliendo las de antes (config('encarbox.whatsapp_plantillas')).
 *
 * Sus nombres empiezan con «aviso_paquete_», como las de antes: así Costos y Conversaciones las reconocen.
 */
final class PlantillasNuevas
{
    public const AVISO_PDF = 'aviso_paquete_pdf_v2';

    public const AVISO_TEXTO = 'aviso_paquete_texto_v2';

    public const IDIOMA = 'es';

    /** En este orden: el domicilio primero. El sistema manda cada botón con su acción, por su lugar. */
    public const BOTONES = ['Quiero domicilio', 'Recoger en oficina', 'No deseo avisos'];

    /** La acción de cada botón, en el mismo orden (ProcesadorWebhook::responderBoton). */
    public const ACCIONES = ['DOMICILIO', 'OFICINA', 'BAJA'];

    public const PIE = 'Encarbox · Consultas: WhatsApp 62208746';

    public const CUERPO = "Hola, {{nombre_destinatario}}. {{nombre_remitente}} le envió un paquete y ya lo tenemos en Encarbox.\n\n"
        . "Número de paquete: {{numero_paquete}}\n"
        . "Almacenaje: {{almacenaje}}.\n\n"
        . "🛵 ¿Prefiere no venir? Se lo llevamos a su casa. Toque «Quiero domicilio» y mándenos su ubicación: le diremos cuánto cuesta antes de confirmar.\n\n"
        . 'Si prefiere recogerlo, lo esperamos en Calle Colombia #235, entre Baptista y España, {{horario}}. Solo diga su número de paquete y su celular.';

    /** Los ejemplos de cada variable, que Meta pide para revisarla. */
    public const EJEMPLOS = [
        'nombre_destinatario' => 'María Fernández',
        'nombre_remitente' => 'Tienda Sol',
        'numero_paquete' => 'ENB-K3A7UV',
        'almacenaje' => 'Bs 3 por semana, se paga al recogerlo',
        'horario' => 'de lunes a viernes de 9:00 a 19:00, los sábados de 9:00 a 17:00 y los domingos de 9:00 a 14:00',
    ];

    public const ENCABEZADO_TEXTO = 'Tiene un paquete en Encarbox';

    /**
     * Cómo se le piden a Meta (POST /{waba}/message_templates), con las variables por nombre. $ejemploPdf: lo que
     * devuelve la subida del PDF de ejemplo, para el encabezado de la que lleva el ticket.
     *
     * @return array<string, array<string, mixed>> nombre => lo que se manda
     */
    public static function definiciones(?string $ejemploPdf): array
    {
        $cuerpo = [
            'type' => 'BODY',
            'text' => self::CUERPO,
            'example' => [
                'body_text_named_params' => collect(self::EJEMPLOS)
                    ->map(fn (string $ejemplo, string $nombre): array => ['param_name' => $nombre, 'example' => $ejemplo])
                    ->values()
                    ->all(),
            ],
        ];

        $resto = [
            $cuerpo,
            ['type' => 'FOOTER', 'text' => self::PIE],
            ['type' => 'BUTTONS', 'buttons' => array_map(fn (string $texto): array => ['type' => 'QUICK_REPLY', 'text' => $texto], self::BOTONES)],
        ];

        $base = ['language' => self::IDIOMA, 'category' => 'UTILITY', 'parameter_format' => 'NAMED'];

        return [
            self::AVISO_PDF => $base + [
                'name' => self::AVISO_PDF,
                'components' => [
                    ['type' => 'HEADER', 'format' => 'DOCUMENT', 'example' => ['header_handle' => [(string) $ejemploPdf]]],
                    ...$resto,
                ],
            ],
            self::AVISO_TEXTO => $base + [
                'name' => self::AVISO_TEXTO,
                'components' => [
                    ['type' => 'HEADER', 'format' => 'TEXT', 'text' => self::ENCABEZADO_TEXTO],
                    ...$resto,
                ],
            ],
        ];
    }

    /** ¿Es una de estas? Llevan otras variables y otro orden de botones que las de antes. */
    public static function esNueva(?string $plantilla): bool
    {
        return in_array($plantilla, [self::AVISO_PDF, self::AVISO_TEXTO], true);
    }

    /**
     * Lo que va en «Almacenaje: …». Si lo pagó el remitente al dejarlo (App\Services\PagoRemitente), se le dice; si no,
     * cuánto es por semana: «Bs 3 por semana, se paga al recogerlo».
     */
    public static function almacenaje(Package $paquete): string
    {
        if (PagoRemitente::pagado($paquete)) {
            return 'ya lo pagó quien se lo envió, por ' . (int) config('encarbox.periodo_dias') . ' días';
        }

        $tarifa = (float) ($paquete->costo_almacenaje ?? config('encarbox.costo_por_defecto'));

        if ($tarifa <= 0) {
            return 'sin costo';
        }

        $monto = fmod($tarifa, 1.0) == 0.0 ? (string) (int) $tarifa : number_format($tarifa, 2, '.', '');

        return 'Bs ' . $monto . ' por semana, se paga al recogerlo';
    }

    /** El texto como lo verá el cliente con los ejemplos, para revisarlo antes de crearla. */
    public static function textoDeEjemplo(): string
    {
        return (string) preg_replace_callback('/\{\{(\w+)\}\}/', fn (array $v): string => self::EJEMPLOS[$v[1]] ?? $v[0], self::CUERPO);
    }
}
