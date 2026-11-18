<?php

namespace App\Services\WhatsApp;

use App\Jobs\CalcularRutaCalle;
use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;
use App\Services\CobroDomicilio;
use App\Services\ComprobantePago;
use App\Services\RutaPorCalle;
use App\Services\SeguimientoPaquete;
use App\Support\Domicilio;
use App\Support\EstadoDomicilio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcesadorWebhook
{
    /** Los estados solo avanzan: un "leído" no vuelve a "entregado". */
    private const ORDEN = ['sent' => 1, 'delivered' => 2, 'read' => 3];

    /** Tipos de mensaje que reciben la respuesta automática (los botones se manejan aparte). */
    private const RESPONDER_A = ['text', 'image', 'audio', 'video', 'document', 'sticker'];

    public function __construct(private CloudApi $api)
    {
    }

    public function procesar(array $datos): void
    {
        foreach ($datos['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $cambio) {
                if (($cambio['field'] ?? null) !== 'messages') {
                    continue;
                }

                $valor = $cambio['value'] ?? [];

                foreach ($valor['messages'] ?? [] as $mensaje) {
                    $this->mensajeEntrante($mensaje);
                }

                foreach ($valor['statuses'] ?? [] as $estado) {
                    $this->actualizarEstado($estado);
                }
            }
        }
    }

    private function mensajeEntrante(array $m): void
    {
        if (empty($m['id'])) {
            return;
        }

        $tipo = $m['type'] ?? 'desconocido';

        $contenido = match ($tipo) {
            'text'        => $m['text']['body'] ?? null,
            'button'      => $m['button']['text'] ?? null,
            'interactive' => $m['interactive']['button_reply']['title']
                ?? $m['interactive']['list_reply']['title']
                ?? null,
            'location'    => isset($m['location'])
                ? $m['location']['latitude'] . ',' . $m['location']['longitude']
                : null,
            default       => null,
        };

        $registro = WhatsappMensaje::firstOrCreate(
            ['wamid' => $m['id']],
            [
                'direccion' => 'entrante',
                'telefono'  => $m['from'] ?? '',
                'user_id'   => $m['from_user_id'] ?? null,
                'tipo'      => $tipo,
                'contenido' => $contenido,
                'estado'    => 'recibido',
                'payload'   => $m,
            ],
        );

        // Meta a veces repite el mismo aviso: solo actuamos la primera vez
        if (! $registro->wasRecentlyCreated) {
            return;
        }

        try {
            if ($tipo === 'button') {
                $this->responderBoton($registro, (string) ($m['button']['payload'] ?? ''));

                return;
            }

            if ($tipo === 'location' && $this->recibirUbicacion($registro, $m['location'] ?? [])) {
                return;
            }

            if ($tipo === 'text' && $this->recibirReferencia($registro)) {
                return;
            }

            if (in_array($tipo, ['image', 'document'], true) && $this->recibirComprobante($registro, $m[$tipo] ?? [])) {
                return;
            }
        } catch (Throwable $e) {
            Log::warning("WhatsApp ({$tipo}): " . $e->getMessage());

            return;
        }

        if (in_array($tipo, self::RESPONDER_A, true)) {
            $this->responderAutomatico($registro->telefono);
        }
    }

    /** Botones de la plantilla. El payload es "ACCION:ID_DEL_PAQUETE". */
    private function responderBoton(WhatsappMensaje $registro, string $payload): void
    {
        [$accion, $id] = array_pad(explode(':', $payload, 2), 2, null);

        $telefono = $registro->telefono;
        $paquete = $id ? Package::find((int) $id) : null;

        // Solo aceptamos el paquete si es de quien responde
        if ($paquete && WhatsappBaja::normalizar($paquete->destinatario_telefono) !== $telefono) {
            $paquete = null;
        }

        if ($paquete) {
            $registro->update(['package_id' => $paquete->id]);
        }

        $codigo = $paquete?->codigo ? " {$paquete->codigo}" : '';
        $sitio = config('encarbox.sitio');

        match ($accion) {
            'OFICINA' => $this->api->enviarTexto(
                $telefono,
                "Perfecto. Puede retirar su paquete{$codigo} en nuestra oficina.\n\n"
                . "Dirección: {$sitio['direccion']}.\n"
                . "Horario: {$sitio['horario']}.\n"
                . "Ver en el mapa: {$sitio['mapa_url']}\n\n"
                . 'Presente su número de paquete y su número de celular. '
                // Como en Entregar paquete: si retira otra persona, se anotan su nombre y su carnet
                . 'Si lo recoge otra persona, debe presentar los mismos datos y además su carnet de identidad. '
                . 'El almacenaje se paga al retirar.'
                // El seguimiento en la web (App\Services\SeguimientoPaquete), si se sabe de qué paquete se trata
                . ($paquete ? "\n\nPuede ver su paquete aquí: " . SeguimientoPaquete::enlace($paquete) : ''),
                $paquete?->id,
            ),
            'DOMICILIO' => $this->pedirUbicacion($telefono, $paquete, $codigo),
            'BAJA' => $this->darDeBaja($telefono, $paquete),
            default => null,
        };
    }

    private function pedirUbicacion(string $telefono, ?Package $paquete, string $codigo): array
    {
        // Un domicilio que ya está cobrado, pagado o entregado no se empieza de nuevo
        if ($paquete && ($respuesta = $this->domicilioEnMarcha($paquete)) !== null) {
            return $this->api->enviarTexto($telefono, $respuesta, $paquete->id);
        }

        $paquete?->update(['domicilio_estado' => 'esperando_ubicacion']);

        return $this->api->enviarPedidoUbicacion(
            $telefono,
            "Con gusto se lo llevamos. Para coordinar la entrega de su paquete{$codigo}, "
            . 'toque el botón de abajo y comparta la ubicación donde desea recibirlo.',
            $paquete?->id,
        );
    }

    /**
     * Lo que se le responde al cliente que toca "Quiero domicilio" en un paquete cuyo domicilio
     * ya está en marcha. Null si todavía hay que pedirle la ubicación.
     */
    private function domicilioEnMarcha(Package $paquete): ?string
    {
        $codigo = $paquete->codigo;

        if ($paquete->estado === 'entregado') {
            return "Su paquete {$codigo} ya fue entregado.";
        }

        $estado = EstadoDomicilio::de($paquete);

        // Ya envió su comprobante: falta que lo revisemos
        if (in_array($estado, CobroDomicilio::SE_CONFIRMA, true) && ComprobantePago::tiene($paquete)) {
            return "Ya recibimos su comprobante del paquete {$codigo}. "
                . 'En cuanto verifiquemos el pago le confirmaremos la entrega por este medio.';
        }

        // El cobro venció o no lo encontramos en casa: ya tenemos su dirección,
        // así que vuelve a "Por cobrar" para que el personal le envíe un cobro nuevo.
        // Al cliente nunca se le dijo un plazo: tampoco se le habla de uno vencido.
        if (in_array($estado, ['vencido', 'no_estaba'], true)) {
            $paquete->update(['domicilio_estado' => 'solicitado']);

            return $estado === 'vencido'
                ? "Con gusto. Le enviaremos de nuevo, por este medio, el cobro de la entrega de su paquete {$codigo}."
                : "Con gusto. Le confirmaremos por este medio el costo de una nueva entrega de su paquete {$codigo}.";
        }

        return match ($estado) {
            // Igual que en el cobro: solo el total, sin el detalle ni una fecha límite
            'esperando_pago' => "Ya tenemos su pedido de entrega a domicilio del paquete {$codigo}.\n\n"
                . 'El costo es ' . CobroDomicilio::bs(CobroDomicilio::total($paquete)) . '. Puede pagar con el QR que le enviamos; '
                . "después envíenos el comprobante por este medio.\n\n"
                . 'Si necesita el QR de nuevo, escríbanos al 62208746 o al 67547583.',
            'programado' => "Su pago ya está confirmado. Entregaremos su paquete {$codigo}" . rtrim(CobroDomicilio::diaDeEntrega($paquete), ',') . '.',
            'en_ruta' => "Su paquete {$codigo} ya está en camino. Le pedimos estar atento.\n\n"
                . 'Puede ver por dónde va aquí: ' . SeguimientoPaquete::enlace($paquete),
            default => null,
        };
    }

    /** Guarda la ubicación en el paquete que la esperaba y pide la referencia. */
    private function recibirUbicacion(WhatsappMensaje $registro, array $ubicacion): bool
    {
        $paquete = $this->paqueteEsperando($registro->telefono, 'esperando_ubicacion');

        if (! $paquete || ! isset($ubicacion['latitude'], $ubicacion['longitude'])) {
            return false;
        }

        $paquete->update([
            'domicilio_lat'    => $ubicacion['latitude'],
            'domicilio_lng'    => $ubicacion['longitude'],
            'domicilio_estado' => 'esperando_referencia',
        ]);

        // La distancia por calle hasta ahí, para el precio sugerido al cobrar. La calcula la cola,
        // así la respuesta al cliente no espera al servicio de rutas
        if (RutaPorCalle::activa()) {
            CalcularRutaCalle::dispatch((float) $ubicacion['latitude'], (float) $ubicacion['longitude']);
        }

        $registro->update(['package_id' => $paquete->id]);

        $this->api->enviarTexto(
            $registro->telefono,
            "Gracias, recibimos su ubicación.\n\n"
            . 'Ahora escriba una referencia del lugar (por ejemplo: casa de dos pisos, portón negro, frente a la tienda).',
            $paquete->id,
        );

        return true;
    }

    /** El texto que llega después de la ubicación es la referencia: con eso queda pedido el domicilio. */
    private function recibirReferencia(WhatsappMensaje $registro): bool
    {
        $paquete = $this->paqueteEsperando($registro->telefono, 'esperando_referencia');

        if (! $paquete) {
            return false;
        }

        $referencia = mb_substr(trim((string) $registro->contenido), 0, 300);
        $fecha = Domicilio::siguienteDiaHabil();

        $paquete->update([
            'domicilio'           => true,
            'domicilio_direccion' => trim(($paquete->domicilio_direccion ? $paquete->domicilio_direccion . "\n" : '')
                . 'Referencia del cliente: ' . $referencia),
            'domicilio_estado'    => 'solicitado',
            'domicilio_fecha'     => $fecha,
        ]);

        $registro->update(['package_id' => $paquete->id]);

        // Sin fecha: el día de entrega se le confirma cuando su pago está verificado
        $this->api->enviarTexto(
            $registro->telefono,
            "Listo, registramos su pedido de entrega a domicilio.\n\n"
            . "Antes de la entrega le confirmaremos el costo por este medio.\n"
            . 'Consultas: WhatsApp 62208746 o 67547583.',
            $paquete->id,
        );

        return true;
    }

    /**
     * Una foto o un PDF de quien tiene un cobro pendiente es su comprobante de pago:
     * queda anotado en el paquete para que el personal lo revise y confirme el pago.
     */
    private function recibirComprobante(WhatsappMensaje $registro, array $archivo): bool
    {
        $paquete = $this->paqueteConCobro($registro->telefono);

        if (! $paquete || empty($archivo['id'])) {
            return false;
        }

        // Si manda varias fotos seguidas, se le responde una sola vez
        $reciente = $paquete->domicilio_comprobante_at !== null
            && Carbon::parse($paquete->domicilio_comprobante_at)->gt(now()->subMinutes(5));

        ComprobantePago::anotar($paquete, (string) $archivo['id']);
        $registro->update(['package_id' => $paquete->id]);

        if (! $reciente) {
            $this->api->enviarTexto(
                $registro->telefono,
                "Recibimos su comprobante del paquete {$paquete->codigo}.\n\n"
                . 'Vamos a verificar el pago y le confirmaremos la entrega por este medio.',
                $paquete->id,
            );
        }

        // El archivo se baja al final: si WhatsApp tarda, el cliente ya tiene su respuesta
        ComprobantePago::bajar($paquete, $this->api);

        return true;
    }

    /** El paquete de ese celular con un cobro pendiente; primero el que todavía no tiene comprobante. */
    private function paqueteConCobro(string $telefono): ?Package
    {
        return Package::where('estado', 'pendiente')
            ->where('domicilio', true)
            ->whereIn('domicilio_estado', CobroDomicilio::SE_CONFIRMA)
            ->whereIn('destinatario_telefono', ['+' . $telefono, $telefono])
            ->orderByRaw('domicilio_comprobante_at is not null')
            ->latest('domicilio_cobrado_at')
            ->first();
    }

    private function paqueteEsperando(string $telefono, string $estado): ?Package
    {
        return Package::where('estado', 'pendiente')
            ->where('domicilio_estado', $estado)
            ->whereIn('destinatario_telefono', ['+' . $telefono, $telefono])
            ->latest('updated_at')
            ->first();
    }

    private function darDeBaja(string $telefono, ?Package $paquete): array
    {
        WhatsappBaja::firstOrCreate(
            ['telefono' => WhatsappBaja::normalizar($telefono)],
            ['package_id' => $paquete?->id, 'origen' => 'boton'],
        );

        return $this->api->enviarTexto(
            $telefono,
            "Listo, no le enviaremos más avisos por este medio.\n\n"
            . 'Si tiene un paquete pendiente, puede retirarlo en nuestra oficina con su número de paquete y su celular. '
            . 'Consultas: WhatsApp 62208746 o 67547583.',
            $paquete?->id,
        );
    }

    /** Indica el número de consultas, como máximo una vez cada 24 horas por cliente. */
    private function responderAutomatico(string $telefono): void
    {
        $texto = (string) config('encarbox.whatsapp_respuesta_automatica');

        if ($telefono === '' || $texto === '') {
            return;
        }

        $yaRespondido = WhatsappMensaje::where('direccion', 'saliente')
            ->where('telefono', $telefono)
            ->where('contenido', $texto)
            ->where('created_at', '>=', now()->subDay())
            ->exists();

        if ($yaRespondido) {
            return;
        }

        try {
            $this->api->enviarTexto($telefono, $texto);
        } catch (Throwable $e) {
            Log::warning('WhatsApp respuesta automática: ' . $e->getMessage());
        }
    }

    private function actualizarEstado(array $s): void
    {
        $mensaje = WhatsappMensaje::where('wamid', $s['id'] ?? '')->first();

        if (! $mensaje) {
            return;
        }

        $nuevo = $s['status'] ?? null;

        // Con el estado, Meta dice si el mensaje se cobra y en qué categoría: de ahí sale "Costos y límite"
        if (isset($s['pricing']['billable'])) {
            $mensaje->update([
                'cobrado' => (bool) $s['pricing']['billable'],
                'categoria' => isset($s['pricing']['category']) ? mb_strtolower((string) $s['pricing']['category']) : $mensaje->categoria,
            ]);
        }

        if ($nuevo === 'failed') {
            $error = $s['errors'][0] ?? [];

            $mensaje->update([
                'estado' => 'failed',
                'error'  => trim(($error['title'] ?? '') . ' ' . ($error['error_data']['details'] ?? '')),
            ]);

            return;
        }

        if (isset(self::ORDEN[$nuevo]) && self::ORDEN[$nuevo] > (self::ORDEN[$mensaje->estado] ?? 0)) {
            $mensaje->update(['estado' => $nuevo]);
        }
    }
}