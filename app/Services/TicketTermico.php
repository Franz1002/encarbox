<?php

namespace App\Services;

use App\Filament\Resources\PackageResource;
use App\Models\Package;
use App\Models\Vendedor;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\PngWriter;
use Illuminate\Support\Collection;
use Mike42\Escpos\CapabilityProfile;
use Mike42\Escpos\EscposImage;
use Mike42\Escpos\PrintConnectors\DummyPrintConnector;
use Mike42\Escpos\Printer;
use App\Models\CierreCaja;
use App\Models\Movimiento;

class TicketTermico
{
    // Caracteres por línea en papel de 80 mm (letra normal)
    private const ANCHO = 48;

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

    private function __construct()
    {
        if (ColaImpresion::activa()) {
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

        return Package::with('registradoPor')
            ->where('lote', $paquete->lote)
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

    // ------------------------------------------------------------------
    // TICKET DEL REMITENTE
    // ------------------------------------------------------------------

    private function recibo(Collection $paquetes): void
    {
        $primero = $paquetes->first();

        $this->encabezado();

        $this->centrado('COMPROBANTE DE RECEPCION', true);
        $this->izqDer('Recibo ' . $this->numeroRecibo($primero), $primero->created_at->format('d/m/Y H:i'));
        $this->linea();

        $this->negrita('Remitente');
        $this->izqDer($primero->remitente_nombre, $this->celular($primero->remitente_telefono));
        $this->linea();

        if ($paquetes->count() === 1) {
            $this->detalleUnico($primero);
        } else {
            $this->detalleVarios($paquetes);
        }

        $this->pie($primero);
    }

    private function encabezado(): void
    {
        $negocio = config('encarbox.negocio');

        $this->p->setJustification(Printer::JUSTIFY_CENTER);
        $this->p->setEmphasis(true);
        $this->p->setTextSize(2, 2);
        $this->p->text($negocio['nombre'] . "\n");
        $this->p->setTextSize(1, 1);
        $this->p->setEmphasis(false);
        $this->p->text($negocio['lema'] . "\n");
        $this->p->text($negocio['direccion'] . "\n");
        // En dos líneas: el horario con sus dos tramos ya ocupa casi todo el ancho del ticket
        $this->p->text($negocio['horario'] . "\n");
        $this->p->text('Cel ' . $negocio['celular'] . "\n");
        $this->p->setJustification(Printer::JUSTIFY_LEFT);

        $this->linea();
    }

    /** Un solo paquete: ticket completo con código grande y QR. */
    private function detalleUnico(Package $paquete): void
    {
        $this->negrita('Destinatario');
        $this->izqDer($paquete->destinatario_nombre, $this->celular($paquete->destinatario_telefono));
        $this->linea();

        $this->parrafo($paquete->descripcion);
        $this->izqDer('Bultos: ' . $paquete->bultos, 'Estado: ' . $this->estadoRecepcion($paquete));

        if ($paquete->fragil) {
            $this->centrado('*** FRAGIL ***', true);
        }

        if (filled($paquete->observaciones)) {
            $this->parrafo('Obs: ' . $paquete->observaciones);
        }

        $this->linea();
        $this->izqDer('Almacenaje (' . config('encarbox.periodo_dias') . ' dias)', $this->bs((float) $paquete->costo_almacenaje));

        if ($paquete->domicilio) {
            $monto = $paquete->domicilio_monto !== null
                ? $this->bs((float) $paquete->domicilio_monto)
                : 'a convenir';

            $this->izqDer('Entrega a domicilio', $monto);
            // En la puerta no se cobra: el domicilio y el almacenaje se pagan antes, juntos, por QR
            $this->parrafo('Los paga el destinatario por adelantado con QR.');
        } else {
            $this->parrafo('Lo paga el destinatario al retirar.');
        }

        $this->linea();

        $this->centrado('CODIGO DE RETIRO');

        $this->p->setJustification(Printer::JUSTIFY_CENTER);
        $this->p->setEmphasis(true);
        $this->p->setTextSize(2, 2);
        $this->p->text($paquete->codigo . "\n");
        $this->p->setTextSize(1, 1);
        $this->p->setEmphasis(false);
        $this->p->qrCode($paquete->codigo, Printer::QR_ECLEVEL_M, 6);
        $this->p->setJustification(Printer::JUSTIFY_LEFT);

        $this->parrafo('El destinatario debe presentar este código y su número de celular.');
    }

    /**
     * El QR de su enlace privado (App\Services\EnlaceVendedor), donde ve cómo van todos sus paquetes. Lo aprobó
     * Franz el 18 de noviembre. Si algo falla, el ticket sale igual, sin él.
     */
    private function enlaceVendedor(Package $primero): void
    {
        try {
            $vendedor = Vendedor::delPaquete($primero);
        } catch (\Throwable $e) {
            report($e);

            return;
        }

        if ($vendedor === null) {
            return;
        }

        $this->linea();
        $this->centrado('VEA COMO VAN SUS PAQUETES', true);
        $this->parrafo('Escanee este código con su celular: ahí están todos los paquetes que nos deja. Es solo para usted.');
        $this->p->setJustification(Printer::JUSTIFY_CENTER);
        $this->p->qrCode($vendedor->url(), Printer::QR_ECLEVEL_M, 6);
        $this->p->setJustification(Printer::JUSTIFY_LEFT);
        $this->linea();
    }

    /** Varios paquetes en un mismo recibo: lista compacta con todos los códigos. */
    private function detalleVarios(Collection $paquetes): void
    {
        foreach ($paquetes->values() as $i => $paquete) {
            $numero = $i + 1;

            $this->izqDer(
                "{$numero}) {$paquete->destinatario_nombre}",
                $this->bs((float) $paquete->costo_almacenaje)
            );

            $bultos = (int) $paquete->bultos;
            $this->parrafo(
                $paquete->descripcion . ' (' . $bultos . ' bulto' . ($bultos > 1 ? 's' : '') . ')',
                '   '
            );

            $extras = $this->extras($paquete);
            if ($extras !== '') {
                $this->parrafo($extras, '   ');
            }

            $this->p->setEmphasis(true);
            $this->p->text('   CODIGO: ' . $paquete->codigo . "\n");
            $this->p->setEmphasis(false);

            if ($i < $paquetes->count() - 1) {
                $this->p->text("\n");
            }
        }

        $this->linea();
        $this->parrafo('Almacenaje (monto a la derecha, por ' . config('encarbox.periodo_dias') . ' dias): lo paga cada destinatario al retirar.');

        if ($paquetes->contains(fn (Package $paquete): bool => (bool) $paquete->domicilio)) {
            $this->parrafo('Los domicilios se pagan por adelantado con QR.');
        }

        $this->parrafo('Cada destinatario debe presentar su código y su número de celular.');
    }

    private function pie(Package $primero): void
    {
        $this->linea();

        $periodo = config('encarbox.periodo_dias');
        $this->parrafo("La tarifa cubre {$periodo} días de almacenaje.");

        foreach (config('encarbox.terminos', []) as $linea) {
            $this->parrafo($linea);
        }

        $this->enlaceVendedor($primero);

        $this->p->text('Atendido por: ' . ($primero->registradoPor?->name ?? '-') . "\n");
        $this->centrado('Gracias por confiar en Encarbox');

        $this->p->feed(2);
        $this->p->cut();
    }

    private function comprobanteEntrega(Package $paquete): void
    {
        $paquete->loadMissing('entregadoPor');

        $costo = (float) $paquete->costo_almacenaje;
        $almacenaje = (float) $paquete->recargo_cobrado; // almacenaje total cobrado al retirar
        $domicilio = $paquete->domicilio ? (float) $paquete->domicilio_monto : 0.0;
        $total = $almacenaje + $domicilio;

        $periodo = max(1, (int) config('encarbox.periodo_dias'));
        $periodos = max(1, (int) ceil(((int) $paquete->dias_almacenaje) / $periodo));

        $this->encabezado();

        $this->centrado('COMPROBANTE DE ENTREGA', true);
        $this->izqDer('Fecha', ($paquete->fecha_entrega ?? now())->format('d/m/Y H:i'));
        $this->linea();

        $this->izqDer('Paquete #' . str_pad((string) $paquete->id, 4, '0', STR_PAD_LEFT), $paquete->codigo);
        $this->parrafo('Destinatario: ' . $paquete->destinatario_nombre);

        $retiro = $paquete->retirado_por ?: $paquete->destinatario_nombre;
        if ($paquete->retirado_por_ci) {
            $retiro .= ' (CI ' . $paquete->retirado_por_ci . ')';
        }
        $this->parrafo('Retiro: ' . $retiro);

        if ($paquete->domicilio) {
            $this->parrafo('Domicilio: ' . ($paquete->domicilio_direccion ?: '-'));

            if ($paquete->domicilio_repartidor) {
                $this->parrafo('Lo llevo: ' . $paquete->domicilio_repartidor);
            }
        }

        $this->linea();

        $this->izqDer('Ingreso: ' . $paquete->created_at->format('d/m/Y'), 'Dias: ' . (int) $paquete->dias_almacenaje);
        $this->izqDer('Almacenaje (' . $periodos . ' x ' . $this->bs($costo) . ')', $this->bs($almacenaje));

        if (abs($almacenaje - ($periodos * $costo)) > 0.001) {
            $this->parrafo('(monto ajustado)');
        }

        if ($domicilio > 0) {
            $this->izqDer('Entrega a domicilio', $this->bs($domicilio));
        }

        $this->linea();

        $this->p->setEmphasis(true);
        $this->izqDer('TOTAL COBRADO', $this->bs($total));
        $this->p->setEmphasis(false);

        if ($paquete->metodo_pago_entrega) {
            $this->p->text('Pago: ' . (PackageResource::METODOS_PAGO[$paquete->metodo_pago_entrega] ?? $paquete->metodo_pago_entrega) . "\n");
        }

        $this->linea();
        $this->p->text('Entregado por: ' . ($paquete->entregadoPor?->name ?? '-') . "\n");
        $this->centrado('Gracias por confiar en Encarbox');

        $this->p->feed(2);
        $this->p->cut();
    }
    // ------------------------------------------------------------------
    // TALÓN PARA PEGAR EN EL PAQUETE
    // (sin código de retiro, celulares ni costos; el QR lleva la referencia)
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

        $ruta = $this->imagenTalon($paquete, $bulto, $bultos, $regular, $negrita);

        try {
            $this->p->setJustification(Printer::JUSTIFY_LEFT);
            $this->p->bitImage(EscposImage::load($ruta, false));
        } finally {
            @unlink($ruta);
        }

        $this->p->feed(2);
        $this->p->cut();
    }

    /** Dibuja el talón (casillero grande + QR + datos) y devuelve la ruta del PNG temporal. */
    private function imagenTalon(Package $paquete, int $bulto, int $bultos, string $regular, string $negrita): string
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
        $casillero = trim((string) $paquete->ubicacion);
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
        $this->escribir($img, 'CASILLERO', $m, $y + 20, 20, $regular, $negro);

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
        $y += 30;

        if ($extras !== '') {
            $this->escribir($img, $extras, $m, $y + 24, 26, $negrita, $negro);
        }

        $ruta = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'talon_' . uniqid() . '.png';
        imagepng($img, $ruta);
        imagedestroy($img);

        return $ruta;
    }

    /** Talón solo de texto (plan B, sin QR). */
    private function talonTexto(Package $paquete, int $bulto, int $bultos): void
    {
        $this->p->setJustification(Printer::JUSTIFY_CENTER);
        $this->p->setEmphasis(true);
        $this->p->text('PAQUETE #' . str_pad((string) $paquete->id, 4, '0', STR_PAD_LEFT) . "\n");
        $this->p->setEmphasis(false);
        $this->p->text("CASILLERO\n");
        $this->p->setEmphasis(true);
        $this->p->setTextSize(3, 3);
        $this->p->text(($paquete->ubicacion ?: '-') . "\n");
        $this->p->setTextSize(1, 1);
        $this->p->setEmphasis(false);
        $this->p->setJustification(Printer::JUSTIFY_LEFT);

        $this->linea();
        $this->parrafo('Contiene: ' . $this->descripcionDelBulto($paquete, $bulto, $bultos));
        $this->parrafo('Para: ' . $paquete->destinatario_nombre);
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

    /** Texto largo partido en varias líneas. */
    private function parrafo(string $texto, string $sangria = ''): void
    {
        $ancho = self::ANCHO - mb_strlen($sangria);

        foreach (explode("\n", wordwrap($texto, $ancho, "\n", false)) as $linea) {
            $this->p->text($sangria . $linea . "\n");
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

            if (!$fila || (int) ($fila['n'] ?? 0) === 0) {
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