<?php

namespace App\Services\WhatsApp;

use App\Models\Package;
use App\Services\PagoRemitente;
use App\Support\Demo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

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

    /**
     * La del ticket como imagen (4 de diciembre, a pedido de Franz: el PDF «parece muy oculto y la gente no lo ve»):
     * el mismo texto y los mismos botones, con la imagen de App\Services\TicketImagen arriba. El sistema la usa sola
     * cuando Meta la aprueba (imagenAprobada); hasta entonces sale la del PDF.
     */
    public const AVISO_IMAGEN = 'aviso_paquete_imagen_v3';

    /**
     * La de un pedido de la tienda en línea a domicilio (9 de diciembre, lo eligió Franz): el cliente ya pidió que se lo
     * lleven al comprar, así que no se le pregunta si prefiere no venir. Pide la ubicación de una vez: el primer botón
     * hace lo mismo que «Quiero domicilio» (WhatsApp no deja pedirla sin que el cliente toque algo antes). Sin imagen y
     * sin el almacenaje: el cobro dice cuánto es todo junto. El sistema la usa sola cuando Meta la aprueba (aprobada);
     * hasta entonces sale el aviso de siempre.
     */
    public const AVISO_DOMICILIO = 'aviso_paquete_domicilio_v1';

    /**
     * Las de cada sucursal (5a, 21 de diciembre, a pedido de Franz, para Quillacollo): la dirección, el horario y el
     * celular de consultas como variables ({{direccion}}, {{horario}} y {{consultas}}), que el sistema llena con los de
     * la sucursal del paquete (Sucursales::conDatosDe). Una sola plantilla para todas: las plantillas son de la cuenta de
     * Meta, no del número, así que el número de Quillacollo usa las mismas. El texto del domicilio, como Yango: ve en el
     * mapa cuánto cuesta llevárselo a donde esté (Franz: «no solo casa»). El pie ya no lleva el número (Meta no deja
     * variables en el pie): va al final del texto. Imagen, texto y tienda (sin una del PDF): si la imagen falla, sale la
     * de texto. Se usan solas cuando Meta las aprueba (aprobada); hasta entonces, las de arriba.
     */
    public const AVISO_IMAGEN_SUCURSAL = 'aviso_paquete_imagen_v4';

    public const AVISO_TEXTO_SUCURSAL = 'aviso_paquete_texto_v3';

    public const AVISO_DOMICILIO_SUCURSAL = 'aviso_paquete_domicilio_v2';

    /** Cada cuánto se le vuelve a preguntar a Meta si ya la aprobó (con la aprobada, menos seguido). */
    private const HORAS_SIN_APROBAR = 1;

    private const HORAS_APROBADA = 6;

    private const CLAVE_ESTADOS = 'whatsapp.plantillas.estados';

    public const IDIOMA = 'es';

    /** En este orden: el domicilio primero. El sistema manda cada botón con su acción, por su lugar. */
    public const BOTONES = ['Quiero domicilio', 'Recoger en oficina', 'No deseo avisos'];

    /** Los de la del domicilio de la tienda: las mismas acciones (ACCIONES), en el mismo orden. */
    public const BOTONES_DOMICILIO = ['Enviar mi ubicación', 'Prefiero recogerlo', 'No deseo avisos'];

    /** Los de la del domicilio de la tienda por sucursal: el primero abre el mapa con el precio, como «Quiero domicilio». */
    public const BOTONES_DOMICILIO_SUCURSAL = ['Ver el costo y pedir', 'Prefiero recogerlo', 'No deseo avisos'];

    /** La acción de cada botón, en el mismo orden (ProcesadorWebhook::responderBoton). */
    public const ACCIONES = ['DOMICILIO', 'OFICINA', 'BAJA'];

    public const PIE = 'Encarbox · Consultas: WhatsApp 62208746';

    /** El de las de cada sucursal: sin el número, que cambia por sucursal y va en el texto. */
    public const PIE_SUCURSAL = 'Encarbox · Custodia de encomiendas';

    public const CUERPO = "Hola, {{nombre_destinatario}}. {{nombre_remitente}} le envió un paquete y ya lo tenemos en Encarbox.\n\n"
        . "Número de paquete: {{numero_paquete}}\n"
        . "Almacenaje: {{almacenaje}}.\n\n"
        . "🛵 ¿Prefiere no venir? Se lo llevamos a su casa. Toque «Quiero domicilio» y mándenos su ubicación: le diremos cuánto cuesta antes de confirmar.\n\n"
        . 'Si prefiere recogerlo, lo esperamos en Calle Colombia #235, entre Baptista y España, {{horario}}. Solo diga su número de paquete y su celular.';

    /**
     * El texto de la plantilla con imagen (4 de diciembre): la imagen ya dice el número grande, que se lo llevamos y
     * trae el QR, así que el texto no repite «Se lo llevamos a su casa» y dice que puede mostrar el QR. Con un auto y no
     * una moto (lo pidió Franz). Las aprobadas (PDF y texto) siguen con CUERPO: lo que ya aprobó Meta no se toca.
     */
    public const CUERPO_IMAGEN = "Hola, {{nombre_destinatario}}. {{nombre_remitente}} le envió un paquete y ya lo tenemos en Encarbox.\n\n"
        . "Número de paquete: {{numero_paquete}}\n"
        . "Almacenaje: {{almacenaje}}.\n\n"
        . "🚗 ¿Prefiere no venir? Toque «Quiero domicilio» y mándenos su ubicación: le diremos cuánto cuesta antes de confirmar.\n\n"
        . 'Si prefiere recogerlo, lo esperamos en Calle Colombia #235, entre Baptista y España, {{horario}}. Muestre el QR de la imagen o diga su número de paquete y su celular.';

    /** El texto de la del domicilio de la tienda (AVISO_DOMICILIO): sin el almacenaje, que va en el cobro. */
    public const CUERPO_DOMICILIO = "Hola, {{nombre_destinatario}}. Su pedido de {{nombre_remitente}} ya está en Encarbox.\n\n"
        . "Número de paquete: {{numero_paquete}}\n\n"
        . "🚗 Para llevárselo a su casa, toque «Enviar mi ubicación». Le diremos cuánto cuesta la entrega antes de confirmar.\n\n"
        . 'Si prefiere recogerlo, lo esperamos en Calle Colombia #235, entre Baptista y España, {{horario}}. Solo diga su número de paquete y su celular.';

    public const ENCABEZADO_DOMICILIO = 'Su pedido está en Encarbox';

    /**
     * Los textos de las de cada sucursal. Ninguno termina con una variable (Meta rechaza una variable al principio o al
     * final del texto) ni dice «código» (mira "WhatsApp").
     */
    public const CUERPO_IMAGEN_SUCURSAL = "Hola, {{nombre_destinatario}}. {{nombre_remitente}} le envió un paquete y ya lo tenemos en Encarbox.\n\n"
        . "Número de paquete: {{numero_paquete}}\n"
        . "Almacenaje: {{almacenaje}}.\n\n"
        . "🚗 ¿Prefiere no venir? Se lo llevamos a donde esté: su casa, su trabajo u otro lugar. Toque «Quiero domicilio» y vea en el mapa cuánto cuesta antes de confirmar.\n\n"
        . "Si prefiere recogerlo, lo esperamos en {{direccion}}, {{horario}}. Muestre el QR de la imagen o diga su número de paquete y su celular.\n\n"
        . 'Para consultas, escríbanos al {{consultas}} por WhatsApp.';

    public const CUERPO_TEXTO_SUCURSAL = "Hola, {{nombre_destinatario}}. {{nombre_remitente}} le envió un paquete y ya lo tenemos en Encarbox.\n\n"
        . "Número de paquete: {{numero_paquete}}\n"
        . "Almacenaje: {{almacenaje}}.\n\n"
        . "🚗 ¿Prefiere no venir? Se lo llevamos a donde esté: su casa, su trabajo u otro lugar. Toque «Quiero domicilio» y vea en el mapa cuánto cuesta antes de confirmar.\n\n"
        . "Si prefiere recogerlo, lo esperamos en {{direccion}}, {{horario}}. Solo diga su número de paquete y su celular.\n\n"
        . 'Para consultas, escríbanos al {{consultas}} por WhatsApp.';

    public const CUERPO_DOMICILIO_SUCURSAL = "Hola, {{nombre_destinatario}}. Su pedido de {{nombre_remitente}} ya está en Encarbox.\n\n"
        . "Número de paquete: {{numero_paquete}}\n\n"
        . "🚗 Se lo llevamos a donde esté: su casa, su trabajo u otro lugar. Toque «Ver el costo y pedir» y vea en el mapa cuánto cuesta antes de confirmar.\n\n"
        . "Si prefiere recogerlo, lo esperamos en {{direccion}}, {{horario}}. Solo diga su número de paquete y su celular.\n\n"
        . 'Para consultas, escríbanos al {{consultas}} por WhatsApp.';

    /** Los ejemplos de cada variable, que Meta pide para revisarla. */
    public const EJEMPLOS = [
        'nombre_destinatario' => 'María Fernández',
        'nombre_remitente' => 'Tienda Sol',
        'numero_paquete' => 'ENB-K3A7UV',
        'almacenaje' => 'Bs 3 por semana, se paga al recogerlo',
        'horario' => 'de lunes a viernes de 9:00 a 19:00, los sábados de 9:00 a 17:00 y los domingos de 9:00 a 14:00',
        'direccion' => 'Calle Colombia #235, entre Baptista y España',
        'consultas' => '62208746',
    ];

    public const ENCABEZADO_TEXTO = 'Tiene un paquete en Encarbox';

    /**
     * Cómo se le piden a Meta (POST /{waba}/message_templates), con las variables por nombre. $ejemploPdf y
     * $ejemploImagen: lo que devuelve la subida del ticket de ejemplo, en PDF y en imagen, para su encabezado.
     *
     * @return array<string, array<string, mixed>> nombre => lo que se manda
     */
    public static function definiciones(?string $ejemploPdf, ?string $ejemploImagen = null): array
    {
        // Solo los ejemplos de las variables que lleva ese texto: Meta rechaza uno de más
        $cuerpo = fn (string $texto): array => [
            'type' => 'BODY',
            'text' => $texto,
            'example' => [
                'body_text_named_params' => collect(self::EJEMPLOS)
                    ->filter(fn (string $ejemplo, string $nombre): bool => str_contains($texto, '{{' . $nombre . '}}'))
                    ->map(fn (string $ejemplo, string $nombre): array => ['param_name' => $nombre, 'example' => $ejemplo])
                    ->values()
                    ->all(),
            ],
        ];

        $pieYBotones = [
            ['type' => 'FOOTER', 'text' => self::PIE],
            ['type' => 'BUTTONS', 'buttons' => array_map(fn (string $texto): array => ['type' => 'QUICK_REPLY', 'text' => $texto], self::BOTONES)],
        ];
        $resto = [$cuerpo(self::CUERPO), ...$pieYBotones];
        $pieYBotonesSucursal = [['type' => 'FOOTER', 'text' => self::PIE_SUCURSAL], $pieYBotones[1]];

        $base = ['language' => self::IDIOMA, 'category' => 'UTILITY', 'parameter_format' => 'NAMED'];

        return [
            self::AVISO_PDF => $base + [
                'name' => self::AVISO_PDF,
                'components' => [
                    ['type' => 'HEADER', 'format' => 'DOCUMENT', 'example' => ['header_handle' => [(string) $ejemploPdf]]],
                    ...$resto,
                ],
            ],
            self::AVISO_IMAGEN => $base + [
                'name' => self::AVISO_IMAGEN,
                'components' => [
                    ['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => [(string) $ejemploImagen]]],
                    $cuerpo(self::CUERPO_IMAGEN),
                    ...$pieYBotones,
                ],
            ],
            self::AVISO_TEXTO => $base + [
                'name' => self::AVISO_TEXTO,
                'components' => [
                    ['type' => 'HEADER', 'format' => 'TEXT', 'text' => self::ENCABEZADO_TEXTO],
                    ...$resto,
                ],
            ],
            self::AVISO_DOMICILIO => $base + [
                'name' => self::AVISO_DOMICILIO,
                'components' => [
                    ['type' => 'HEADER', 'format' => 'TEXT', 'text' => self::ENCABEZADO_DOMICILIO],
                    $cuerpo(self::CUERPO_DOMICILIO),
                    ['type' => 'FOOTER', 'text' => self::PIE],
                    ['type' => 'BUTTONS', 'buttons' => array_map(fn (string $texto): array => ['type' => 'QUICK_REPLY', 'text' => $texto], self::BOTONES_DOMICILIO)],
                ],
            ],
            // Las de cada sucursal (5a)
            self::AVISO_IMAGEN_SUCURSAL => $base + [
                'name' => self::AVISO_IMAGEN_SUCURSAL,
                'components' => [
                    ['type' => 'HEADER', 'format' => 'IMAGE', 'example' => ['header_handle' => [(string) $ejemploImagen]]],
                    $cuerpo(self::CUERPO_IMAGEN_SUCURSAL),
                    ...$pieYBotonesSucursal,
                ],
            ],
            self::AVISO_TEXTO_SUCURSAL => $base + [
                'name' => self::AVISO_TEXTO_SUCURSAL,
                'components' => [
                    ['type' => 'HEADER', 'format' => 'TEXT', 'text' => self::ENCABEZADO_TEXTO],
                    $cuerpo(self::CUERPO_TEXTO_SUCURSAL),
                    ...$pieYBotonesSucursal,
                ],
            ],
            self::AVISO_DOMICILIO_SUCURSAL => $base + [
                'name' => self::AVISO_DOMICILIO_SUCURSAL,
                'components' => [
                    ['type' => 'HEADER', 'format' => 'TEXT', 'text' => self::ENCABEZADO_DOMICILIO],
                    $cuerpo(self::CUERPO_DOMICILIO_SUCURSAL),
                    ['type' => 'FOOTER', 'text' => self::PIE_SUCURSAL],
                    ['type' => 'BUTTONS', 'buttons' => array_map(fn (string $texto): array => ['type' => 'QUICK_REPLY', 'text' => $texto], self::BOTONES_DOMICILIO_SUCURSAL)],
                ],
            ],
        ];
    }

    /** ¿Es una de estas? Llevan otras variables y otro orden de botones que las de antes. */
    public static function esNueva(?string $plantilla): bool
    {
        return in_array($plantilla, [self::AVISO_PDF, self::AVISO_TEXTO, self::AVISO_IMAGEN, self::AVISO_DOMICILIO, ...self::DE_SUCURSAL], true);
    }

    /** Las de cada sucursal (5a), que llevan además la dirección y el celular de consultas. */
    public const DE_SUCURSAL = [self::AVISO_IMAGEN_SUCURSAL, self::AVISO_TEXTO_SUCURSAL, self::AVISO_DOMICILIO_SUCURSAL];

    /** Las que crea whatsapp:crear-plantillas, en este orden. */
    public const TODAS = [self::AVISO_PDF, self::AVISO_TEXTO, self::AVISO_IMAGEN, self::AVISO_DOMICILIO, ...self::DE_SUCURSAL];

    public static function deSucursal(?string $plantilla): bool
    {
        return in_array($plantilla, self::DE_SUCURSAL, true);
    }

    /** ¿Lleva el almacenaje? Las del domicilio de la tienda no: el cobro dice cuánto es todo junto. */
    public static function llevaAlmacenaje(?string $plantilla): bool
    {
        return ! in_array($plantilla, [self::AVISO_DOMICILIO, self::AVISO_DOMICILIO_SUCURSAL], true);
    }

    /**
     * ¿Meta ya aprobó esta plantilla ($nombre, la de config: la de la imagen o la del domicilio de la tienda)? Se le
     * pregunta cada hora mientras no, y cada 6 horas ya aprobada. Si Meta no responde, no: sale el aviso de siempre. En
     * la demo, nunca.
     */
    public static function aprobada(?string $nombre): bool
    {
        if (blank($nombre) || Demo::activo() || blank(config('services.whatsapp.token')) || blank(config('services.whatsapp.waba_id'))) {
            return false;
        }

        $clave = 'whatsapp.plantilla.aprobada.' . $nombre;
        $guardado = Cache::get($clave);

        if (is_bool($guardado)) {
            return $guardado;
        }

        try {
            // Una sola pregunta a Meta para todas (desde el 21 de diciembre hay varias por aviso: la de la sucursal y la de
            // antes): lo que dijo se guarda una hora
            $estados = Cache::get(self::CLAVE_ESTADOS);

            if (! is_array($estados)) {
                $estados = collect(app(CloudApi::class)->plantillasDeMeta())
                    ->mapWithKeys(fn (array $p): array => [(string) ($p['name'] ?? '') => (string) ($p['status'] ?? '')])
                    ->all();
                Cache::put(self::CLAVE_ESTADOS, $estados, now()->addHours(self::HORAS_SIN_APROBAR));
            }

            $aprobada = ($estados[$nombre] ?? null) === 'APPROVED';
        } catch (Throwable $e) {
            Log::warning("WhatsApp: no se pudo preguntar si la plantilla {$nombre} está aprobada: " . mb_substr($e->getMessage(), 0, 160));
            Cache::put($clave, false, now()->addMinutes(10));

            return false;
        }

        Cache::put($clave, $aprobada, now()->addHours($aprobada ? self::HORAS_APROBADA : self::HORAS_SIN_APROBAR));

        return $aprobada;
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
    public static function textoDeEjemplo(?string $plantilla = null): string
    {
        $cuerpo = match ($plantilla) {
            self::AVISO_IMAGEN => self::CUERPO_IMAGEN,
            self::AVISO_DOMICILIO => self::CUERPO_DOMICILIO,
            self::AVISO_IMAGEN_SUCURSAL => self::CUERPO_IMAGEN_SUCURSAL,
            self::AVISO_TEXTO_SUCURSAL => self::CUERPO_TEXTO_SUCURSAL,
            self::AVISO_DOMICILIO_SUCURSAL => self::CUERPO_DOMICILIO_SUCURSAL,
            default => self::CUERPO,
        };

        return (string) preg_replace_callback('/\{\{(\w+)\}\}/', fn (array $v): string => self::EJEMPLOS[$v[1]] ?? $v[0], $cuerpo);
    }
}
