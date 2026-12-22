<?php

namespace App\Services;

use App\Models\Package;
use App\Support\Domicilio;
use App\Support\EstadoDomicilio;
use App\Support\Telefono;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * La lista para trabajar sin internet (4 de diciembre, a pedido de Franz: «¿qué pasa si se nos va el internet o se cae el
 * hosting?»). La ventana de la impresora de la PC de la oficina (ImpresionAtender) la pide cada 5 minutos y la guarda
 * como una página que se abre sin internet: con ella se puede seguir entregando en la oficina aunque el sistema no
 * responda (se busca el paquete, se compara el celular, se ve su casillero y cuánto cobrar).
 *
 * Solo los paquetes que esperan, con lo justo para entregarlos. Lleva celulares y nombres de clientes: viaja con la
 * misma clave que los tickets (IMPRESION_TOKEN) y se guarda en la PC de la oficina, fuera de la carpeta pública.
 */
final class Contingencia
{
    /** Cada cuánto la pide la ventana de la oficina. */
    public const SEGUNDOS_ENTRE_BAJADAS = 300;

    /** Para cuántos días se dice cuánto cobrar: el corte puede durar más que hoy. */
    public const DIAS_DE_COBRO = 7;

    /** Dónde la guarda la PC de la oficina (dentro de storage/app). */
    public const ARCHIVO = 'contingencia/encarbox-sin-internet.html';

    /** Cuándo la bajó la PC por última vez (para la página «Impresora»). */
    private const ULTIMA_BAJADA = 'contingencia.ultima_bajada';

    /**
     * Lo que se manda a la PC de la oficina.
     *
     * @return array{generada: string, dias: list<string>, paquetes: list<array<string, mixed>>}
     */
    public static function lista(?CarbonInterface $ahora = null): array
    {
        $ahora = Carbon::instance($ahora ?? now());
        $dias = collect(range(0, self::DIAS_DE_COBRO - 1))->map(fn (int $i) => $ahora->copy()->addDays($i)->startOfDay());

        $paquetes = Package::query()
            ->where('estado', 'pendiente')
            ->orderBy('id')
            ->get()
            ->map(fn (Package $p): array => [
                'talon' => $p->id,
                'codigo' => (string) $p->codigo,
                'nombre' => trim((string) $p->destinatario_nombre),
                'celular' => Telefono::corto($p->destinatario_telefono),
                'remitente' => trim((string) $p->remitente_nombre),
                'casillero' => (string) ($p->ubicacion ?? ''),
                'bultos' => max(1, (int) $p->bultos),
                'descripcion' => trim((string) $p->descripcion),
                'recibido' => Domicilio::fechaLegible($p->enOficinaDesde()),
                // Lo mismo que «A cobrar hoy», para cada uno de los próximos días (fecha → Bs)
                'cobrar' => $dias->mapWithKeys(fn (CarbonInterface $dia) => [
                    $dia->toDateString() => max(0.0, round(
                        Package::periodosEntre($p->almacenajeDesde(), $dia) * (float) $p->costo_almacenaje - (float) $p->almacenaje_pagado,
                        2,
                    )),
                ])->all(),
                'notas' => self::notas($p),
            ])
            ->values()
            ->all();

        return [
            'generada' => $ahora->toIso8601String(),
            'dias' => $dias->map->toDateString()->all(),
            'paquetes' => $paquetes,
        ];
    }

    /** Lo que hay que saber al entregarlo sin el sistema. */
    private static function notas(Package $p): array
    {
        $notas = [];

        if ($p->domicilio) {
            $estado = EstadoDomicilio::de($p);

            $notas[] = match (true) {
                $estado === 'en_ruta' => 'Salió con el repartidor: no está en la oficina.',
                CobroDomicilio::pagado($p) => 'Tiene el domicilio pagado. Si viene a recogerlo, anota que hay que devolverle lo del domicilio.',
                default => 'Pidió domicilio (todavía sin pagar). Si viene a recogerlo, entrégaselo y anota que se quita el domicilio.',
            };
        }

        if (($devolver = DevolucionDomicilio::pendiente($p)) !== null) {
            $notas[] = 'Devolverle ' . CobroDomicilio::bs($devolver) . ' del domicilio que pagó.';
        }

        if (PagoRemitente::pagado($p)) {
            $notas[] = 'El remitente pagó el almacenaje al dejarlo.';
        }

        return $notas;
    }

    /** La página que se abre sin internet, con la lista adentro. */
    public static function pagina(array $lista): string
    {
        return view('contingencia.lista', [
            'lista' => $lista,
            'generada' => Carbon::parse($lista['generada'])->setTimezone(config('app.timezone')),
            'sitio' => config('encarbox.sitio'),
        ])->render();
    }

    /** La anota el servidor cada vez que la PC de la oficina la baja. */
    public static function anotarBajada(): void
    {
        Cache::put(self::ULTIMA_BAJADA, now()->timestamp, now()->addDays(8));
    }

    /** Cuándo la bajó la PC de la oficina por última vez, o null. */
    public static function ultimaBajada(): ?Carbon
    {
        $marca = Cache::get(self::ULTIMA_BAJADA);

        return is_numeric($marca) ? Carbon::createFromTimestamp((int) $marca, config('app.timezone')) : null;
    }
}
