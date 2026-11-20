<?php

namespace App\Services;

use App\Models\Package;
use App\Models\User;
use App\Support\Domicilio;
use App\Support\EstadoDomicilio;
use App\Support\Ruta;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DocumentoPdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * La lista de entregas a domicilio de un día, en PDF, para imprimir: quien recibe anota su
 * nombre y su carnet y firma en la fila de su paquete. Queda como constancia en papel.
 *
 * Lleva los paquetes que el mapa pone en la ruta (los ya pagados: "Por entregar" y "En ruta")
 * y en el mismo orden: recién impresa, la fila 3 del papel es la parada 3 del celular.
 * Después el mapa vuelve a numerar lo que falta a medida que se entrega; el papel queda
 * como estaba la ruta al imprimirlo (por eso lleva la hora al pie).
 * Sale una lista por repartidor. Solo lee: no cambia nada en la base.
 */
class ListaEntregas
{
    private const ZONA_HORARIA = 'America/La_Paz';

    /** El mismo tope que usa el mapa. */
    private const MAXIMO = 300;

    private const SIN_REPARTIDOR = 'Sin repartidor';

    /** La fecha pedida si es válida (2026-11-13); si no, hoy. */
    public static function fecha(mixed $fecha): string
    {
        $valida = is_string($fecha)
            && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $fecha, $partes) === 1
            && checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1]);

        return $valida ? $fecha : now(self::ZONA_HORARIA)->toDateString();
    }

    /**
     * Las listas de un día, una por repartidor, cada una con sus paquetes en el orden de su ruta.
     * $repartidor es el filtro del mapa: vacío (todos), "sin" (sin repartidor) o el número del usuario.
     *
     * @return Collection<int, array{repartidor: string, asignada: bool, paquetes: Collection<int, Package>, bultos: int}>
     */
    public static function listas(string $fecha, ?string $repartidor = null): Collection
    {
        return self::paquetes($fecha, $repartidor)
            // Sin repartidor, el número es 0
            ->groupBy(fn (Package $p) => (int) $p->domicilio_repartidor_id)
            ->map(fn (Collection $grupo, int $id) => [
                'repartidor' => $id === 0 ? self::SIN_REPARTIDOR : self::nombreRepartidor($grupo->first()),
                'asignada' => $id !== 0,
                'paquetes' => self::enOrdenDeRuta($grupo),
                'bultos' => (int) $grupo->sum(fn (Package $p) => max(1, (int) $p->bultos)),
            ])
            // Por nombre; lo que no tiene repartidor va al final
            ->sortBy(fn (array $lista) => ($lista['asignada'] ? '0' : '1') . Str::lower(Str::ascii($lista['repartidor'])))
            ->values();
    }

    /** El PDF, en hoja carta acostada: así entran las columnas para escribir y firmar. */
    public static function pdf(string $fecha, ?string $repartidor = null): DocumentoPdf
    {
        $listas = self::listas($fecha, $repartidor);
        $ahora = now(self::ZONA_HORARIA);

        $pdf = Pdf::loadView('pdf.lista-entregas', [
            'listas' => $listas,
            'dia' => Str::ucfirst(Carbon::parse($fecha, self::ZONA_HORARIA)->locale('es')->isoFormat('dddd D [de] MMMM [de] YYYY')),
            'generada' => Domicilio::fechaLegible($ahora) . ' a las ' . $ahora->format('H:i'),
            // Solo se usa cuando no hay nada que entregar: dice de quién se pidió la lista
            'pedido' => self::nombreDelFiltro($repartidor),
            'negocio' => config('encarbox.negocio'),
        ])->setPaper('letter', 'landscape');

        // "Hoja 1 de 2" va solo cuando el PDF es de un repartidor. Con varios, la cuenta
        // seguiría de largo de una lista a la otra y parecería que faltan hojas.
        if ($listas->count() <= 1) {
            self::numerarHojas($pdf);
        }

        return $pdf;
    }

    public static function nombreArchivo(string $fecha): string
    {
        return 'Encarbox-entregas-' . $fecha . '.pdf';
    }

    /** El número del adhesivo pegado en el paquete: "#0457". */
    public static function numero(Package $paquete): string
    {
        return '#' . str_pad((string) $paquete->id, 4, '0', STR_PAD_LEFT);
    }

    /** ¿Tiene ubicación en el mapa? Sin ella no es una parada numerada de la ruta. */
    public static function ubicado(Package $paquete): bool
    {
        return $paquete->domicilio_lat !== null && $paquete->domicilio_lng !== null;
    }

    /**
     * Los paquetes a domicilio ya pagados que toca entregar ese día. Es la regla de
     * MapaDomicilios::cargar() para lo que va en la ruta: los de esa fecha; hoy, además, los
     * que quedaron de días anteriores; y de hoy en adelante, los que no tienen fecha.
     * Si esa regla cambia en el mapa, hay que cambiarla aquí.
     */
    private static function paquetes(string $fecha, ?string $repartidor): Collection
    {
        $hoy = now(self::ZONA_HORARIA)->toDateString();

        return Package::query()
            ->with('repartidor:id,name')
            ->where('domicilio', true)
            ->where('estado', '!=', 'entregado')
            ->whereIn('domicilio_estado', EstadoDomicilio::EN_RUTA)
            ->where(function (Builder $q) use ($fecha, $hoy) {
                $q->whereDate('domicilio_fecha', $fecha);

                if ($fecha >= $hoy) {
                    $q->orWhereNull('domicilio_fecha');
                }

                if ($fecha === $hoy) {
                    $q->orWhereDate('domicilio_fecha', '<', $hoy);
                }
            })
            ->when($repartidor === 'sin', fn (Builder $q) => $q->whereNull('domicilio_repartidor_id'))
            ->when(ctype_digit((string) $repartidor), fn (Builder $q) => $q->where('domicilio_repartidor_id', (int) $repartidor))
            ->orderBy('id')
            ->limit(self::MAXIMO)
            ->get();
    }

    /**
     * Primero los que tienen ubicación, en el orden de la ruta que sale de la oficina (el del
     * mapa). Al final, los que no tienen ubicación: el mapa no les da número de parada.
     */
    private static function enOrdenDeRuta(Collection $paquetes): Collection
    {
        [$ubicados, $sinUbicacion] = $paquetes->values()->partition(fn (Package $p) => self::ubicado($p));
        $ubicados = $ubicados->values();

        $oficina = config('encarbox.oficina');
        $orden = Ruta::ordenar(
            $ubicados->map(fn (Package $p) => [(float) $p->domicilio_lat, (float) $p->domicilio_lng])->all(),
            (float) $oficina['lat'],
            (float) $oficina['lng'],
        );

        return collect($orden)
            ->map(fn (int $posicion) => $ubicados[$posicion])
            ->concat($sinUbicacion)
            ->values();
    }

    /** El nombre actual del usuario; si ya no existe, el que quedó anotado en el paquete. */
    private static function nombreRepartidor(Package $paquete): string
    {
        return ($paquete->repartidor?->name ?? $paquete->domicilio_repartidor) ?: 'Repartidor sin nombre';
    }

    private static function nombreDelFiltro(?string $repartidor): ?string
    {
        if ($repartidor === 'sin') {
            return self::SIN_REPARTIDOR;
        }

        return ctype_digit((string) $repartidor) ? User::find((int) $repartidor)?->name : null;
    }

    /** Escribe "Hoja 1 de 2" al pie de cada hoja, a la derecha, en la línea del pie. */
    private static function numerarHojas(DocumentoPdf $pdf): void
    {
        $pdf->render();

        $dompdf = $pdf->getDomPDF();
        $lienzo = $dompdf->getCanvas();
        $fuente = $dompdf->getFontMetrics()->getFont('Helvetica');
        $cuerpo = 6.4;

        // Se alinea a la derecha midiendo un texto de ejemplo: el real se arma hoja por hoja
        $ancho = $dompdf->getFontMetrics()->getTextWidth('Hoja 1 de 1', $fuente, $cuerpo);

        // Medidas en puntos: 28,5 es el margen derecho de la hoja y 28,6 la altura de la línea del pie
        $lienzo->page_text(
            $lienzo->get_width() - 28.5 - $ancho,
            $lienzo->get_height() - 28.6,
            'Hoja {PAGE_NUM} de {PAGE_COUNT}',
            $fuente,
            $cuerpo,
            [0.29, 0.345, 0.522],
        );
    }
}
