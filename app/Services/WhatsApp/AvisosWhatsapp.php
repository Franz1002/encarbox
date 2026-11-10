<?php

namespace App\Services\WhatsApp;

use App\Models\Package;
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

        $cuerpo = [
            'type' => 'body',
            'parameters' => [
                $this->texto('nombre_destinatario', $paquete->destinatario_nombre),
                $this->texto('nombre_remitente', $paquete->remitente_nombre),
                $this->texto('numero_paquete', $paquete->codigo),
                $this->texto('tarifa', $this->monto($paquete->costo_almacenaje ?? config('encarbox.costo_por_defecto'))),
            ],
        ];

        $botones = $this->botones($paquete);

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
                [$encabezado, $cuerpo, ...$botones],
                $paquete->id,
            );
        } catch (Throwable $e) {
            Log::warning("WhatsApp: el aviso con PDF falló para {$paquete->codigo}: {$e->getMessage()}");
        }

        return $this->api->enviarPlantilla(
            $telefono,
            $plantillas['aviso_solo_texto'],
            $plantillas['idioma'],
            [$cuerpo, ...$botones],
            $paquete->id,
        );
    }

    /** Cada botón lleva la acción y el ID del paquete, así sabemos a qué paquete responde el cliente. */
    private function botones(Package $paquete): array
    {
        return collect(self::BOTONES)->map(fn(string $accion, int $i) => [
            'type' => 'button',
            'sub_type' => 'quick_reply',
            'index' => (string) $i,
            'parameters' => [['type' => 'payload', 'payload' => "{$accion}:{$paquete->id}"]],
        ])->all();
    }

    /** Meta rechaza variables vacías o con saltos de línea. */
    private function texto(string $nombre, mixed $valor): array
    {
        $limpio = trim(preg_replace('/\s+/u', ' ', (string) $valor));

        return [
            'type' => 'text',
            'parameter_name' => $nombre,
            'text' => $limpio !== '' ? mb_substr($limpio, 0, 60) : '-',
        ];
    }

    /** 3.00 → "3"   3.50 → "3.50" */
    private function monto(mixed $valor): string
    {
        $numero = (float) $valor;

        return fmod($numero, 1.0) == 0.0 ? (string) (int) $numero : number_format($numero, 2, '.', '');
    }
}