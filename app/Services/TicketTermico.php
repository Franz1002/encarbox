<?php

namespace App\Services;

use App\Filament\Resources\PackageResource;
use App\Models\Package;
use App\Support\Demo;
use App\Support\ImagenTermica;
use App\Support\NombreYApellido;
use App\Support\Telefono;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Support\Collection;
use Mike42\Escpos\CapabilityProfile;
use Mike42\Escpos\PrintConnectors\DummyPrintConnector;
use Mike42\Escpos\Printer;
use App\Models\CierreCaja;
use App\Models\Movimiento;

class TicketTermico
{
    // Caracteres por línea en papel de 80 mm (letra normal)
    private const ANCHO = 48;

    // Con la letra chica (Font B, de 9 puntos de ancho en vez de 12) entran 64 en los 576 puntos del papel
    private const ANCHO_CHICA = 64;

    // El nombre en la lista del recibo de 4 o más paquetes: más largo, va con la inicial del nombre («M. Villavicencio»)
    private const NOMBRE_EN_LISTA = 18;

    // Cómo llegó, en esa lista: corto y en mayúsculas, como FRAGIL («Caja golpeada» no dejaba lugar para qué es)
    private const LLEGO_EN_LISTA = ['golpeado' => 'GOLPEADO', 'abierto' => 'ABIERTO', 'mojado' => 'MOJADO'];

    // Talón dibujado como imagen: papel de 80 mm = 576 puntos de ancho
    private const PX_ANCHO = 576;
    private const PX_MARGEN = 10;
    private const PX_QR = 150;

    // Conversión de píxeles a puntos para las fuentes TTF.
    // Si las letras del talón salen muy chicas, sube este valor (por ejemplo 0.9); si salen grandes, bájalo.
    private const PT_POR_PX = 0.75;

    private Printer $p;

    /** Con el sistema en el hosting el ticket no va a una impresora: se arma aquí y queda en espera. */
    private ?DummyPrintConnector $memoria = null;

    /** En la demo, el dibujo de cada talón (PNG), para mostrarlo en la pantalla con el resto del ticket. */
    private array $talonesDibujados = [];

    private function __construct()
    {
        // En la demo tampoco hay impresora: el ticket se arma igual y se muestra en la pantalla (App\Support\Demo)
        if (Demo::activo() || ColaImpresion::activa()) {
            $this->memoria = new DummyPrintConnector();
        }

        $this->p = new Printer($this->memoria ?? ColaImpresion::conector(), CapabilityProfile::load('default'));
    }

    /**
     * Se llama cuando el ticket ya está armado completo. Imprimiendo directo no hace nada: sale
     * al cerrar la impresora. Con la cola, lo deja en espera para la PC de la oficina.
     */
    private function terminar(string $descripcion, bool $sinVencer = false): void
    {
        if (Demo::activo()) {
            Demo::ticket($descripcion, $this->memoria->getData(), $this->talonesDibujados);

            return;
        }

        if ($this->memoria !== null) {
            ColaImpresion::encolar($descripcion, $this->memoria->getData(), $sinVencer);
        }
    }

    /**
     * Todos los paquetes del mismo recibo (o solo el paquete, si es antiguo y no tiene recibo).
     */
    public static function paquetesDelRecibo(Package $paquete): Collection
    {
        if (!$paquete->lote) {
            return collect([$paquete->loadMissing('registradoPor')]);
        }

        // Con los que viajan a otra sucursal o ya llegaron allá: el recibo del remitente es uno solo
        return Package::delRecibo($paquete->lote)
            ->with(['registradoPor', 'sucursal'])
            ->orderBy('id')
            ->get();
    }

    /**
     * Imprime lo que se pida: el ticket del remitente y/o los talones de cada bulto.
     */
    public static function imprimir(Collection $paquetes, bool $conTalones = true, bool $conRecibo = true): void
    {
        $ticket = new self();

        try {
            if ($conRecibo) {
                $ticket->recibo($paquetes);
            }

            $talones = 0;

            if ($conTalones) {
                foreach ($paquetes as $paquete) {
                    $bultos = max(1, (int) $paquete->bultos);

                    for ($i = 1; $i <= $bultos; $i++) {
                        $ticket->talon($paquete, $i, $bultos);
                        $talones++;
                    }
                }
            }

            $recibo = $ticket->numeroRecibo($paquetes->first());
            $cuantos = $talones === 1 ? '1 talón' : "{$talones} talones";

            // El nombre dice qué es: ColaImpresion junta dos pedidos del mismo ticket (lo reemplaza el nuevo), así que los
            // talones sueltos llevan sus paquetes. Dos talones de paquetes distintos del mismo recibo son dos tickets
            $ticket->terminar(match (true) {
                $conRecibo && $talones > 0 => "Recibo {$recibo} con {$cuantos}",
                $conRecibo => "Recibo {$recibo}",
                default => ucfirst($cuantos) . ' de ' . $paquetes->pluck('codigo')->implode(', ') . " (recibo {$recibo})",
            // Con talones no vence: si se registró con la oficina cerrada, salen cuando abra
            }, sinVencer: $talones > 0);
        } finally {
            $ticket->p->close();
        }
    }

    /** Ticket para comprobar que la impresora responde (lo usa `php artisan ticket:prueba`). */
    public static function imprimirPrueba(): void
    {
        $ticket = new self();

        try {
            $ticket->p->setJustification(Printer::JUSTIFY_CENTER);
            $ticket->p->setEmphasis(true);
            $ticket->p->text("E N C A R B O X\n");
            $ticket->p->setEmphasis(false);
            $ticket->p->text("Prueba de impresion\n");
            $ticket->p->text(now()->format('d/m/Y H:i') . "\n");
            $ticket->linea();

            $ticket->p->setJustification(Printer::JUSTIFY_LEFT);
            $ticket->p->text("Tildes: á é í ó ú ñ Ñ ¿ ¡\n");
            $ticket->p->text("Monto: Bs. 12.50\n");
            $ticket->p->text("Destinatario: Rosa Quispe\n");
            $ticket->linea();

            $ticket->p->setJustification(Printer::JUSTIFY_CENTER);
            $ticket->p->text("CODIGO DE RETIRO\n");
            $ticket->p->setTextSize(2, 2);
            $ticket->p->text("ENB-7K4M2X\n");
            $ticket->p->setTextSize(1, 1);
            $ticket->p->qrCode('ENB-7K4M2X', Printer::QR_ECLEVEL_M, 6);

            $ticket->p->feed(3);
            $ticket->p->cut();

            $ticket->terminar('Ticket de prueba');
        } finally {
            $ticket->p->close();
        }
    }

    /**
     * Un recibo del remitente con paquetes inventados y sin guardar, para ver cómo sale en el papel (lo usa
     * `php artisan ticket:recibos-prueba`). En la cola va con su propio nombre, así dos de prueba no se reemplazan.
     */
    public static function imprimirReciboDePrueba(Collection $paquetes, string $nota = ''): void
    {
        $ticket = new self();

        try {
            $ticket->recibo($paquetes);

            $cuantos = $paquetes->count();
            $ticket->terminar('Recibo de prueba con ' . $cuantos . ($cuantos === 1 ? ' paquete' : ' paquetes') . $nota);
        } finally {
            $ticket->p->close();
        }
    }

    // ------------------------------------------------------------------
    // TICKET DEL REMITENTE
    // ------------------------------------------------------------------

    /** Hasta cuántos paquetes el recibo lleva el detalle de cada uno; con más, va una línea por paquete. */
    public const RECIBO_DETALLADO_HASTA = 3;

    /**
     * El recibo del remitente. Desde el 20 de noviembre, a pedido de Franz, de dos formas. Con 1 a 3 paquetes, el
     * detalle de cada uno, con el nombre del negocio grande y el código destacado: unos 10 cm con uno (el corto de ese
     * mismo día, de 8 cm, le quedó chico). Con 4 o más, un renglón por paquete en letra chica, con su celular y su
     * código, para que un pedido de 10 no salga largo. Sin QR: el del código lo tiene el destinatario en el PDF de su aviso, y el de la página del
     * vendedor va solo en el PDF del comprobante que le llega por WhatsApp (ComprobanteRemitente::pdf).
     */
    private function recibo(Collection $paquetes): void
    {
        $primero = $paquetes->first();
        $cuantos = $paquetes->count();

        $this->encabezadoRecibo();

        $this->p->setEmphasis(true);
        $this->izqDer(
            'RECIBO ' . $this->numeroRecibo($primero) . ($cuantos > 1 ? " · {$cuantos} paquetes" : ''),
            $primero->created_at->format('d/m/Y H:i'),
        );
        $this->p->setEmphasis(false);
        $this->linea();

        // Una devolución a la vendedora (App\Services\DevolucionesVendedora): lo deja un cliente para su vendedora, sin costo
        if ($primero->devolucion_vendedora) {
            $this->p->setEmphasis(true);
            $this->parrafo('DEVOLUCION A LA VENDEDORA');
            $this->p->setEmphasis(false);
        }

        $this->datoConCelular($primero->devolucion_vendedora ? 'Lo deja:' : 'Remitente:', $primero->remitente_nombre, $this->celular($primero->remitente_telefono));

        match (true) {
            $cuantos === 1 => $this->detalleUnico($primero),
            $cuantos <= self::RECIBO_DETALLADO_HASTA => $this->detalleVarios($paquetes),
            default => $this->detalleCompacto($paquetes),
        };

        $this->pie($primero->registradoPor?->name);
    }

    /** Arriba del recibo: el nombre grande y cómo encontrarnos. Los demás tickets llevan el encabezado corto. */
    private function encabezadoRecibo(): void
    {
        $negocio = config('encarbox.negocio');

        $this->p->setJustification(Printer::JUSTIFY_CENTER);
        $this->p->setEmphasis(true);
        $this->p->setTextSize(2, 2);
        $this->p->text($negocio['nombre'] . "\n");
        $this->p->setTextSize(1, 1);
        $this->p->setEmphasis(false);
        $this->p->setJustification(Printer::JUSTIFY_LEFT);

        $this->centrado(($negocio['direccion_corta'] ?? $negocio['direccion']) . ' · Cel ' . $negocio['celular']);
        $this->centrado($negocio['horario']);
        $this->linea('=');
    }

    /** Arriba de cada ticket, en letra normal: el nombre y cómo encontrarnos (el horario, si se pide). */
    private function encabezado(bool $conHorario = true): void
    {
        $negocio = config('encarbox.negocio');

        $this->centrado($negocio['nombre'], true);
        $this->centrado(($negocio['direccion_corta'] ?? $negocio['direccion']) . ' · Cel ' . $negocio['celular']);

        if ($conHorario) {
            $this->centrado($negocio['horario']);
        }

        $this->linea();
    }

    /**
     * «Destinatario: María Fernández» y su celular a la derecha. Si no entran en una línea, la etiqueta va con el
     * celular y el nombre entero abajo: el nombre no se corta (el remitente revisa con este recibo que se anotó bien).
     */
    private function datoConCelular(string $etiqueta, string $nombre, string $celular, string $sangria = ''): void
    {
        $texto = $etiqueta . ' ' . $nombre;

        if (mb_strlen($texto) + 1 + mb_strlen($celular) <= self::ANCHO) {
            $this->izqDer($texto, $celular);

            return;
        }

        $this->izqDer($etiqueta, $celular);
        $this->parrafo($nombre, $sangria);
    }

    /** Un solo paquete: quién lo recibe, qué es, el almacenaje y el código de retiro en letra grande. */
    private function detalleUnico(Package $paquete): void
    {
        $this->datoConCelular($paquete->devolucion_vendedora ? 'Vendedora:' : 'Destinatario:', $paquete->destinatario_nombre, $this->celular($paquete->destinatario_telefono));
        $this->p->feed(1);
        $this->parrafo($this->queEs($paquete, conUnBulto: true));

        if (filled($paquete->observaciones)) {
            $this->parrafo('Obs: ' . $paquete->observaciones);
        }

        $dias = config('encarbox.periodo_dias');

        // Lo pagó el remitente al dejarlo (App\Services\PagoRemitente): el recibo es su comprobante de pago
        if ($paquete->devolucion_vendedora) {
            $this->parrafo('Sin costo: la vendedora lo retira con este código y su celular.');
        } elseif (PagoRemitente::pagado($paquete)) {
            $this->p->setEmphasis(true);
            $this->parrafo("Almacenaje {$dias} días: " . $this->bs((float) $paquete->remitente_pago) . ' PAGADO' . $this->comoPago($paquete));
            $this->p->setEmphasis(false);
            $this->parrafo("Pasados {$dias} días, lo que siga se paga al retirar.");
        } else {
            $this->parrafo("Almacenaje {$dias} días: " . $this->bs((float) $paquete->costo_almacenaje) . ', lo paga al retirar');
        }

        if ($paquete->domicilio) {
            // Un domicilio pedido después, al reimprimir: en la puerta no se cobra, se paga antes por QR
            $monto = $paquete->domicilio_monto !== null ? $this->bs((float) $paquete->domicilio_monto) : 'a convenir';
            $this->parrafo("Domicilio: {$monto}, se paga antes con QR");
        }

        $this->linea();
        $this->centrado('CODIGO DE RETIRO');

        $this->p->setJustification(Printer::JUSTIFY_CENTER);
        $this->p->setEmphasis(true);
        $this->p->setTextSize(2, 2);
        $this->p->text($paquete->codigo . "\n");
        $this->p->setTextSize(1, 1);
        $this->p->setEmphasis(false);
        $this->p->setJustification(Printer::JUSTIFY_LEFT);

        $this->centrado('Se retira con este código y el celular.');
        $this->linea('=');
    }

    /**
     * De 2 a 3 paquetes: cada uno con su destinatario y su celular (el remitente revisa que se anotaron bien), qué es,
     * su almacenaje y su código a la derecha, en negrita.
     */
    private function detalleVarios(Collection $paquetes): void
    {
        $this->linea();

        foreach ($paquetes->values() as $i => $paquete) {
            $this->datoConCelular(($i + 1) . ')', $paquete->destinatario_nombre, $this->celular($paquete->destinatario_telefono), '   ');
            $this->parrafo($this->queEs($paquete), '   ');
            $this->conCodigo(
                $paquete->devolucion_vendedora ? '   Sin costo' : '   Almacenaje ' . $this->bs((float) $paquete->costo_almacenaje) . (PagoRemitente::pagado($paquete) ? ' PAGADO' : ''),
                $paquete->codigo,
            );
        }

        $this->linea('=');
        $this->almacenajeDelRecibo($paquetes, compacto: false);
    }

    /**
     * Desde 4 paquetes, un renglón por paquete en letra chica (64 letras en vez de 48), como lo pidió Franz el 20 de
     * noviembre: el número, el primer nombre y el primer apellido del destinatario, su celular, qué es (con lo especial:
     * «FRAGIL», «Caja golpeada»; cuántos bultos lo dice el «;» de la descripción) y su código a la derecha, en negrita.
     * Si el remitente pagó su almacenaje, el monto va antes del código; si no, nada. Las columnas van alineadas, y lo que
     * se acorta si no entra es qué es: el nombre, el celular y el código, nunca.
     */
    private function detalleCompacto(Collection $paquetes): void
    {
        $paquetes = $paquetes->values();
        $cifras = strlen((string) $paquetes->count());
        $nombres = $paquetes->map(fn (Package $paquete): string => $this->nombreEnLista((string) $paquete->destinatario_nombre));
        $celulares = $paquetes->map(fn (Package $paquete): string => Telefono::corto($paquete->destinatario_telefono));
        $anchoNombre = (int) $nombres->map(fn (string $nombre): int => mb_strlen($nombre))->max();
        $anchoCelular = (int) $celulares->map(fn (string $celular): int => mb_strlen($celular))->max();

        $this->linea();
        $this->p->setFont(Printer::FONT_B);

        foreach ($paquetes as $i => $paquete) {
            $izq = str_pad((string) ($i + 1), $cifras, ' ', STR_PAD_LEFT) . ' '
                . $this->rellenar($nombres[$i], $anchoNombre) . ' '
                . $this->rellenar($celulares[$i], $anchoCelular) . ' ';
            $monto = PagoRemitente::pagado($paquete) ? $this->bs((float) $paquete->remitente_pago) . ' ' : '';
            $der = $monto . $paquete->codigo;

            $izq .= $this->queEsEnLista($paquete, self::ANCHO_CHICA - mb_strlen($izq) - 1 - mb_strlen($der));

            $this->p->text($izq . str_repeat(' ', max(1, self::ANCHO_CHICA - mb_strlen($izq) - mb_strlen($der))) . $monto);
            $this->p->setEmphasis(true);
            $this->p->text($paquete->codigo . "\n");
            $this->p->setEmphasis(false);
        }

        $this->p->setFont(Printer::FONT_A);
        $this->linea('=');
        $this->almacenajeDelRecibo($paquetes, compacto: true);
    }

    /** El primer nombre y el primer apellido; si pasa de 18 letras, con la inicial del nombre: «M. Villavicencio». */
    private function nombreEnLista(string $nombre): string
    {
        $corto = NombreYApellido::de($nombre);

        if (mb_strlen($corto) <= self::NOMBRE_EN_LISTA) {
            return $corto;
        }

        $espacio = mb_strpos($corto, ' ');

        if ($espacio !== false) {
            $corto = mb_substr($corto, 0, 1) . '. ' . mb_substr($corto, $espacio + 1);
        }

        return mb_substr($corto, 0, self::NOMBRE_EN_LISTA);
    }

    /**
     * Qué es, en lo que queda del renglón: la descripción con lo especial al final, corto y en mayúsculas («Celular -
     * FRAGIL», «Documentos - GOLPEADO»). Si no entra, la descripción se acorta en una palabra y termina en «...» (sin
     * eso, una parte después de «;» que no se ve contaría un bulto menos), y lo especial queda entero.
     */
    private function queEsEnLista(Package $paquete, int $lugar): string
    {
        $extras = implode(' - ', array_filter([
            // En qué sucursal se recoge, si viaja (App\Services\Traslados)
            $paquete->sucursal_origen_id !== null ? mb_strtoupper((string) $paquete->sucursal?->nombre) : '',
            // Se despacha por flota (App\Services\EnvioAOtroLugar)
            EnvioAOtroLugar::enviado($paquete) ? 'ENVIO A ' . mb_strtoupper((string) $paquete->enviado_a) : '',
            $paquete->fragil ? 'FRAGIL' : '',
            $paquete->domicilio ? 'DOMICILIO' : '',
            $paquete->estado_recepcion && $paquete->estado_recepcion !== 'buen_estado'
                ? (self::LLEGO_EN_LISTA[$paquete->estado_recepcion] ?? $this->estadoRecepcion($paquete))
                : '',
        ]));
        $cola = $extras !== '' ? ' - ' . $extras : '';
        $descripcion = (string) $paquete->descripcion;

        if (mb_strlen($descripcion . $cola) <= $lugar) {
            return $descripcion . $cola;
        }

        $resto = $lugar - mb_strlen($cola) - 3;

        if ($resto < 4) {
            return mb_strlen($extras) <= $lugar ? $extras : '';
        }

        return $this->cortarEnPalabra($descripcion, $resto) . '...' . $cola;
    }

    /** El texto con espacios hasta tantas letras (str_pad cuenta bytes: «María» quedaría corta). */
    private function rellenar(string $texto, int $largo): string
    {
        return $texto . str_repeat(' ', max(0, $largo - mb_strlen($texto)));
    }

    /**
     * Lo que entra en tantas letras, cortado en una palabra: sin un guion o una coma suelta al final, ni una palabra
     * que no dice nada sola («Caja de cosméticos y» → «Caja de cosméticos»).
     */
    private function cortarEnPalabra(string $texto, int $largo): string
    {
        if (mb_strlen($texto) <= $largo) {
            return $texto;
        }

        $corte = mb_substr($texto, 0, $largo + 1);
        $espacio = mb_strrpos($corte, ' ');
        $corte = $espacio !== false && $espacio > $largo / 2 ? mb_substr($corte, 0, $espacio) : mb_substr($texto, 0, $largo);
        $sinSuelta = preg_replace('/\s+(y|e|o|u|a|al|de|del|el|la|las|los|con|en|para|por)$/iu', '', $corte);

        return preg_replace('/[\s\-;,·]+$/u', '', $sinSuelta !== '' && $sinSuelta !== null ? $sinSuelta : $corte) ?? $corte;
    }

    /**
     * Abajo de los paquetes: lo que pagó el remitente al dejarlos (App\Services\PagoRemitente; el recibo es su
     * comprobante de pago) y quién paga el resto. En el de 4 o más, lo de cada paquete es el monto de su renglón.
     */
    private function almacenajeDelRecibo(Collection $paquetes, bool $compacto): void
    {
        $dias = config('encarbox.periodo_dias');
        $pagados = $paquetes->filter(fn (Package $paquete): bool => PagoRemitente::pagado($paquete));

        if ($pagados->isNotEmpty()) {
            $this->p->setEmphasis(true);
            $this->izqDer('PAGADO ahora' . $this->comoPago($pagados->first()), $this->bs((float) $pagados->sum('remitente_pago')));
            $this->p->setEmphasis(false);
        }

        $this->parrafo(match (true) {
            $paquetes->every(fn (Package $paquete): bool => (bool) $paquete->devolucion_vendedora) => 'Sin costo: la vendedora los retira con su código y su celular.',
            $pagados->isEmpty() => "Almacenaje por {$dias} días: lo paga cada uno al retirar, con su código y su celular.",
            $pagados->count() === $paquetes->count() => "Almacenaje por {$dias} días ya pagado; lo que siga se paga al retirar, con su código y su celular.",
            $compacto => "Almacenaje por {$dias} días: los que no tienen monto lo pagan al retirar, con su código y su celular.",
            default => "Almacenaje por {$dias} días: el que no dice PAGADO lo paga cada uno al retirar, con su código y su celular.",
        });

        if ($paquetes->contains(fn (Package $paquete): bool => (bool) $paquete->domicilio)) {
            $this->parrafo('Los domicilios se pagan antes con QR.');
        }
    }

    /** « (efectivo)» o « (QR)»: cómo pagó el remitente. */
    private function comoPago(Package $paquete): string
    {
        return $paquete->remitente_pago_metodo === 'qr' ? ' (QR)' : ' (efectivo)';
    }

    /** «Caja de zapatos (1 bulto)», con lo que tenga de especial: «Celular - FRAGIL», «Documentos - Caja golpeada». */
    private function queEs(Package $paquete, bool $conUnBulto = false): string
    {
        $bultos = max(1, (int) $paquete->bultos);
        $extras = $this->extras($paquete);

        return $paquete->descripcion
            . ($bultos > 1 || $conUnBulto ? ' (' . $bultos . ' bulto' . ($bultos > 1 ? 's' : '') . ')' : '')
            . ($extras !== '' ? ' - ' . $extras : '');
    }

    /** El texto a la izquierda y el código a la derecha, en negrita; si no entran juntos, el código va abajo. */
    private function conCodigo(string $izq, string $codigo): void
    {
        $largo = mb_strlen($izq);

        if ($largo + 1 + mb_strlen($codigo) <= self::ANCHO) {
            $this->p->text($izq . str_repeat(' ', self::ANCHO - $largo - mb_strlen($codigo)));
        } else {
            $this->parrafo(ltrim($izq), '   ');
            $this->p->text(str_repeat(' ', self::ANCHO - mb_strlen($codigo)));
        }

        $this->p->setEmphasis(true);
        $this->p->text($codigo . "\n");
        $this->p->setEmphasis(false);
    }

    /** Al final del recibo: lo de la responsabilidad, quién atendió y el corte. */
    private function pie(?string $atendio): void
    {
        foreach (config('encarbox.terminos', []) as $linea) {
            $this->parrafo($linea);
        }

        $this->izqDer('Atendió: ' . ($atendio ?? '-'), '¡Gracias!');

        $this->p->feed(2);
        $this->p->cut();
    }

    /**
     * El comprobante de quien retira en la oficina y paga. Desde el 20 de noviembre (a pedido de Franz) es corto, de
     * unos 4 cm, y no sale solo: se imprime si el cliente lo pide, con «Imprimir comprobante» en Entregar paquete.
     */
    private function comprobanteEntrega(Package $paquete): void
    {
        $paquete->loadMissing('entregadoPor');

        $costo = (float) $paquete->costo_almacenaje;
        $almacenaje = (float) $paquete->recargo_cobrado; // almacenaje total cobrado al retirar
        $domicilio = $paquete->domicilio ? (float) $paquete->domicilio_monto : 0.0;
        $total = $almacenaje + $domicilio;

        $periodo = max(1, (int) config('encarbox.periodo_dias'));
        $dias = (int) $paquete->dias_almacenaje;
        // Lo que se cobró: hasta el día del tope del paro, una sola tarifa (Package::periodosEntre)
        $periodos = $paquete->fecha_entrega
            ? Package::periodosEntre($paquete->almacenajeDesde(), $paquete->fecha_entrega)
            : max(1, (int) ceil($dias / $periodo));

        $this->encabezado(conHorario: false);

        $this->p->setEmphasis(true);
        $this->izqDer('ENTREGA ' . $paquete->codigo, ($paquete->fecha_entrega ?? now())->format('d/m/Y H:i'));
        $this->p->setEmphasis(false);

        $retiro = $paquete->retirado_por ?: $paquete->destinatario_nombre;
        if ($paquete->retirado_por_ci) {
            $retiro .= ' (CI ' . $paquete->retirado_por_ci . ')';
        }
        $this->parrafo('Retiró: ' . $retiro);

        // Si lo retiró otra persona, también para quién era
        if (filled($paquete->retirado_por) && $paquete->retirado_por !== $paquete->destinatario_nombre) {
            $this->parrafo('Para: ' . $paquete->destinatario_nombre);
        }

        if ($paquete->domicilio) {
            $this->parrafo('Domicilio: ' . ($paquete->domicilio_direccion ?: '-'));

            if ($paquete->domicilio_repartidor) {
                $this->parrafo('Lo llevó: ' . $paquete->domicilio_repartidor);
            }
        }

        $this->izqDer(
            'Almacenaje ' . $dias . ($dias === 1 ? ' día' : ' días') . ' (' . $periodos . ' x ' . $this->bs($costo) . ')',
            $this->bs($almacenaje),
        );

        if (abs($almacenaje - ($periodos * $costo)) > 0.001) {
            $this->parrafo('(monto ajustado)');
        }

        // Lo que pagó el remitente al dejarlo no lo pagó quien retiró: se descuenta del total
        $delRemitente = (float) $paquete->remitente_pago;

        if ($delRemitente > 0) {
            $this->izqDer('Lo pagó el remitente', '-' . $this->bs($delRemitente));
            $total = max(0.0, $total - $delRemitente);
        }

        if ($domicilio > 0) {
            $this->izqDer('Entrega a domicilio', $this->bs($domicilio));
        }

        $metodo = match ($paquete->metodo_pago_entrega) {
            null, '' => '',
            'qr' => ' (QR)',
            default => ' (' . mb_strtolower(PackageResource::METODOS_PAGO[$paquete->metodo_pago_entrega] ?? $paquete->metodo_pago_entrega) . ')',
        };

        $this->p->setEmphasis(true);
        $this->izqDer('TOTAL COBRADO' . $metodo, $this->bs($total));
        $this->p->setEmphasis(false);

        $this->izqDer('Atendió: ' . ($paquete->entregadoPor?->name ?? '-'), '¡Gracias!');

        $this->p->feed(2);
        $this->p->cut();
    }
    // ------------------------------------------------------------------
    // TALÓN PARA PEGAR EN EL PAQUETE
    
    // (sin código de retiro ni costos; lleva el celular del destinatario)
    // ------------------------------------------------------------------

    /**
     * Lo que dice el QR del talón: "REF-0457", el número interno del paquete con al menos 4 cifras. A propósito no lleva
     * el código de retiro: el adhesivo lo ve cualquiera. Es lo que lee "Escanear" en Entregar paquete
     * (App\Support\CodigoEscaneado): si un día cambia, los talones ya pegados tienen que seguir sirviendo.
     */
    public static function qrDelTalon(Package $paquete): string
    {
        return 'REF-' . str_pad((string) $paquete->id, 4, '0', STR_PAD_LEFT);
    }

    private function talon(Package $paquete, int $bulto, int $bultos): void
    {
        $regular = (string) config('encarbox.fuente_regular');
        $negrita = (string) config('encarbox.fuente_negrita');

        // Plan B: si no hay fuentes o no se puede dibujar, se imprime el talón de texto (sin QR)
        if (!function_exists('imagettftext') || !is_file($regular) || !is_file($negrita)) {
            $this->talonTexto($paquete, $bulto, $bultos);

            return;
        }

        $imagen = $this->dibujoTalon($paquete, $bulto, $bultos, $regular, $negrita);

        try {
            $this->p->setJustification(Printer::JUSTIFY_LEFT);
            // Sin pasar por un archivo, y con la conversión a puntos rápida (App\Support\ImagenTermica): con 45
            // paquetes, la de la biblioteca se llevaba casi todo el tiempo de registrar
            $this->p->bitImage(new ImagenTermica($imagen));

            if (Demo::activo()) {
                ob_start();
                imagepng($imagen);
                $this->talonesDibujados[] = (string) ob_get_clean();
            }
        } finally {
            imagedestroy($imagen);
        }

        $this->p->feed(2);
        $this->p->cut();
    }

    /** El talón como PNG temporal (para mirarlo en las pruebas): devuelve su ruta. */
    private function imagenTalon(Package $paquete, int $bulto, int $bultos, string $regular, string $negrita): string
    {
        $img = $this->dibujoTalon($paquete, $bulto, $bultos, $regular, $negrita);
        $ruta = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'talon_' . uniqid() . '.png';
        imagepng($img, $ruta);
        imagedestroy($img);

        return $ruta;
    }

    /** Dibuja el talón: el casillero grande, el QR y los datos. */
    /** El nombre de la sucursal del paquete, para el talón («Quillacollo»); vacío en uno de ejemplo, sin guardar. */
    private static function sucursalDelTalon(Package $paquete): string
    {
        return trim((string) ($paquete->sucursal_id !== null ? $paquete->sucursal?->nombre : ''));
    }

    private function dibujoTalon(Package $paquete, int $bulto, int $bultos, string $regular, string $negrita): \GdImage
    {
        $ancho = self::PX_ANCHO;
        $m = self::PX_MARGEN;
        $tamQr = self::PX_QR;
        $referencia = str_pad((string) $paquete->id, 4, '0', STR_PAD_LEFT);

        $areaCasillero = $ancho - $tamQr - ($m * 3);
        $anchoTexto = $ancho - ($m * 2);

        $lineasContiene = $this->partir(
            'Contiene: ' . $this->descripcionDelBulto($paquete, $bulto, $bultos),
            26,
            $regular,
            $anchoTexto,
            3
        );
        $lineasPara = $this->partir('Para: ' . $paquete->destinatario_nombre, 26, $negrita, $anchoTexto, 2);
        $extras = str_replace('FRAGIL', 'FRÁGIL', $this->extras($paquete));

        // Casillero: letra lo más grande posible dentro del espacio de la izquierda
        // Lo que se envía a otro lugar no va a un casillero: en su sitio, bien grande, a dónde va
        $casillero = trim((string) (EnvioAOtroLugar::enviado($paquete) ? mb_strtoupper((string) $paquete->enviado_a) : $paquete->ubicacion));
        if ($casillero === '') {
            $casillero = '-';
        }

        $tamCasillero = 96;
        while ($tamCasillero > 28 && $this->anchoTexto($casillero, $tamCasillero, $negrita) > $areaCasillero) {
            $tamCasillero -= 4;
        }
        while (mb_strlen($casillero) > 1 && $this->anchoTexto($casillero, $tamCasillero, $negrita) > $areaCasillero) {
            $casillero = mb_substr($casillero, 0, -1);
        }

        // Altura total según el contenido
        $alto = 8
            + 34                              // título
            + 10                              // separador
            + $tamQr                          // casillero + QR
            + 10                              // separador
            + count($lineasContiene) * 30
            + count($lineasPara) * 30
            + 30                              // fecha de ingreso
            + ($extras !== '' ? 34 : 0)
            + 8;

        $img = imagecreatetruecolor($ancho, $alto);
        $blanco = imagecolorallocate($img, 255, 255, 255);
        $negro = imagecolorallocate($img, 0, 0, 0);
        imagefill($img, 0, 0, $blanco);

        $y = 8;

        // Título: referencia a la izquierda, número de bulto a la derecha
        $this->escribir($img, 'PAQUETE #' . $referencia, $m, $y + 26, 26, $negrita, $negro);
        if ($bultos > 1) {
            $textoBulto = "Bulto {$bulto}/{$bultos}";
            $x = $ancho - $m - $this->anchoTexto($textoBulto, 26, $negrita);
            $this->escribir($img, $textoBulto, $x, $y + 26, 26, $negrita, $negro);
        }
        $y += 34;

        $this->separador($img, $y, $negro);
        $y += 10;

        // Fila del casillero (izquierda) y el QR (derecha)
        $this->escribir($img, EnvioAOtroLugar::enviado($paquete) ? 'SE ENVÍA A' : 'CASILLERO', $m, $y + 20, 20, $regular, $negro);

        // La sucursal, en letra chica a la derecha de «CASILLERO», en la misma línea: así el talón no crece (V4, 4d;
        // Franz: «el talón de Quillacollo dice Quillacollo, y el de Cochabamba, Cochabamba»). Si no entra, se acorta
        $sucursal = mb_strtoupper(self::sucursalDelTalon($paquete));

        if ($sucursal !== '') {
            $libre = $areaCasillero - $this->anchoTexto('CASILLERO', 20, $regular) - 16;

            while (mb_strlen($sucursal) > 3 && $this->anchoTexto($sucursal, 18, $negrita) > $libre) {
                $sucursal = mb_substr($sucursal, 0, -1);
            }

            $this->escribir($img, $sucursal, $m + $areaCasillero - $this->anchoTexto($sucursal, 18, $negrita), $y + 20, 18, $negrita, $negro);
        }

        $topeRegion = $y + 26;
        $altoRegion = $tamQr - 26;
        $base = $topeRegion + (int) (($altoRegion + $tamCasillero * 0.72) / 2);
        $this->escribir($img, $casillero, $m, $base, $tamCasillero, $negrita, $negro);

        $this->copiarQr($img, self::qrDelTalon($paquete), $ancho - $m - $tamQr, $y, $tamQr);
        $y += $tamQr;

        $this->separador($img, $y + 4, $negro);
        $y += 10;

        // Qué contiene y para quién
        foreach ($lineasContiene as $linea) {
            $this->escribir($img, $linea, $m, $y + 24, 26, $regular, $negro);
            $y += 30;
        }

        foreach ($lineasPara as $linea) {
            $this->escribir($img, $linea, $m, $y + 24, 26, $negrita, $negro);
            $y += 30;
        }

        $this->escribir($img, 'Ingreso: ' . $paquete->created_at->format('d/m/Y'), $m, $y + 22, 24, $regular, $negro);

        // Celular del destinatario, a la derecha de la misma línea (así el talón no cambia de tamaño)
        $celular = $this->celular($paquete->destinatario_telefono);

        if ($celular !== '') {
            $textoCelular = 'Cel: ' . $celular;
            $xCelular = $ancho - $m - $this->anchoTexto($textoCelular, 24, $negrita);
            $this->escribir($img, $textoCelular, $xCelular, $y + 22, 24, $negrita, $negro);
        }

        $y += 30;

        if ($extras !== '') {
            $this->escribir($img, $extras, $m, $y + 24, 26, $negrita, $negro);
        }

        return $img;
    }

    /** Talón solo de texto (plan B, sin QR). */
    private function talonTexto(Package $paquete, int $bulto, int $bultos): void
    {
        $this->p->setJustification(Printer::JUSTIFY_CENTER);
        $this->p->setEmphasis(true);
        $this->p->text('PAQUETE #' . str_pad((string) $paquete->id, 4, '0', STR_PAD_LEFT) . "\n");
        $this->p->setEmphasis(false);
        // La sucursal en la misma línea, para no alargar el talón (V4, 4d)
        $sucursal = mb_strtoupper(self::sucursalDelTalon($paquete));
        $this->p->text((EnvioAOtroLugar::enviado($paquete) ? 'SE ENVIA A' : 'CASILLERO') . ($sucursal !== '' ? ' - ' . $sucursal : '') . "\n");
        $this->p->setEmphasis(true);
        $this->p->setTextSize(3, 3);
        $this->p->text((EnvioAOtroLugar::enviado($paquete) ? mb_strtoupper(mb_substr((string) $paquete->enviado_a, 0, 15)) : ($paquete->ubicacion ?: '-')) . "\n");
        $this->p->setTextSize(1, 1);
        $this->p->setEmphasis(false);
        $this->p->setJustification(Printer::JUSTIFY_LEFT);

        $this->linea();
        $this->parrafo('Contiene: ' . $this->descripcionDelBulto($paquete, $bulto, $bultos));
        $this->parrafo('Para: ' . $paquete->destinatario_nombre);

        if ($paquete->destinatario_telefono) {
            $this->parrafo('Cel: ' . $this->celular($paquete->destinatario_telefono));
        }

        $this->izqDer('Ingreso: ' . $paquete->created_at->format('d/m/Y'), 'Bulto ' . $bulto . '/' . $bultos);

        $extras = $this->extras($paquete);
        if ($extras !== '') {
            $this->negrita($extras);
        }

        $this->p->feed(2);
        $this->p->cut();
    }

    /**
     * Si la descripción viene separada con ";" y coincide con la cantidad de bultos,
     * cada bulto muestra solo su parte. Si no, muestra la descripción completa.
     */
    private function descripcionDelBulto(Package $paquete, int $bulto, int $bultos): string
    {
        $partes = array_values(array_filter(
            array_map('trim', explode(';', (string) $paquete->descripcion)),
            fn($parte) => $parte !== ''
        ));

        if ($bultos > 1 && count($partes) === $bultos) {
            return $partes[$bulto - 1];
        }

        if (count($partes) > 0) {
            return implode(' / ', $partes);
        }

        return (string) $paquete->descripcion;
    }

    // ------------------------------------------------------------------
    // AYUDAS PARA DIBUJAR EL TALÓN
    // ------------------------------------------------------------------

    private function escribir($img, string $texto, int $x, int $baseline, int $px, string $fuente, $color): void
    {
        imagettftext($img, $px * self::PT_POR_PX, 0, $x, $baseline, $color, $fuente, $texto);
    }

    private function anchoTexto(string $texto, int $px, string $fuente): int
    {
        $caja = imagettfbbox($px * self::PT_POR_PX, 0, $fuente, $texto);

        return $caja ? (int) abs($caja[2] - $caja[0]) : 0;
    }

    private function separador($img, int $y, $color): void
    {
        imagefilledrectangle($img, self::PX_MARGEN, $y, self::PX_ANCHO - self::PX_MARGEN, $y + 1, $color);
    }

    private function copiarQr($img, string $contenido, int $x, int $y, int $tam): void
    {
        $resultado = (new PngWriter())->write(new QrCode(data: $contenido, size: $tam, margin: 0));
        $origen = imagecreatefromstring($resultado->getString());

        imagecopyresized($img, $origen, $x, $y, 0, 0, $tam, $tam, imagesx($origen), imagesy($origen));
        imagedestroy($origen);
    }

    /** Parte un texto en líneas que quepan en el ancho; si sobran líneas, termina en "...". */
    private function partir(string $texto, int $px, string $fuente, int $anchoMax, int $maxLineas): array
    {
        $lineas = [];
        $actual = '';

        foreach (preg_split('/\s+/', trim($texto)) as $palabra) {
            $prueba = $actual === '' ? $palabra : $actual . ' ' . $palabra;

            if ($this->anchoTexto($prueba, $px, $fuente) <= $anchoMax) {
                $actual = $prueba;
                continue;
            }

            if ($actual !== '') {
                $lineas[] = $actual;
            }

            $actual = $palabra;
        }

        if ($actual !== '') {
            $lineas[] = $actual;
        }

        if (count($lineas) > $maxLineas) {
            $lineas = array_slice($lineas, 0, $maxLineas);
            $ultima = $lineas[$maxLineas - 1];

            while (mb_strlen($ultima) > 1 && $this->anchoTexto($ultima . '...', $px, $fuente) > $anchoMax) {
                $ultima = mb_substr($ultima, 0, -1);
            }

            $lineas[$maxLineas - 1] = rtrim($ultima) . '...';
        }

        return $lineas ?: [''];
    }

    // ------------------------------------------------------------------
    // AYUDAS PARA EL TICKET DE TEXTO
    // ------------------------------------------------------------------

    private function linea(string $caracter = '-'): void
    {
        $this->p->text(str_repeat($caracter, self::ANCHO) . "\n");
    }

    private function negrita(string $texto): void
    {
        $this->p->setEmphasis(true);
        $this->p->text($texto . "\n");
        $this->p->setEmphasis(false);
    }

    private function centrado(string $texto, bool $negrita = false): void
    {
        $this->p->setJustification(Printer::JUSTIFY_CENTER);
        $this->p->setEmphasis($negrita);
        $this->p->text($texto . "\n");
        $this->p->setEmphasis(false);
        $this->p->setJustification(Printer::JUSTIFY_LEFT);
    }

    /** Texto a la izquierda y texto a la derecha en la misma línea. */
    private function izqDer(string $izq, string $der): void
    {
        $maxIzq = self::ANCHO - mb_strlen($der) - 1;

        if (mb_strlen($izq) > $maxIzq) {
            $izq = mb_substr($izq, 0, max(0, $maxIzq));
        }

        $espacios = self::ANCHO - mb_strlen($izq) - mb_strlen($der);

        $this->p->text($izq . str_repeat(' ', max(1, $espacios)) . $der . "\n");
    }

    /**
     * Texto largo partido en varias líneas, por palabras. Cuenta letras y no bytes, como wordwrap: con él, «días» o
     * «código» contaban de más y un renglón que entraba justo bajaba una palabra a otro.
     */
    private function parrafo(string $texto, string $sangria = ''): void
    {
        $ancho = self::ANCHO - mb_strlen($sangria);

        foreach (explode("\n", $texto) as $linea) {
            $renglon = null;

            foreach (explode(' ', $linea) as $palabra) {
                if ($renglon !== null && mb_strlen($renglon) + 1 + mb_strlen($palabra) > $ancho) {
                    $this->p->text($sangria . $renglon . "\n");
                    $renglon = $palabra;
                } else {
                    $renglon = $renglon === null ? $palabra : $renglon . ' ' . $palabra;
                }
            }

            $this->p->text($sangria . $renglon . "\n");
        }
    }

    private function bs(float $monto): string
    {
        return 'Bs ' . number_format($monto, 2, '.', '');
    }

    private function celular(?string $telefono): string
    {
        if (!$telefono) {
            return '';
        }

        return str_starts_with($telefono, '+591')
            ? '+591 ' . substr($telefono, 4)
            : $telefono;
    }

    private function numeroRecibo(Package $paquete): string
    {
        return $paquete->lote ?: 'R-' . str_pad((string) $paquete->id, 5, '0', STR_PAD_LEFT);
    }

    private function estadoRecepcion(Package $paquete): string
    {
        return PackageResource::ESTADOS_RECEPCION[$paquete->estado_recepcion] ?? (string) $paquete->estado_recepcion;
    }

    private function metodoPago(Package $paquete): string
    {
        return PackageResource::METODOS_PAGO[$paquete->metodo_pago] ?? (string) $paquete->metodo_pago;
    }

    /** "FRAGIL - DOMICILIO - Caja golpeada", o vacío si no hay nada especial. */
    private function extras(Package $paquete): string
    {
        $extras = [];

        // Viaja a otra sucursal (App\Services\Traslados): el remitente se lo tiene que decir a su cliente
        if ($paquete->sucursal_origen_id !== null && filled($paquete->sucursal?->nombre)) {
            $extras[] = 'SE RECOGE EN ' . mb_strtoupper($paquete->sucursal->nombre);
        }

        if (EnvioAOtroLugar::enviado($paquete)) {
            $extras[] = 'SE ENVIA A ' . mb_strtoupper((string) $paquete->enviado_a);
        }

        if ($paquete->fragil) {
            $extras[] = 'FRAGIL';
        }

        if ($paquete->domicilio) {
            $extras[] = 'DOMICILIO';
        }

        if ($paquete->estado_recepcion && $paquete->estado_recepcion !== 'buen_estado') {
            $extras[] = $this->estadoRecepcion($paquete);
        }

        return implode(' - ', $extras);
    }

    /**
     * Comprobante que se le da a quien retira cuando pagó recargo por almacenaje.
     */
    public static function imprimirEntrega(Package $paquete): void
    {
        $ticket = new self();

        try {
            $ticket->comprobanteEntrega($paquete);
            $ticket->terminar("Comprobante de entrega {$paquete->codigo}");
        } finally {
            $ticket->p->close();
        }
    }

    /**
     * Comprobante de cierre de caja, con líneas de firma.
     */
    public static function imprimirCierre(CierreCaja $cierre): void
    {
        $ticket = new self();

        try {
            $ticket->comprobanteCierre($cierre);
            $ticket->terminar('Cierre de caja del ' . $cierre->created_at->format('d/m H:i'));
        } finally {
            $ticket->p->close();
        }
    }

    private function comprobanteCierre(CierreCaja $cierre): void
    {
        $c = $cierre->comoCalculo();

        $this->encabezado();

        $this->centrado('CIERRE DE CAJA', true);
        $this->izqDer('Fecha', $cierre->created_at->format('d/m/Y H:i'));
        $this->izqDer('Cajero', $cierre->user_nombre ?: '-');

        if ($cierre->primer_fecha && $cierre->ultima_fecha) {
            $this->parrafo(
                'Periodo: ' . $cierre->primer_fecha->format('d/m H:i') . ' al '
                . $cierre->ultima_fecha->format('d/m H:i') . ' (' . $cierre->movimientos . ' mov.)'
            );
        }

        $this->linea();

        // Cobros por tipo, en efectivo y por QR
        $this->filaTres('Cobros', 'Efectivo', 'QR');
        $totalEfectivo = 0.0;
        $totalQr = 0.0;

        foreach (Movimiento::TIPOS as $tipo => $etiqueta) {
            $fila = $c['por_tipo'][$tipo] ?? null;

            // Las salidas (gastos y retiros, V4 parte 4c) no son cobros: van abajo, en su línea
            if (!$fila || (int) ($fila['n'] ?? 0) === 0 || in_array($tipo, Movimiento::SALIDAS, true)) {
                continue;
            }

            $totalEfectivo += (float) $fila['efectivo'];
            $totalQr += (float) $fila['qr'];

            $this->filaTres(
                $etiqueta,
                number_format((float) $fila['efectivo'], 2, '.', ''),
                number_format((float) $fila['qr'], 2, '.', '')
            );
        }

        $this->p->setEmphasis(true);
        $this->filaTres('TOTAL', number_format($totalEfectivo, 2, '.', ''), number_format($totalQr, 2, '.', ''));
        $this->p->setEmphasis(false);
        $this->linea();

        $this->izqDer('Fondo inicial', $this->bs($c['fondo_inicial']));
        $this->izqDer('+ Efectivo cobrado', $this->bs($c['efectivo_cobrado']));

        if ((float) ($c['salidas'] ?? 0) > 0) {
            $this->izqDer('- Salidas (gastos, retiros)', $this->bs((float) $c['salidas']));
        }

        $this->izqDer('= Efectivo esperado', $this->bs($c['efectivo_esperado']));
        $this->izqDer('Efectivo contado', $this->bs($c['efectivo_contado']));

        $diferencia = (float) $c['diferencia'];
        $textoDiferencia = abs($diferencia) < 0.005
            ? 'CUADRA'
            : ($diferencia > 0 ? 'SOBRAN ' : 'FALTAN ') . $this->bs(abs($diferencia));

        $this->p->setEmphasis(true);
        $this->izqDer('DIFERENCIA', $textoDiferencia);
        $this->p->setEmphasis(false);
        $this->linea();

        $this->izqDer('Retiro de caja', $this->bs($c['retiro']));
        $this->izqDer('Queda en caja', $this->bs($c['fondo_final']));

        if ($c['qr_verificado'] !== null) {
            $this->linea();
            $this->izqDer('QR esperado', $this->bs($c['qr_esperado']));
            $this->izqDer('QR verificado', $this->bs($c['qr_verificado']));
            $this->izqDer('Diferencia QR', $this->bs((float) $c['qr_diferencia']));
        }

        // Cada gasto y retiro, también los del QR (22 de diciembre)
        if ($c['lista_salidas'] !== []) {
            $this->linea();
            $this->p->setEmphasis(true);
            $this->parrafo('Gastos y retiros');
            $this->p->setEmphasis(false);

            foreach ($c['lista_salidas'] as $salida) {
                $this->izqDer($salida['fecha']->format('d/m') . ' ' . Movimiento::TIPOS[$salida['tipo']] . ($salida['de'] === 'qr' ? ' (QR)' : ''), $this->bs($salida['monto']));
                $this->parrafo('  ' . $salida['concepto']);
            }
        }

        if (filled($cierre->nota)) {
            $this->linea();
            $this->parrafo('Nota: ' . $cierre->nota);
        }

        $this->p->text("\n\n");
        $this->p->text("________________    ________________\n");
        $this->p->text("Cajero              Recibe\n");

        $this->p->feed(2);
        $this->p->cut();
    }

    /** Una fila con tres columnas: etiqueta a la izquierda y dos valores a la derecha. */
    private function filaTres(string $a, string $b, string $c): void
    {
        $this->p->text(
            str_pad(mb_substr($a, 0, 20), 20)
            . str_pad($b, 14, ' ', STR_PAD_LEFT)
            . str_pad($c, 14, ' ', STR_PAD_LEFT)
            . "\n"
        );
    }
}
