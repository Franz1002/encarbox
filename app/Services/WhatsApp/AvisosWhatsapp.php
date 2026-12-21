<?php

namespace App\Services\WhatsApp;

use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Services\AvisoDestinatario;
use App\Services\ComprobanteRemitente;
use App\Services\PaquetesSinRecoger;
use App\Services\PedidosTienda;
use App\Services\Sucursales;
use App\Services\TicketImagen;
use App\Support\TiempoLimite;
use Dompdf\Exception as ErrorDePdf;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class AvisosWhatsapp
{
    /** Orden igual al de los botones en la plantilla. */
    private const BOTONES = ['OFICINA', 'DOMICILIO', 'BAJA'];

    public function __construct(private CloudApi $api)
    {
    }

    /**
     * Avisa al destinatario que tiene un paquete.
     * Usa la plantilla con el PDF del ticket; si el PDF falla, envía la de solo texto.
     */
    public function avisarDestinatario(Package $paquete, ?string $telefono = null): array
    {
        $telefono ??= $paquete->destinatario_telefono;

        if (!$telefono) {
            throw new RuntimeException("El paquete {$paquete->codigo} no tiene celular del destinatario.");
        }

        $plantillas = config('encarbox.whatsapp_plantillas');

        // Desde el 30 de noviembre salen las plantillas nuevas (App\Services\WhatsApp\PlantillasNuevas), con el horario y
        // el almacenaje como variables y el domicilio primero. Cada plantilla lleva sus variables y sus botones: si en el
        // .env del hosting quedara el nombre de una de antes, sale con lo que esa espera
        $cuerpo = fn (string $plantilla): array => ['type' => 'body', 'parameters' => $this->variables($paquete, $plantilla)];
        $botones = fn (string $plantilla): array => $this->botones($paquete, PlantillasNuevas::esNueva($plantilla) ? PlantillasNuevas::ACCIONES : self::BOTONES);

        // Un pedido de la tienda a domicilio (9 de diciembre): el cliente ya lo pidió al comprar, así que su aviso le pide
        // la ubicación de una vez, cuando Meta aprobó su plantilla. Si algo falla, sale el aviso de siempre
        // Desde el 21 de diciembre, primero la de cada sucursal (con la dirección de la del paquete), si Meta la aprobó
        $domicilio = PedidosTienda::aDomicilio($paquete) !== null
            ? $this->primeraAprobada([$plantillas['aviso_domicilio_sucursal'] ?? null, $plantillas['aviso_domicilio'] ?? null])
            : null;

        if ($domicilio !== null) {
            try {
                return $this->api->enviarPlantilla(
                    $telefono,
                    $domicilio,
                    $plantillas['idioma'],
                    [$cuerpo($domicilio), ...$botones($domicilio)],
                    $paquete->id,
                );
            } catch (Throwable $e) {
                Log::warning("WhatsApp: el aviso del domicilio de la tienda falló para {$paquete->codigo}: {$e->getMessage()}");
            }
        }

        // El ticket como imagen, que se ve en el chat sin abrir nada (4 de diciembre), cuando Meta aprobó su plantilla.
        // Si algo falla, sigue con la del PDF
        $conImagen = $this->primeraAprobada([$plantillas['aviso_imagen_sucursal'] ?? null, $plantillas['aviso_con_imagen'] ?? null]);

        if ($conImagen !== null) {
            try {
                $mediaId = $this->api->subirImagen(TicketImagen::png($paquete), TicketImagen::nombreArchivo($paquete), 'image/png');

                return $this->api->enviarPlantilla(
                    $telefono,
                    $conImagen,
                    $plantillas['idioma'],
                    [['type' => 'header', 'parameters' => [['type' => 'image', 'image' => ['id' => $mediaId]]]], $cuerpo($conImagen), ...$botones($conImagen)],
                    $paquete->id,
                );
            } catch (Throwable $e) {
                Log::warning("WhatsApp: el aviso con la imagen falló para {$paquete->codigo}: {$e->getMessage()}");
            }
        }

        // La de solo texto de cada sucursal (21 de diciembre), cuando Meta la aprobó: si la imagen falla, sale esta y ya no
        // la del PDF, que la gente casi no abría (Franz eligió imagen, texto y tienda)
        $textoSucursal = $this->primeraAprobada([$plantillas['aviso_texto_sucursal'] ?? null]);

        if ($textoSucursal !== null) {
            return $this->api->enviarPlantilla(
                $telefono,
                $textoSucursal,
                $plantillas['idioma'],
                [$cuerpo($textoSucursal), ...$botones($textoSucursal)],
                $paquete->id,
            );
        }

        try {
            $archivo = "Encarbox-{$paquete->codigo}.pdf";
            $mediaId = $this->api->subirDocumento($paquete->generarTicketPdf()->output(), $archivo);

            $encabezado = [
                'type' => 'header',
                'parameters' => [
                    [
                        'type' => 'document',
                        'document' => ['id' => $mediaId, 'filename' => $archivo],
                    ]
                ],
            ];

            return $this->api->enviarPlantilla(
                $telefono,
                $plantillas['aviso_con_pdf'],
                $plantillas['idioma'],
                [$encabezado, $cuerpo($plantillas['aviso_con_pdf']), ...$botones($plantillas['aviso_con_pdf'])],
                $paquete->id,
            );
        } catch (Throwable $e) {
            Log::warning("WhatsApp: el aviso con PDF falló para {$paquete->codigo}: {$e->getMessage()}");
        }

        return $this->api->enviarPlantilla(
            $telefono,
            $plantillas['aviso_solo_texto'],
            $plantillas['idioma'],
            [$cuerpo($plantillas['aviso_solo_texto']), ...$botones($plantillas['aviso_solo_texto'])],
            $paquete->id,
        );
    }

    /**
     * El aviso al destinatario, para un botón del panel: no lanza errores.
     * Si no se envió, "motivo" dice por qué, con palabras para el personal.
     *
     * @return array{enviado: bool, motivo: ?string}
     */
    public function enviarAviso(Package $paquete): array
    {
        $motivo = match (true) {
            !config('encarbox.whatsapp_api_enabled') => 'El envío por WhatsApp está apagado en el sistema.',
            blank($paquete->destinatario_telefono) => 'El paquete no tiene el celular del destinatario.',
            WhatsappBaja::estaDeBaja($paquete->destinatario_telefono) => 'El destinatario pidió no recibir mensajes por este WhatsApp.',
            default => null,
        };

        if ($motivo) {
            return ['enviado' => false, 'motivo' => $motivo];
        }

        // Desde aquí, si no llega (también si Meta lo rechaza más tarde), el panel lo avisa
        AvisoDestinatario::pedir($paquete);

        // Son dos llamadas a WhatsApp (subir el PDF y enviar el mensaje): se les da tiempo
        TiempoLimite::alMenos(90);

        try {
            $this->avisarDestinatario($paquete);
        } catch (Throwable $e) {
            Log::warning("WhatsApp: no se pudo enviar el aviso del paquete {$paquete->codigo}: {$e->getMessage()}");

            return ['enviado' => false, 'motivo' => self::motivoDe($e)];
        }

        return ['enviado' => true, 'motivo' => null];
    }

    /**
     * Envía al remitente el comprobante de su recibo: un solo mensaje con el PDF que lista todos
     * sus paquetes (destinatario, celular y código de cada uno). Sirve cualquier paquete del recibo.
     *
     * Sin el PDF el mensaje no dice nada, así que aquí no hay plantilla de solo texto:
     * si el PDF no sube, el envío falla.
     */
    public function comprobanteAlRemitente(Package $paquete, ?string $telefono = null): array
    {
        $paquetes = ComprobanteRemitente::paquetes($paquete);
        $primero = $paquetes->first();
        $numero = ComprobanteRemitente::numero($primero);

        $telefono ??= $primero->remitente_telefono;

        if (!$telefono) {
            throw new RuntimeException("El recibo {$numero} no tiene celular del remitente.");
        }

        $plantillas = config('encarbox.whatsapp_plantillas');

        $archivo = ComprobanteRemitente::nombreArchivo($primero);
        $mediaId = $this->api->subirDocumento(ComprobanteRemitente::pdf($paquetes)->output(), $archivo);

        $encabezado = [
            'type' => 'header',
            'parameters' => [
                [
                    'type' => 'document',
                    'document' => ['id' => $mediaId, 'filename' => $archivo],
                ]
            ],
        ];

        $cuerpo = [
            'type' => 'body',
            'parameters' => [
                $this->texto('nombre_remitente', $primero->remitente_nombre),
                $this->texto('cantidad_paquetes', ComprobanteRemitente::cantidad($paquetes->count())),
                $this->texto('numero_recibo', $numero),
            ],
        ];

        // El mensaje queda anotado en el primer paquete del recibo
        return $this->api->enviarPlantilla(
            $telefono,
            $plantillas['comprobante_remitente'],
            $plantillas['idioma'],
            [$encabezado, $cuerpo],
            $primero->id,
        );
    }

    /**
     * Lo mismo, para un botón del panel: no lanza errores.
     * Si no se envió, "motivo" dice por qué, con palabras para el personal.
     *
     * @return array{enviado: bool, motivo: ?string}
     */
    public function enviarComprobante(Package $paquete): array
    {
        $motivo = match (true) {
            !config('encarbox.whatsapp_api_enabled') => 'El envío por WhatsApp está apagado en el sistema.',
            blank($paquete->remitente_telefono) => 'El recibo no tiene el celular del remitente.',
            WhatsappBaja::estaDeBaja($paquete->remitente_telefono) => 'El remitente pidió no recibir mensajes por este WhatsApp.',
            default => null,
        };

        if ($motivo) {
            return ['enviado' => false, 'motivo' => $motivo];
        }

        // Desde aquí, si no llega (también si Meta lo rechaza más tarde), el panel lo avisa
        ComprobanteRemitente::pedir($paquete);

        // Son dos llamadas a WhatsApp (subir el PDF y enviar el mensaje): se les da tiempo
        TiempoLimite::alMenos(90);

        try {
            $this->comprobanteAlRemitente($paquete);
        } catch (Throwable $e) {
            // El detalle técnico queda en el registro del sistema; en pantalla va un motivo que se entienda
            Log::warning('WhatsApp: no se pudo enviar el comprobante del recibo '
                . ComprobanteRemitente::numero($paquete) . ": {$e->getMessage()}");

            return ['enviado' => false, 'motivo' => self::motivoDe($e)];
        }

        return ['enviado' => true, 'motivo' => null];
    }

    /** Lo que se le dice al personal cuando un mensaje no sale. Nunca muestra el error tal cual. */
    private static function motivoDe(Throwable $e): string
    {
        $detalle = mb_strtolower($e->getMessage());

        return match (true) {
            $e instanceof ConnectionException => 'No se pudo conectar con WhatsApp. Revisa el internet.',
            $e instanceof ErrorDePdf => 'No se pudo armar el PDF.',
            str_contains($detalle, 'access token') => 'WhatsApp rechazó la clave de acceso del sistema (el token venció o está mal puesto).',
            str_contains($detalle, 'faltan whatsapp_') => 'Falta configurar la API de WhatsApp en el sistema.',
            // Errores 1320xx de Meta: la plantilla no existe, no está aprobada o sus variables no coinciden
            str_contains($detalle, '#1320') => 'Meta no aceptó la plantilla del mensaje. Revisa que esté activa y con las mismas variables.',
            str_contains($detalle, '#131030') => 'Con el número de prueba de Meta solo se puede escribir a los celulares de su lista.',
            default => 'WhatsApp no aceptó el mensaje.',
        };
    }

    /**
     * Las variables del aviso. Las plantillas nuevas llevan además el almacenaje en palabras y el horario de ahora
     * (PlantillasNuevas::almacenaje y PaquetesSinRecoger::horario); las de antes, la tarifa.
     */
    private function variables(Package $paquete, string $plantilla): array
    {
        $variables = [
            $this->texto('nombre_destinatario', $paquete->destinatario_nombre),
            $this->texto('nombre_remitente', $paquete->remitente_nombre),
            $this->texto('numero_paquete', $paquete->codigo),
        ];

        if (PlantillasNuevas::esNueva($plantilla)) {
            // La del domicilio de la tienda no lleva el almacenaje: el cobro dice cuánto es todo junto
            if (PlantillasNuevas::llevaAlmacenaje($plantilla)) {
                $variables[] = $this->texto('almacenaje', PlantillasNuevas::almacenaje($paquete), 120);
            }

            // El horario, la dirección y el celular de consultas son los de la sucursal del paquete (21 de diciembre)
            return Sucursales::conDatosDe($paquete->sucursal_id, function () use ($variables, $plantilla): array {
                $variables[] = $this->texto('horario', PaquetesSinRecoger::horario(), 200);

                if (PlantillasNuevas::deSucursal($plantilla)) {
                    $variables[] = $this->texto('direccion', config('encarbox.sitio.direccion'), 160);
                    $variables[] = $this->texto('consultas', Sucursales::celularConsultas(), 30);
                }

                return $variables;
            });
        }

        $variables[] = $this->texto('tarifa', $this->monto($paquete->costo_almacenaje ?? config('encarbox.costo_por_defecto')));

        return $variables;
    }

    /**
     * Cada botón lleva la acción y el ID del paquete, así sabemos a qué paquete responde el cliente. $acciones va en el
     * orden de los botones de la plantilla: en las nuevas, el domicilio primero.
     */
    private function botones(Package $paquete, array $acciones = self::BOTONES): array
    {
        return collect($acciones)->map(fn(string $accion, int $i) => [
            'type' => 'button',
            'sub_type' => 'quick_reply',
            'index' => (string) $i,
            'parameters' => [['type' => 'payload', 'payload' => "{$accion}:{$paquete->id}"]],
        ])->all();
    }

    /**
     * La primera de $nombres que Meta ya aprobó (PlantillasNuevas::aprobada), o null. Así una plantilla nueva se usa
     * sola cuando la aprueban, y hasta entonces sigue la de antes.
     *
     * @param  array<int, ?string>  $nombres
     */
    private function primeraAprobada(array $nombres): ?string
    {
        foreach ($nombres as $nombre) {
            if (filled($nombre) && PlantillasNuevas::aprobada((string) $nombre)) {
                return (string) $nombre;
            }
        }

        return null;
    }

    /** Meta rechaza variables vacías o con saltos de línea. Los nombres van cortos; el horario, entero. */
    private function texto(string $nombre, mixed $valor, int $largo = 60): array
    {
        $limpio = trim(preg_replace('/\s+/u', ' ', (string) $valor));

        return [
            'type' => 'text',
            'parameter_name' => $nombre,
            'text' => $limpio !== '' ? mb_substr($limpio, 0, $largo) : '-',
        ];
    }

    /** 3.00 → "3"   3.50 → "3.50" */
    private function monto(mixed $valor): string
    {
        $numero = (float) $valor;

        return fmod($numero, 1.0) == 0.0 ? (string) (int) $numero : number_format($numero, 2, '.', '');
    }
}