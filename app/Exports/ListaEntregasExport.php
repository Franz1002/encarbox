<?php

namespace App\Exports;

use App\Models\Package;
use App\Services\ListaEntregas;
use App\Services\TarifaDomicilio;
use App\Support\EstadoDomicilio;
use App\Support\Telefono;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * La lista de entregas a domicilio de un día, en Excel (23 de noviembre, a pedido de Franz): lo mismo que la lista
 * para firmar (ListaEntregas: los mismos paquetes, en el mismo orden de la ruta), una hoja por repartidor, sin las
 * columnas para firmar y con lo que sirve para revisar o archivar: el código, la distancia, el monto, el estado y el
 * casillero. Solo lee: no cambia nada en la base.
 */
class ListaEntregasExport implements WithMultipleSheets
{
    public const ENCABEZADOS = [
        'N.º', 'Paquete', 'Código', 'Destinatario', 'Celular', 'Dirección y referencia',
        'Km por calle', 'Domicilio (Bs)', 'Estado', 'Casillero',
    ];

    public function __construct(private string $fecha, private ?string $repartidor = null)
    {
    }

    public function sheets(): array
    {
        $listas = ListaEntregas::listas($this->fecha, $this->repartidor);

        // Sin nada que entregar, una hoja vacía con sus títulos: un archivo sin hojas no se abre
        if ($listas->isEmpty()) {
            return [new HojaTabla('Sin entregas', self::ENCABEZADOS, [])];
        }

        $usados = [];

        return $listas->map(function (array $lista) use (&$usados) {
            return new HojaTabla(
                self::nombreDeHoja($lista['repartidor'], $usados),
                self::ENCABEZADOS,
                $lista['paquetes']->values()->map(fn (Package $p, int $i) => self::fila($p, $i + 1))->all(),
                // El celular como número entero, sin decimales ni notación científica
                ['E' => '0', 'G' => '0.0', 'H' => '#,##0.00'],
            );
        })->all();
    }

    /** Una fila: la parada (vacía si no tiene ubicación: en el mapa no lleva número), el paquete y su entrega. */
    public static function fila(Package $p, int $orden): array
    {
        $ubicado = ListaEntregas::ubicado($p);
        // La distancia guardada (o la estimada): nunca se piden rutas para armar una lista
        $km = $ubicado ? TarifaDomicilio::sugerir((float) $p->domicilio_lat, (float) $p->domicilio_lng)['km_calle'] : null;
        $direccion = trim(preg_replace('/\s+/', ' ', (string) $p->domicilio_direccion));

        return [
            $ubicado ? $orden : null,
            ListaEntregas::numero($p),
            $p->codigo,
            (string) $p->destinatario_nombre,
            // Como texto: Excel no le quita nada ni lo escribe como número grande
            Telefono::corto($p->destinatario_telefono),
            $direccion !== '' ? $direccion : ($ubicado ? 'Sin dirección escrita: tiene la ubicación en el mapa' : 'Sin ubicación en el mapa'),
            $km,
            $p->domicilio_monto !== null ? (float) $p->domicilio_monto : null,
            EstadoDomicilio::ESTADOS[EstadoDomicilio::de($p)][0] ?? '',
            (string) $p->ubicacion,
        ];
    }

    /**
     * El nombre de la pestaña: el del repartidor, sin lo que Excel no acepta ( \ / ? * [ ] : ) y de hasta 31 letras.
     * Dos repartidores con el mismo nombre no pueden tener la misma pestaña: el segundo lleva "(2)".
     */
    public static function nombreDeHoja(string $nombre, array &$usados): string
    {
        $base = Str::limit(trim(preg_replace('/\s+/', ' ', preg_replace('/[\\\\\/?*\[\]:]+/', ' ', $nombre))) ?: 'Repartidor', 26, '');
        $hoja = $base;

        for ($n = 2; in_array(mb_strtolower($hoja), $usados, true); $n++) {
            $hoja = $base . " ({$n})";
        }

        $usados[] = mb_strtolower($hoja);

        return $hoja;
    }
}
