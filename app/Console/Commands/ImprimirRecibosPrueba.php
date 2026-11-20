<?php

namespace App\Console\Commands;

use App\Models\Package;
use App\Models\User;
use App\Services\ColaImpresion;
use App\Services\TicketTermico;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Recibos del remitente de ejemplo, para ver en el papel cómo salen (lo pidió Franz el 20 de noviembre, con el diseño
 * de dos formas). Los paquetes son inventados y no se guardan: no cuentan en la caja ni en la numeración, y en el
 * hosting sirve igual (en el hosting todo es de verdad). Dicen «RECIBO PRUEBA» y sus códigos (ENB-PRUE01…) no abren
 * nada en Entregar paquete.
 */
class ImprimirRecibosPrueba extends Command
{
    protected $signature = 'ticket:recibos-prueba
        {cuantos?* : Cuántos paquetes lleva cada recibo, de 1 a 30 (sin nada: 1, 3 y 10)}
        {--sin-pago : Ninguno lo pagó el remitente al dejarlo}';

    protected $description = 'Imprime recibos del remitente de ejemplo, con datos inventados, sin guardar nada';

    private const MAXIMO = 30;

    /** Destinatario, celular, qué es, bultos, tarifa, frágil y cómo llegó. */
    private const EJEMPLOS = [
        ['Juan Rodríguez Pérez', '+59172000111', 'Ropa; Zapatos', 2, 5, false, 'buen_estado'],
        ['Rosa Quispe Mamani', '+59172000222', 'Celular Samsung', 1, 3, true, 'buen_estado'],
        ['Carlos Rojas', '+59172000333', 'Documentos', 1, 3, false, 'golpeado'],
        ['Lucía Vargas Choque', '+59172000444', 'Bolsa de ropa', 1, 3, false, 'buen_estado'],
        ['María de los Ángeles Gutiérrez Mamani', '+59172000555', 'Caja de cosméticos y accesorios', 1, 3, false, 'buen_estado'],
        ['Pedro Mamani', '+59172000666', 'Libros', 1, 3, false, 'buen_estado'],
        ['Ana Choque Flores', '+59172000777', 'Zapatillas', 1, 3, false, 'buen_estado'],
        ['Luis Fernando Fernández Arce', '+59172000888', 'Repuestos de moto', 1, 3, false, 'buen_estado'],
        ['Sofía Rocha', '+59172000999', 'Mochila; Cargador; Audífonos', 3, 3, false, 'buen_estado'],
        ['Juan Daniel Colque Ledezma', '+59172001110', 'Perfume', 1, 3, false, 'buen_estado'],
    ];

    public function handle(): int
    {
        $cuantos = array_map('intval', $this->argument('cuantos') ?: ['1', '3', '10']);

        foreach ($this->argument('cuantos') as $texto) {
            if (! ctype_digit((string) $texto) || (int) $texto < 1 || (int) $texto > self::MAXIMO) {
                $this->error("«{$texto}» no sirve: cada recibo lleva de 1 a " . self::MAXIMO . ' paquetes.');

                return self::FAILURE;
            }
        }

        $conPago = ! $this->option('sin-pago');

        try {
            foreach ($cuantos as $cantidad) {
                TicketTermico::imprimirReciboDePrueba($this->paquetes($cantidad, $conPago), $conPago ? '' : ', sin pago');
            }
        } catch (\Throwable $e) {
            $this->error('No se pudo imprimir: ' . $e->getMessage());

            return self::FAILURE;
        }

        $lista = implode(', ', array_map(fn (int $cantidad): string => $cantidad === 1 ? '1 paquete' : "{$cantidad} paquetes", $cuantos));

        if (! ColaImpresion::activa()) {
            $this->info("Listo: revisa el papel (recibos de {$lista}).");

            return self::SUCCESS;
        }

        // En el hosting el ticket no sale de aquí: lo imprime la PC de la oficina
        $this->info("Los recibos de prueba ({$lista}) quedaron en espera.");
        $this->line(ColaImpresion::oficinaConectada()
            ? 'La PC de la oficina está conectada: tienen que salir en unos segundos.'
            : 'La PC de la oficina no está conectada. Salen cuando ahí se abra la ventana de la impresora.');

        return self::SUCCESS;
    }

    /**
     * Los paquetes del recibo, sin guardar. Con el pago, el remitente pagó el primero (con 1 a 3 paquetes) o el 1, el 4
     * y el 7 (con más): así se ven los dos casos en el mismo recibo.
     */
    private function paquetes(int $cantidad, bool $conPago): Collection
    {
        $atendio = (new User())->forceFill(['name' => 'Prueba']);
        $pagados = $cantidad <= TicketTermico::RECIBO_DETALLADO_HASTA ? [0] : [0, 3, 6];

        return collect(range(0, $cantidad - 1))->map(function (int $i) use ($atendio, $conPago, $pagados): Package {
            [$nombre, $celular, $descripcion, $bultos, $tarifa, $fragil, $llego] = self::EJEMPLOS[$i % count(self::EJEMPLOS)];
            $pago = $conPago && in_array($i, $pagados, true);

            $paquete = (new Package())->forceFill([
                'lote' => 'PRUEBA',
                'codigo' => 'ENB-PRUE' . str_pad((string) ($i + 1), 2, '0', STR_PAD_LEFT),
                'remitente_nombre' => 'Tienda Sol',
                'remitente_telefono' => '+59170000099',
                'destinatario_nombre' => $nombre,
                'destinatario_telefono' => $celular,
                'descripcion' => $descripcion,
                'bultos' => $bultos,
                'costo_almacenaje' => $tarifa,
                'fragil' => $fragil,
                'estado_recepcion' => $llego,
                'domicilio' => false,
                'remitente_pago' => $pago ? $tarifa : null,
                'remitente_pago_metodo' => $pago ? 'efectivo' : null,
                'created_at' => now(),
            ]);

            return $paquete->setRelation('registradoPor', $atendio);
        });
    }
}
