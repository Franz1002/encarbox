<?php

namespace App\Services;

use App\Models\Bitacora;
use App\Models\Movimiento;
use App\Models\Package;
use App\Models\User;
use App\Support\Domicilio;
use App\Support\Permisos;
use App\Support\Telefono;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * «Enviado a otro lugar» (22 de diciembre, a pedido de Franz, 1A y 2A): un paquete que se despacha por una flota o una
 * encomienda a Quillacollo (mientras no abra) o a otro departamento. Vino una señora a preguntar por uno que se había
 * mandado así, y no había ningún registro.
 *
 * Es solo la constancia: a dónde fue, con quién, la guía, el día y quién lo mandó. Al destinatario no se le avisa nada, no
 * ocupa casillero y no espera en la oficina. No es un traslado entre sucursales (App\Services\Traslados): allá nadie de
 * Encarbox lo recibe.
 *
 * De dos formas: al registrarlo (la casilla «Se envía a otro lugar» de cada paquete), sin costo; o después, si ya esperaba
 * aquí («Enviar a otro lugar», en Paquetes), con el almacenaje que deba, que se puede dejar sin cobro.
 */
final class EnvioAOtroLugar
{
    public const ESTADO = 'enviado';

    public const MAX_LUGAR = 80;

    public const MAX_GUIA = 40;

    /** A dónde se manda casi siempre, para no escribirlo. Se puede escribir cualquier otro. */
    public const LUGARES = ['Quillacollo', 'La Paz', 'Santa Cruz', 'Oruro', 'Potosí', 'Sucre', 'Tarija', 'Trinidad', 'Cobija'];

    /**
     * ¿Se puede enviar? Espera en la oficina, sin domicilio, y quien lo pide registra paquetes (admin y caja). Ni una
     * devolución que le guardamos a la vendedora, ni uno al que hay que devolverle el domicilio que pagó: esa plata está en
     * la caja de aquí.
     */
    public static function puede(Package $paquete, ?User $quien = null): bool
    {
        return $paquete->estado === 'pendiente'
            && ! $paquete->domicilio
            && ! $paquete->devolucion_vendedora
            && DevolucionDomicilio::pendiente($paquete) === null
            && Permisos::puede(Permisos::REGISTRAR, $quien);
    }

    /** El almacenaje que se propone cobrar: lo que falta pagar, o nada si llegó hoy mismo. */
    public static function porCobrar(Package $paquete): float
    {
        return $paquete->diasEnOficina() === 0 && $paquete->diasAlmacenaje() === 0 ? 0.0 : DevolucionRemitente::porCobrar($paquete);
    }

    /**
     * Lo envía: revisa y cambia en una sola consulta (si otra persona lo entregó mientras tanto, no cambia nada y devuelve
     * false). Con cobro, entra a la caja como almacenaje. Queda en la bitácora. Libera su casillero solo.
     *
     * @param  array{a?: mixed, con?: mixed, guia?: mixed, el?: mixed}  $envio
     */
    public static function enviar(Package $paquete, User $quien, array $envio, float $cobro = 0.0, ?string $metodo = null): bool
    {
        $datos = self::datos($envio);
        $cobro = round(max(0.0, $cobro), 2);

        if ($cobro > 0 && ! in_array($metodo, ['efectivo', 'qr'], true)) {
            throw new InvalidArgumentException('Elige cómo pagó.');
        }

        if (! self::puede($paquete, $quien)) {
            return false;
        }

        $calculado = DevolucionRemitente::porCobrar($paquete);
        $adelantado = round((float) $paquete->almacenaje_pagado, 2);
        $dias = $paquete->diasAlmacenaje();

        return DB::transaction(function () use ($paquete, $quien, $datos, $cobro, $metodo, $calculado, $adelantado, $dias): bool {
            $otroMonto = abs($cobro - $calculado) > 0.001;
            $cambiados = Package::query()
                ->whereKey($paquete->getKey())
                ->where('estado', 'pendiente')
                ->where('domicilio', false)
                ->update(self::columnas($datos, $quien) + [
                    'enviado_cobro' => $cobro,
                    'enviado_metodo' => $cobro > 0 ? $metodo : null,
                    'dias_almacenaje' => $dias,
                    'recargo_calculado' => round($calculado + $adelantado, 2),
                    'recargo_cobrado' => round($cobro + $adelantado, 2),
                    'recargo_motivo' => $otroMonto ? 'Enviado a ' . $datos['enviado_a'] : null,
                    'metodo_pago_entrega' => $cobro > 0 ? $metodo : null,
                ]);

            if ($cambiados === 0) {
                return false;
            }

            if ($cobro > 0) {
                Movimiento::create([
                    'tipo' => 'registro',
                    'package_id' => $paquete->id,
                    'codigo' => $paquete->codigo,
                    'lote' => $paquete->lote,
                    'monto' => $cobro,
                    'metodo' => $metodo,
                    'user_id' => $quien->getKey(),
                    'concepto' => 'Almacenaje de un paquete enviado a ' . $datos['enviado_a'] . ' (' . ($dias === 1 ? '1 día' : "{$dias} días") . ')',
                    'calculado' => $calculado,
                    'modificado' => $otroMonto,
                    'nota' => $otroMonto ? 'Enviado a otro lugar' : null,
                ]);
            }

            $paquete->refresh();
            self::anotar($paquete, DevolucionRemitente::textoCobro($cobro, $cobro > 0 ? $metodo : null, $calculado));

            return true;
        });
    }

    /**
     * Al registrar, uno marcado «Se envía a otro lugar»: nace enviado, sin costo ni casillero. Va dentro de la transacción
     * del registro (CreatePackage), con el paquete recién creado.
     */
    public static function alRegistrar(Package $paquete, User $quien, array $envio): void
    {
        $paquete->forceFill(self::columnas(self::datos($envio), $quien) + [
            'enviado_cobro' => 0,
            'costo_almacenaje' => 0,
            'ubicacion' => null,
            'dias_almacenaje' => 0,
            'recargo_calculado' => 0,
            'recargo_cobrado' => 0,
        ])->save();
        self::anotar($paquete, 'Sin cobro: se envió al registrarlo');
    }

    /**
     * Lo escrito, limpio y revisado.
     *
     * @return array{enviado_a: string, enviado_con: ?string, enviado_guia: ?string, enviado_el: string}
     */
    private static function datos(array $envio): array
    {
        $limpio = fn (string $cual, int $largo): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', is_scalar($envio[$cual] ?? null) ? (string) $envio[$cual] : '')), 0, $largo);
        $lugar = $limpio('a', self::MAX_LUGAR);

        if ($lugar === '') {
            throw new InvalidArgumentException('Escribe a dónde se envía.');
        }

        try {
            $dia = filled($envio['el'] ?? null) ? CarbonImmutable::parse((string) $envio['el'])->startOfDay() : CarbonImmutable::now()->startOfDay();
        } catch (\Throwable) {
            throw new InvalidArgumentException('Elige qué día salió.');
        }

        if ($dia->isAfter(now()->startOfDay())) {
            throw new InvalidArgumentException('El día en que salió no puede ser después de hoy.');
        }

        return [
            'enviado_a' => mb_strtoupper(mb_substr($lugar, 0, 1)) . mb_substr($lugar, 1),
            'enviado_con' => $limpio('con', self::MAX_LUGAR) ?: null,
            'enviado_guia' => $limpio('guia', self::MAX_GUIA) ?: null,
            'enviado_el' => $dia->toDateString(),
        ];
    }

    /**
     * Cuándo y quién van también en los datos de la entrega, como en una devolución: así los días dejan de contar y la lista
     * de Entregados lo ordena con los demás. No cuenta como entrega: lo que cuenta entregas pide «entregado».
     */
    private static function columnas(array $datos, User $quien): array
    {
        return $datos + [
            'estado' => self::ESTADO,
            'enviado_por' => $quien->getKey(),
            'fecha_entrega' => now(),
            'entregado_por' => $quien->getKey(),
            'retirado_por' => $datos['enviado_con'] ?? 'Enviado a ' . $datos['enviado_a'],
        ];
    }

    private static function anotar(Package $paquete, string $cobro): void
    {
        Bitacora::anotar('paquetes', 'Envió a ' . $paquete->enviado_a . ' el paquete ' . $paquete->codigo, $paquete, [
            Bitacora::dato('Destinatario', $paquete->destinatario_nombre),
            Bitacora::dato('Remitente', trim($paquete->remitente_nombre . ' · ' . Telefono::corto($paquete->remitente_telefono), ' ·')),
            Bitacora::dato('Con', $paquete->enviado_con),
            Bitacora::dato('Guía', $paquete->enviado_guia),
            Bitacora::dato('Salió', $paquete->enviado_el ? Domicilio::fechaLegible($paquete->enviado_el) : null),
            Bitacora::dato('Almacenaje', $cobro),
        ]);
    }

    public static function enviado(Package $paquete): bool
    {
        return $paquete->estado === self::ESTADO;
    }

    /** «Enviado a Oruro» */
    public static function etiqueta(Package $paquete): string
    {
        return 'Enviado a ' . ($paquete->enviado_a ?: 'otro lugar');
    }

    /** «Se envió a Oruro el 22 de diciembre, con Flota Azul (guía 12345).» Para el personal, la vendedora y el cliente. */
    public static function resumen(Package $paquete): string
    {
        return 'Se envió a ' . ($paquete->enviado_a ?: 'otro lugar')
            . ($paquete->enviado_el ? ' el ' . Domicilio::fechaLegible($paquete->enviado_el) : '')
            . ($paquete->enviado_con ? ', con ' . $paquete->enviado_con : '')
            . ($paquete->enviado_guia ? ' (guía ' . $paquete->enviado_guia . ')' : '') . '.';
    }

    /** Los que se ofrecen al escribir: los de siempre y los que ya se usaron, sin repetir. */
    public static function lugares(): array
    {
        return self::usados('enviado_a', self::LUGARES);
    }

    /** Las flotas y encomiendas que ya se usaron. */
    public static function transportes(): array
    {
        return self::usados('enviado_con', []);
    }

    private static function usados(string $columna, array $primero): array
    {
        $usados = Package::query()->withoutGlobalScope(Package::FILTRO_SUCURSAL)->where('estado', self::ESTADO)->whereNotNull($columna)
            ->toBase()->select($columna)->selectRaw('MAX(id) as ultimo')->groupBy($columna)->orderByDesc('ultimo')->limit(20)->pluck($columna)->all();

        return collect([...$primero, ...$usados])->unique(fn (string $t): string => mb_strtolower($t))->values()->all();
    }
}
