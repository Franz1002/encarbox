<?php

namespace App\Services\WhatsApp;

use App\Jobs\CalcularRutaCalle;
use App\Jobs\GuardarArchivoWhatsapp;
use App\Models\Package;
use App\Models\WhatsappBaja;
use App\Models\WhatsappMensaje;
use App\Services\Avisos\AvisosCelular;
use App\Services\Avisos\AvisosPanel;
use App\Services\CobroDomicilio;
use App\Services\ComprobantePago;
use App\Services\DevolucionDomicilio;
use App\Services\EnlaceVendedor;
use App\Services\EnvioAOtroLugar;
use App\Services\MarcarUbicacion;
use App\Services\PedidosTienda;
use App\Services\RutaPorCalle;
use App\Services\SeguimientoPaquete;
use App\Services\Sorteos;
use App\Support\DireccionAnterior;
use App\Support\Domicilio;
use App\Support\EstadoDomicilio;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcesadorWebhook
{
    /** Los estados solo avanzan: un "leído" no vuelve a "entregado". */
    private const ORDEN = ['sent' => 1, 'delivered' => 2, 'read' => 3];

    /** Tipos de mensaje que reciben la respuesta automática (los botones se manejan aparte). */
    private const RESPONDER_A = ['text', 'image', 'audio', 'video', 'document', 'sticker'];

    /**
     * Lo que no va a la campana del panel aunque el sistema no lo atienda: los botones (los responde solo, también uno
     * que ya no sirve) y las reacciones a un mensaje, que no piden nada.
     */
    private const SIN_AVISO = ['button', 'interactive', 'reaction'];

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

                // El nombre que el cliente puso en su WhatsApp («Mari 🌸»): Meta lo manda aparte, por número
                $perfiles = [];

                foreach ($valor['contacts'] ?? [] as $contacto) {
                    if (filled($contacto['wa_id'] ?? null) && filled($contacto['profile']['name'] ?? null)) {
                        $perfiles[(string) $contacto['wa_id']] = mb_substr(trim((string) $contacto['profile']['name']), 0, 100);
                    }
                }

                foreach ($valor['messages'] ?? [] as $mensaje) {
                    $this->mensajeEntrante($mensaje, $perfiles[(string) ($mensaje['from'] ?? '')] ?? null);
                }

                foreach ($valor['statuses'] ?? [] as $estado) {
                    $this->actualizarEstado($estado);
                }
            }
        }
    }

    private function mensajeEntrante(array $m, ?string $perfil = null): void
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
            // Lo que escribió debajo de la foto, el video o el documento
            'image', 'video', 'document' => filled($m[$tipo]['caption'] ?? null) ? (string) $m[$tipo]['caption'] : null,
            'reaction'    => $m['reaction']['emoji'] ?? null,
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
                'perfil'    => $perfil,
            ],
        );

        // Meta a veces repite el mismo aviso: solo actuamos la primera vez
        if (! $registro->wasRecentlyCreated) {
            return;
        }

        // Una foto, un audio, un documento: se baja en la cola para verlo en Conversaciones (ArchivosWhatsapp). Nunca
        // frena lo demás: el comprobante, la respuesta, la campana
        if (ArchivosWhatsapp::deMeta($registro) !== null) {
            try {
                GuardarArchivoWhatsapp::dispatch($registro->id);
            } catch (Throwable $e) {
                Log::warning('WhatsApp: no se pudo dejar en la cola un archivo de Conversaciones: ' . $e->getMessage());
            }
        }

        try {
            if ($tipo === 'button') {
                $this->responderBoton($registro, (string) ($m['button']['payload'] ?? ''));

                return;
            }

            // Los botones que manda el sistema (no los de la plantilla): vuelven con su id, "ACCION:ID_DEL_PAQUETE"
            if ($tipo === 'interactive' && isset($m['interactive']['button_reply']['id'])) {
                $this->responderBoton($registro, (string) $m['interactive']['button_reply']['id']);

                return;
            }

            if ($tipo === 'location' && $this->recibirUbicacion($registro, $m['location'] ?? [])) {
                return;
            }

            // Quien escribe «encarbox» para el sorteo del live (24 de diciembre). Antes de la referencia del domicilio: si
            // debía una, la palabra no es su dirección
            if ($tipo === 'text' && Sorteos::recibir($registro, $this->api)) {
                return;
            }

            if ($tipo === 'text' && $this->recibirReferencia($registro)) {
                return;
            }

            // Una vendedora que pide su enlace (21 de diciembre): se lo manda el sistema, al momento
            if ($tipo === 'text' && $this->enviarEnlaceVendedor($registro)) {
                return;
            }

            if (in_array($tipo, ['image', 'document'], true) && $this->recibirComprobante($registro, $m[$tipo] ?? [])) {
                return;
            }
        } catch (Throwable $e) {
            Log::warning("WhatsApp ({$tipo}): " . $e->getMessage());

            return;
        }

        // A la campana del panel: el sistema no lo atendió, alguien tiene que leerlo (abrir la conversación lo apaga).
        // También una ubicación que nadie pidió o un contacto; una reacción (un 👍) no pide nada
        if (! in_array($tipo, self::SIN_AVISO, true)) {
            AvisosPanel::mensaje($registro);
            // Y al celular de quienes lo quieren (desde el 30 de noviembre): con nadie mirando el panel, igual se entera
            AvisosCelular::alMensaje($registro);
        }

        if (in_array($tipo, self::RESPONDER_A, true)) {
            $this->responderAutomatico($registro->telefono);
        }
    }

    /**
     * Botones de la plantilla (OFICINA, DOMICILIO, BAJA) y los que manda el sistema (RECOJO y LLEVAR, la
     * pregunta de DevolucionDomicilio). El payload es "ACCION:ID_DEL_PAQUETE".
     */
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

        // Un paquete que ya no está en la oficina (se devolvió al remitente, pasó el plazo de custodia) no se retira ni
        // se lleva: se le dice, y nada cambia. La baja sí vale
        if ($paquete && in_array($paquete->estado, ['devuelto', 'enviado', 'abandonado'], true) && $accion !== 'BAJA') {
            $this->api->enviarConEnlaces($telefono, $this->yaNoEsta($paquete), $paquete->id);

            return;
        }

        // Todavía viaja a la oficina donde se recoge (App\Services\Traslados): no se le ofrece nada hasta que llegue
        if ($paquete?->enCamino() && $accion !== 'BAJA') {
            $this->api->enviarConEnlaces($telefono, "Su paquete{$codigo} está en camino a nuestra oficina de {$paquete->sucursal?->nombre}. Le avisaremos por aquí apenas llegue.", $paquete->id);

            return;
        }

        match ($accion) {
            'OFICINA' => $this->retiroEnOficina($telefono, $paquete, $codigo),
            'DOMICILIO' => $this->pedirUbicacion($telefono, $paquete, $codigo),
            'BAJA' => $this->darDeBaja($telefono, $paquete),
            // Solo con un paquete que es suyo: si no, no se responde
            'RECOJO' => $paquete ? $this->loRecoge($telefono, $paquete) : null,
            'LLEVAR' => $paquete ? $this->seLoLlevamos($telefono, $paquete) : null,
            // La pregunta de la dirección de la vez pasada (DireccionAnterior)
            'MISMA' => $paquete ? $this->mismaDireccion($registro, $paquete) : null,
            'OTRA' => $paquete ? $this->otraDireccion($telefono, $paquete) : null,
            default => null,
        };
    }

    /** Lo que se le dice al cliente de un paquete que ya no está en la oficina. */
    private function yaNoEsta(Package $paquete): string
    {
        if (EnvioAOtroLugar::enviado($paquete)) {
            return "Su paquete {$paquete->codigo} ya no está en nuestra oficina. " . EnvioAOtroLugar::resumen($paquete) . ' Si tiene consultas, comuníquese con su vendedor.';
        }

        return $paquete->estado === 'devuelto'
            ? "Su paquete {$paquete->codigo} ya no está en nuestra oficina: se le devolvió a quien lo envió. Si tiene consultas, comuníquese con su vendedor."
            : "Su paquete {$paquete->codigo} pasó el plazo de custodia. Si tiene consultas, escríbanos por aquí.";
    }

    /**
     * "Retiro en oficina". Con la entrega a domicilio ya pagada, se le pregunta si de verdad prefiere recogerlo
     * (DevolucionDomicilio); con el paquete en camino, se le dice y se avisa al personal; con un domicilio que
     * todavía no pagó, se quita y queda para retirar en la oficina.
     */
    private function retiroEnOficina(string $telefono, ?Package $paquete, string $codigo): array
    {
        if ($paquete?->estado === 'entregado') {
            return $this->api->enviarConEnlaces($telefono, "Su paquete{$codigo} ya fue entregado.", $paquete->id);
        }

        if ($paquete && DevolucionDomicilio::puedePasarAOficina($paquete)) {
            return $this->api->enviarBotones($telefono, DevolucionDomicilio::pregunta($paquete), [
                'RECOJO:' . $paquete->id => 'Sí, lo recojo',
                'LLEVAR:' . $paquete->id => 'No, tráiganmelo',
            ], $paquete->id);
        }

        if ($paquete && DevolucionDomicilio::enCamino($paquete)) {
            DevolucionDomicilio::anotarQuePideOficina($paquete);

            return $this->api->enviarConEnlaces($telefono, DevolucionDomicilio::respuestaEnCamino($paquete), $paquete->id);
        }

        // Ya lo había pasado a la oficina (tocó otra vez): lo mismo que la primera vez
        if ($paquete && DevolucionDomicilio::pendiente($paquete) !== null) {
            return $this->api->enviarConEnlaces($telefono, DevolucionDomicilio::respuestaRecojo($paquete), $paquete->id);
        }

        if ($paquete && CobroDomicilio::puedeQuitar($paquete)) {
            // Mandó el comprobante y el pago está por confirmar: puede haber pagado. No se quita solo; el
            // personal lo ve en el mapa y lo coordina con él
            if (in_array($paquete->domicilio_estado, CobroDomicilio::SE_CONFIRMA, true) && ComprobantePago::tiene($paquete)) {
                DevolucionDomicilio::anotarQuePideOficina($paquete);

                return $this->api->enviarConEnlaces($telefono, DevolucionDomicilio::respuestaPagoEnRevision($paquete), $paquete->id);
            }

            // Sin pagar (o de vuelta en la oficina, "no estaba"): deja de ser a domicilio
            CobroDomicilio::quitar($paquete, 'El cliente eligió "Retiro en oficina" por WhatsApp');
        } elseif ($paquete && ! $paquete->domicilio && in_array($paquete->domicilio_estado, ['esperando_ubicacion', 'esperando_referencia'], true)) {
            // Había tocado "Quiero domicilio" y no terminó de pedirlo: una ubicación que llegue después ya no es un pedido
            $paquete->update(['domicilio_estado' => null]);
        }

        return $this->api->enviarConEnlaces($telefono, $this->textoOficina($paquete, $codigo), $paquete?->id);
    }

    /**
     * "Sí, lo recojo": la entrega pagada pasa a retiro en oficina, con la devolución para cuando venga. Si ya no se
     * puede (salió en ruta, ya lo había pasado, el domicilio cambió), lo mismo que "Retiro en oficina".
     */
    private function loRecoge(string $telefono, Package $paquete): array
    {
        if (DevolucionDomicilio::pasarAOficina($paquete, 'WhatsApp (el cliente tocó "Sí, lo recojo")')) {
            return $this->api->enviarConEnlaces($telefono, DevolucionDomicilio::respuestaRecojo($paquete), $paquete->id);
        }

        return $this->retiroEnOficina($telefono, $paquete, " {$paquete->codigo}");
    }

    /**
     * "No, tráiganmelo": todo sigue igual. Si ya lo había pasado a la oficina, se le dice que escriba y lo coordina
     * el personal. Si el domicilio cambió mientras tanto, no se le responde nada que pueda no ser cierto.
     */
    private function seLoLlevamos(string $telefono, Package $paquete): ?array
    {
        if ($paquete->estado === 'entregado') {
            return $this->api->enviarConEnlaces($telefono, "Su paquete {$paquete->codigo} ya fue entregado.", $paquete->id);
        }

        if (DevolucionDomicilio::puedePasarAOficina($paquete) || DevolucionDomicilio::enCamino($paquete)) {
            return $this->api->enviarConEnlaces($telefono, DevolucionDomicilio::respuestaLlevar($paquete), $paquete->id);
        }

        if (! $paquete->domicilio) {
            return $this->api->enviarConEnlaces($telefono, DevolucionDomicilio::respuestaQuiereDomicilio($paquete), $paquete->id);
        }

        return null;
    }

    /** Dónde y cuándo retirarlo en la oficina, lo de siempre de "Retiro en oficina" (Respuestas::oficina). */
    private function textoOficina(?Package $paquete, string $codigo): string
    {
        return Respuestas::oficina($paquete, $codigo);
    }

    private function pedirUbicacion(string $telefono, ?Package $paquete, string $codigo): array
    {
        // Eligió recogerlo en la oficina con la entrega pagada: no se rehace solo, lo coordina el personal
        if ($paquete && DevolucionDomicilio::pendiente($paquete) !== null) {
            return $this->api->enviarConEnlaces($telefono, DevolucionDomicilio::respuestaQuiereDomicilio($paquete), $paquete->id);
        }

        // Si antes había pedido recogerlo en la oficina (DevolucionDomicilio::aviso), ahora quiere que se lo lleven:
        // ese aviso ya no vale
        if ($paquete && $paquete->domicilio_pide_oficina_at !== null && $paquete->estado !== 'entregado') {
            $paquete->forceFill(['domicilio_pide_oficina_at' => null])->save();
        }

        // Un domicilio que ya está cobrado, pagado o entregado no se empieza de nuevo
        if ($paquete && ($respuesta = $this->domicilioEnMarcha($paquete)) !== null) {
            return $this->api->enviarConEnlaces($telefono, $respuesta, $paquete->id);
        }

        $paquete?->update(['domicilio_estado' => 'esperando_ubicacion']);

        // Como Yango (21 de diciembre, a pedido de Franz: App\Services\CotizarDomicilio): el mapa donde marca su casa y
        // ve al momento cuánto cuesta. Quien ya recibió un domicilio lo ve abierto en ese lugar. Si manda su ubicación
        // por WhatsApp igual, sigue como antes (la cobra el personal)
        if ($paquete) {
            try {
                return $this->api->enviarBotonEnlace($telefono, Respuestas::cotizarEnMapa($codigo), 'Ver el costo y pedir', MarcarUbicacion::enlace($paquete), $paquete->id);
            } catch (\RuntimeException $e) {
                Log::warning('WhatsApp: no salió el botón del mapa con el precio (' . $paquete->codigo . '), va el pedido de ubicación de antes: ' . $e->getMessage());
            }
        }

        // Ya se le llevó otro paquete: se le pregunta si es ahí mismo (3 de diciembre). Mientras tanto espera su
        // ubicación igual: si la manda en vez de tocar un botón, sigue como siempre
        if ($paquete && ($anterior = DireccionAnterior::de($paquete)) !== null) {
            return $this->api->enviarBotones($telefono, Respuestas::preguntarMismaDireccion($codigo, DireccionAnterior::corta($anterior['referencia'])), [
                'MISMA:' . $paquete->id => 'Sí, ahí mismo',
                'OTRA:' . $paquete->id => 'Otra dirección',
            ], $paquete->id);
        }

        return $this->pedirLaUbicacion($telefono, Respuestas::pedirUbicacion($codigo), $paquete);
    }

    /**
     * «Sí, ahí mismo»: el domicilio queda pedido con la ubicación y la referencia de la vez pasada, como si las hubiera
     * mandado. Solo si todavía se esperaba su ubicación: si ya la mandó, o el domicilio siguió, no cambia nada.
     */
    private function mismaDireccion(WhatsappMensaje $registro, Package $paquete): ?array
    {
        $telefono = $registro->telefono;

        if ($paquete->estado !== 'pendiente' || $paquete->domicilio || $paquete->domicilio_estado !== 'esperando_ubicacion') {
            $respuesta = $this->domicilioEnMarcha($paquete);

            return $respuesta !== null ? $this->api->enviarConEnlaces($telefono, $respuesta, $paquete->id) : null;
        }

        $anterior = DireccionAnterior::de($paquete);

        // Ya no hay una de antes (raro: se borró el paquete): se le pide la ubicación, como siempre
        if ($anterior === null) {
            return $this->otraDireccion($telefono, $paquete);
        }

        $paquete->update([
            'domicilio'           => true,
            'domicilio_lat'       => $anterior['lat'],
            'domicilio_lng'       => $anterior['lng'],
            'domicilio_direccion' => trim(($paquete->domicilio_direccion ? $paquete->domicilio_direccion . "\n" : '')
                . 'Referencia del cliente: ' . $anterior['referencia']
                . "\n(La misma dirección de su paquete {$anterior['codigo']})"),
            'domicilio_estado'    => 'solicitado',
            'domicilio_fecha'     => Domicilio::siguienteDiaHabil(),
        ]);

        // La distancia por calle, para el precio sugerido (casi siempre ya está guardada de la vez pasada)
        if (RutaPorCalle::activa()) {
            CalcularRutaCalle::dispatch($anterior['lat'], $anterior['lng']);
        }

        // Como al recibir la referencia: el aviso antes de responderle
        AvisosCelular::avisar('pedido', $paquete);

        return $this->api->enviarConEnlaces($telefono, Respuestas::pedidoMismaDireccion(), $paquete->id);
    }

    /** «Otra dirección»: se le pide la ubicación, como a quien pide su primer domicilio. */
    private function otraDireccion(string $telefono, Package $paquete): ?array
    {
        if ($paquete->estado !== 'pendiente' || $paquete->domicilio || ! in_array($paquete->domicilio_estado, ['esperando_ubicacion', null], true)) {
            $respuesta = $this->domicilioEnMarcha($paquete);

            return $respuesta !== null ? $this->api->enviarConEnlaces($telefono, $respuesta, $paquete->id) : null;
        }

        $paquete->update(['domicilio_estado' => 'esperando_ubicacion']);

        return $this->pedirLaUbicacion($telefono, Respuestas::pedirOtraUbicacion(" {$paquete->codigo}"), $paquete);
    }

    /**
     * El pedido de la ubicación de WhatsApp y, debajo, «Marcar en el mapa» (App\Services\MarcarUbicacion: 4 de
     * diciembre, para quien no logra compartirla). Si el botón no sale, el pedido de siempre ya salió.
     */
    private function pedirLaUbicacion(string $telefono, string $texto, ?Package $paquete): array
    {
        $respuesta = $this->api->enviarPedidoUbicacion($telefono, $texto, $paquete?->id);

        if ($paquete !== null) {
            try {
                $this->api->enviarBotonEnlace($telefono, Respuestas::marcarEnMapa(), 'Marcar en el mapa', MarcarUbicacion::enlace($paquete), $paquete->id);
            } catch (\RuntimeException $e) {
                Log::warning('WhatsApp: no salió el botón «Marcar en el mapa» (' . $paquete->codigo . '): ' . $e->getMessage());
            }
        }

        return $respuesta;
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

            // Al celular de quienes cobran: hay que enviarle un cobro nuevo
            AvisosCelular::avisar('otra_vez', $paquete);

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
            'en_ruta' => "Su paquete {$codigo} ya está en camino. Le pedimos estar pendiente.\n\n"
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

        // Un pedido de la tienda a domicilio (9 de diciembre): la dirección y la referencia ya las escribió al comprar.
        // Con la ubicación queda pedido: no se le vuelve a preguntar
        $direccion = PedidosTienda::direccion($paquete);

        if ($direccion !== null) {
            $this->pedirDomicilio($paquete, $direccion);
            $this->api->enviarConEnlaces($registro->telefono, Respuestas::pedidoConDireccionDeLaTienda($direccion), $paquete->id);

            return true;
        }

        $this->api->enviarConEnlaces($registro->telefono, Respuestas::ubicacionRecibida(), $paquete->id);

        return true;
    }

    /** El texto que llega después de la ubicación es la referencia: con eso queda pedido el domicilio. */
    private function recibirReferencia(WhatsappMensaje $registro): bool
    {
        $paquete = $this->paqueteEsperando($registro->telefono, 'esperando_referencia');

        if (! $paquete) {
            return false;
        }

        $registro->update(['package_id' => $paquete->id]);

        // Antes de responderle: si Meta rechaza la respuesta, el pedido quedó igual y el aviso tiene que salir
        $this->pedirDomicilio($paquete, mb_substr(trim((string) $registro->contenido), 0, 300));

        // Sin fecha: el día de entrega se le confirma cuando su pago está verificado
        $this->api->enviarConEnlaces($registro->telefono, Respuestas::pedidoRegistrado(), $paquete->id);

        return true;
    }

    /**
     * Con la ubicación y la referencia, queda pedido el domicilio para el siguiente día hábil, y se avisa a quienes cobran
     * (la campana y el celular): ya se le puede cobrar.
     */
    private function pedirDomicilio(Package $paquete, string $referencia): void
    {
        $paquete->update([
            'domicilio'           => true,
            'domicilio_direccion' => trim(($paquete->domicilio_direccion ? $paquete->domicilio_direccion . "\n" : '')
                . 'Referencia del cliente: ' . $referencia),
            'domicilio_estado'    => 'solicitado',
            'domicilio_fecha'     => Domicilio::siguienteDiaHabil(),
        ]);

        AvisosCelular::avisar('pedido', $paquete);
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

        if ($reciente) {
            ComprobantePago::bajar($paquete, $this->api);

            return true;
        }

        // A quienes cobran (la campana y el celular): a mirar el banco y confirmar el pago (varias fotos seguidas, un solo
        // aviso). Antes de responderle: si Meta rechaza la respuesta, el comprobante quedó anotado igual
        AvisosCelular::avisar('comprobante', $paquete);

        try {
            $this->api->enviarConEnlaces($registro->telefono, Respuestas::comprobanteRecibido($paquete->codigo), $paquete->id);
        } finally {
            // El archivo se baja al final: si WhatsApp tarda, el cliente ya tiene su respuesta. Y aunque la respuesta
            // falle: el comprobante es lo que el personal tiene que mirar
            ComprobantePago::bajar($paquete, $this->api);
        }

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

        return $this->api->enviarConEnlaces(
            $telefono,
            "Listo, no le enviaremos más avisos por este medio.\n\n"
            . 'Si tiene un paquete pendiente, puede retirarlo en nuestra oficina con su número de paquete y su celular. '
            . 'Consultas: WhatsApp 62208746 o 67547583.',
            $paquete?->id,
        );
    }

    /**
     * «Pedir mi enlace» (EnlaceVendedor::pidioSuEnlace): si escribe una vendedora registrada pidiendo su enlace, se lo
     * manda con el botón «Abrir mi página» (si Meta no acepta el botón, escrito). Como mucho una vez cada 10 minutos por
     * número: si toca dos veces, no le llegan dos. Atendido así, no va a la campana: no hay nada que hacer a mano.
     */
    private function enviarEnlaceVendedor(WhatsappMensaje $registro): bool
    {
        $vendedor = EnlaceVendedor::pidioSuEnlace($registro->telefono, $registro->contenido);

        if ($vendedor === null) {
            return false;
        }

        if (! Cache::add('vendedor-pidio-enlace:' . $vendedor->getKey(), true, now()->addMinutes(EnlaceVendedor::MINUTOS_ENTRE_ENVIOS))) {
            return true;
        }

        try {
            $this->api->enviarBotonEnlace($registro->telefono, EnlaceVendedor::mensajeAlPedirlo($vendedor), 'Abrir mi página', $vendedor->url());
        } catch (Throwable $e) {
            Log::warning('WhatsApp: el enlace del vendedor con botón no salió, va escrito: ' . $e->getMessage());

            try {
                $this->api->enviarTexto($registro->telefono, EnlaceVendedor::mensajeAlPedirlo($vendedor, false));
            } catch (Throwable $e) {
                // Tampoco salió escrito: que lo vea el personal en la campana y se lo mande a mano
                Log::warning('WhatsApp: el enlace del vendedor no salió: ' . $e->getMessage());
                Cache::forget('vendedor-pidio-enlace:' . $vendedor->getKey());

                return false;
            }
        }

        return true;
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
            $this->api->enviarConEnlaces($telefono, $texto);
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