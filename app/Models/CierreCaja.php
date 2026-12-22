<?php

namespace App\Models;

use App\Services\SalidasCaja;
use App\Services\Sucursales;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\HtmlString;

class CierreCaja extends Model
{
    protected $table = 'cierres_caja';

    protected $fillable = [
        'sucursal_id',
        'user_id',
        'user_nombre',
        'desde_id',
        'hasta_id',
        'primer_fecha',
        'ultima_fecha',
        'movimientos',
        'fondo_inicial',
        'efectivo_cobrado',
        'efectivo_esperado',
        'efectivo_contado',
        'diferencia',
        'retiro',
        'fondo_final',
        'qr_esperado',
        'qr_verificado',
        'qr_diferencia',
        'nota',
        'resumen',
    ];

    protected $casts = [
        'primer_fecha' => 'datetime',
        'ultima_fecha' => 'datetime',
        'fondo_inicial' => 'decimal:2',
        'efectivo_cobrado' => 'decimal:2',
        'efectivo_esperado' => 'decimal:2',
        'efectivo_contado' => 'decimal:2',
        'diferencia' => 'decimal:2',
        'retiro' => 'decimal:2',
        'fondo_final' => 'decimal:2',
        'qr_esperado' => 'decimal:2',
        'qr_verificado' => 'decimal:2',
        'qr_diferencia' => 'decimal:2',
        'resumen' => 'array',
    ];

    public const FILTRO_SUCURSAL = 'sucursal';

    protected static function booted(): void
    {
        // Cada oficina ve sus cierres en el panel (V4, parte 4c), con el mismo filtro que los paquetes
        static::addGlobalScope(self::FILTRO_SUCURSAL, function (\Illuminate\Database\Eloquent\Builder $consulta): void {
            if (($sucursal = Sucursales::filtro()) !== null) {
                $consulta->where($consulta->getModel()->qualifyColumn('sucursal_id'), $sucursal);
            }
        });

        static::creating(function (CierreCaja $cierre) {
            // La caja que se cierra (Sucursales::deLaCaja)
            $cierre->sucursal_id ??= Sucursales::deLaCaja() ?? Sucursales::idPrincipal();

            if ($cierre->user_id === null && auth()->check()) {
                $cierre->user_id = auth()->id();
            }

            if ($cierre->user_nombre === null && $cierre->user_id !== null) {
                $cierre->user_nombre = User::whereKey($cierre->user_id)->value('name');
            }
        });

        // Los cierres no se modifican ni se borran
        static::updating(fn () => false);
        static::deleting(fn () => false);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    /**
     * El último cierre de una caja (V4, parte 4c: una por sucursal). Sin decir cuál, la que se mira
     * (Sucursales::deLaCaja). Los números de los movimientos son de todo el libro, pero cada cierre toma solo los de su
     * caja: «desde el último cierre de esta caja».
     */
    public static function ultimo(?int $sucursal = null): ?self
    {
        $sucursal ??= Sucursales::deLaCaja();

        return static::query()->where('sucursal_id', $sucursal)->latest('id')->first();
    }

    /** El último movimiento de esa caja (0 si no tiene). */
    public static function ultimoMovimiento(?int $sucursal = null): int
    {
        return (int) Movimiento::query()->deLaCaja($sucursal ?? Sucursales::deLaCaja())->max('id');
    }

    /** ¿Hay movimientos de esa caja que todavía no pertenecen a ningún cierre? */
    public static function hayPendientes(?int $sucursal = null): bool
    {
        $sucursal ??= Sucursales::deLaCaja();

        return $sucursal !== null && self::ultimoMovimiento($sucursal) > (int) (self::ultimo($sucursal)?->hasta_id ?? 0);
    }

    /** Cantidad de movimientos de esa caja sin cerrar hasta el punto indicado. */
    public static function contarPendientes(int $hastaId, ?int $sucursal = null): int
    {
        $sucursal ??= Sucursales::deLaCaja();
        $desdeId = (int) (self::ultimo($sucursal)?->hasta_id ?? 0);

        return Movimiento::query()->deLaCaja($sucursal)->where('id', '>', $desdeId)->where('id', '<=', $hastaId)->count();
    }

    /**
     * Calcula el cierre para el período (desdeId, hastaId].
     */
    public static function calcular(
        int $desdeId,
        int $hastaId,
        float $fondoInicial,
        float $contado,
        float $retiro,
        ?float $qrVerificado = null,
        ?int $sucursal = null,
    ): array {
        // Solo los de esa caja (V4, parte 4c)
        $movimientos = Movimiento::query()
            ->deLaCaja($sucursal ?? Sucursales::deLaCaja())
            ->where('id', '>', $desdeId)
            ->where('id', '<=', $hastaId);

        $filas = (clone $movimientos)
            // La corrección de un gasto o de un retiro cuenta con lo que corrige (Movimiento::esSalida)
            ->selectRaw('COALESCE(salida, tipo) as que_es, metodo, COUNT(*) as n, SUM(monto) as total')
            ->groupBy('que_es', 'metodo')
            ->get();

        $porTipo = [];

        foreach (array_keys(Movimiento::TIPOS) as $tipo) {
            $porTipo[$tipo] = ['n' => 0, 'efectivo' => 0.0, 'qr' => 0.0];
        }

        foreach ($filas as $fila) {
            $porTipo[$fila->que_es] ??= ['n' => 0, 'efectivo' => 0.0, 'qr' => 0.0];
            $porTipo[$fila->que_es]['n'] += (int) $fila->n;

            if (in_array($fila->metodo, ['efectivo', 'qr'], true)) {
                $porTipo[$fila->que_es][$fila->metodo] += round((float) $fila->total, 2);
            }
        }

        // Las salidas (los gastos y los retiros del día, V4 parte 4c) van aparte de lo cobrado: restan del efectivo que
        // tendría que haber, pero no son un cobro. Vienen en negativo
        $cobros = array_diff_key($porTipo, array_flip(Movimiento::SALIDAS));
        $salidas = array_intersect_key($porTipo, array_flip(Movimiento::SALIDAS));

        $efectivoCobrado = round(array_sum(array_column($cobros, 'efectivo')), 2);
        $salidasEfectivo = round(-array_sum(array_column($salidas, 'efectivo')), 2);
        // Lo que tendría que estar en la cuenta: lo cobrado por QR menos lo que se pagó desde la cuenta
        $qrEsperado = round(array_sum(array_column($porTipo, 'qr')), 2);
        $efectivoEsperado = round($fondoInicial + $efectivoCobrado - $salidasEfectivo, 2);

        return [
            'movimientos' => (int) array_sum(array_column($porTipo, 'n')),
            'primer_fecha' => (clone $movimientos)->min('fecha'),
            'ultima_fecha' => (clone $movimientos)->max('fecha'),
            'fondo_inicial' => round($fondoInicial, 2),
            'efectivo_cobrado' => $efectivoCobrado,
            'salidas' => $salidasEfectivo,
            'efectivo_esperado' => $efectivoEsperado,
            'efectivo_contado' => round($contado, 2),
            'diferencia' => round($contado - $efectivoEsperado, 2),
            'retiro' => round($retiro, 2),
            'fondo_final' => round($contado - $retiro, 2),
            'qr_esperado' => $qrEsperado,
            'qr_verificado' => $qrVerificado !== null ? round($qrVerificado, 2) : null,
            'qr_diferencia' => $qrVerificado !== null ? round($qrVerificado - $qrEsperado, 2) : null,
            'por_tipo' => $porTipo,
            'lista_salidas' => self::listaSalidas($desdeId, $hastaId, $sucursal ?? Sucursales::deLaCaja()),
        ];
    }

    /**
     * Calcula a partir de lo que el cajero escribió en el formulario de cierre.
     */
    public static function calcularDesdeEstado(array $estado): array
    {
        $ultimo = static::ultimo();

        return static::calcular(
            (int) ($ultimo?->hasta_id ?? 0),
            (int) ($estado['hasta_id'] ?? 0),
            $ultimo ? (float) $ultimo->fondo_final : self::numero($estado['fondo_inicial'] ?? 0),
            self::numero($estado['contado'] ?? 0),
            self::numero($estado['retiro'] ?? 0),
            filled($estado['qr_verificado'] ?? null) ? self::numero($estado['qr_verificado']) : null,
        );
    }

    /** Los datos guardados de un cierre, con la misma forma que devuelve calcular(). */
    public function comoCalculo(): array
    {
        return [
            'movimientos' => $this->movimientos,
            'fondo_inicial' => (float) $this->fondo_inicial,
            'efectivo_cobrado' => (float) $this->efectivo_cobrado,
            'salidas' => (float) ($this->resumen['salidas'] ?? 0),
            'efectivo_esperado' => (float) $this->efectivo_esperado,
            'efectivo_contado' => (float) $this->efectivo_contado,
            'diferencia' => (float) $this->diferencia,
            'retiro' => (float) $this->retiro,
            'fondo_final' => (float) $this->fondo_final,
            'qr_esperado' => (float) $this->qr_esperado,
            'qr_verificado' => $this->qr_verificado !== null ? (float) $this->qr_verificado : null,
            'qr_diferencia' => $this->qr_diferencia !== null ? (float) $this->qr_diferencia : null,
            'por_tipo' => $this->resumen['por_tipo'] ?? [],
            // Del libro, que no cambia: también en los cierres de antes
            'lista_salidas' => self::listaSalidas((int) $this->desde_id, (int) $this->hasta_id, (int) $this->sucursal_id),
        ];
    }

    /**
     * Los gastos y retiros de un cierre, uno por uno. Sin forma de pago van las correcciones de un día ya cerrado
     * (App\Services\SalidasCaja::corregir): esa plata no es de este cierre.
     */
    private static function listaSalidas(int $desdeId, int $hastaId, ?int $sucursal): array
    {
        return SalidasCaja::lista(Movimiento::query()
            ->deLaCaja($sucursal)
            ->where('id', '>', $desdeId)
            ->where('id', '<=', $hastaId)
            ->whereNotNull('metodo'));
    }

    /** Cada gasto y retiro con su fecha, de dónde salió y cuánto; vacío si no hubo. */
    public static function salidasHtml(array $c): HtmlString
    {
        $filas = array_map(fn (array $s): string => '<tr>'
            . '<td style="padding:.25rem .5rem .25rem 0; vertical-align:top;">' . e(Movimiento::TIPOS[$s['tipo']] . ' · ' . $s['concepto'])
            . '<div style="opacity:.7; font-size:.8rem;">' . e($s['fecha']->format('d/m') . ' · ' . (SalidasCaja::DE_DONDE[$s['de']] ?? '—')) . '</div></td>'
            . '<td style="padding:.25rem 0; text-align:right; vertical-align:top; white-space:nowrap;">' . e(\App\Services\CajaAhora::bs($s['monto'])) . '</td>'
            . '</tr>', $c['lista_salidas'] ?? []);

        return new HtmlString($filas === [] ? '' : '<table style="width:100%; border-collapse:collapse; font-size:.92rem;">' . implode('', $filas) . '</table>');
    }

    /** Tabla de resumen para mostrar en pantalla. */
    public static function resumenHtml(array $c, bool $conTipos = true): HtmlString
    {
        $bs = fn (float $valor) => 'Bs ' . number_format($valor, 2);

        $fila = fn (string $etiqueta, string $valor, string $estilo = '') =>
            '<tr style="' . $estilo . '">'
            . '<td style="padding:.2rem 0;">' . e($etiqueta) . '</td>'
            . '<td style="padding:.2rem 0; text-align:right; font-family:monospace;">' . e($valor) . '</td>'
            . '</tr>';

        $diferencia = (float) $c['diferencia'];
        $cuadra = abs($diferencia) < 0.005;
        $color = $cuadra ? '#22c55e' : ($diferencia > 0 ? '#e8a33d' : '#ef4444');
        $texto = $cuadra ? 'Cuadra' : ($diferencia > 0 ? 'Sobran ' . $bs($diferencia) : 'Faltan ' . $bs(abs($diferencia)));

        $html = '';

        if ($conTipos) {
            $html .= '<table style="width:100%; border-collapse:collapse; margin-bottom:.75rem; font-size:.9rem;">'
                . '<tr style="opacity:.7;"><td>Cobros del período</td>'
                . '<td style="text-align:right;">Efectivo</td><td style="text-align:right;">QR</td></tr>';

            foreach (Movimiento::TIPOS as $tipo => $etiqueta) {
                $f = $c['por_tipo'][$tipo] ?? ['n' => 0, 'efectivo' => 0, 'qr' => 0];

                if ((int) ($f['n'] ?? 0) === 0) {
                    continue;
                }

                $html .= '<tr><td>' . e($etiqueta) . ' (' . (int) $f['n'] . ')</td>'
                    . '<td style="text-align:right; font-family:monospace;">' . number_format((float) $f['efectivo'], 2) . '</td>'
                    . '<td style="text-align:right; font-family:monospace;">' . number_format((float) $f['qr'], 2) . '</td></tr>';
            }

            $html .= '</table>';
        }

        $html .= '<table style="width:100%; border-collapse:collapse; font-size:.95rem;">'
            . $fila('Fondo inicial de caja', $bs($c['fondo_inicial']))
            . $fila('+ Efectivo cobrado en el período', $bs($c['efectivo_cobrado']))
            . ((float) ($c['salidas'] ?? 0) > 0 ? $fila('− Salidas (gastos y retiros)', $bs((float) $c['salidas'])) : '')
            . $fila('= Efectivo esperado', $bs($c['efectivo_esperado']), 'font-weight:600; border-top:1px solid rgba(255,255,255,.2);')
            . $fila('Efectivo contado', $bs($c['efectivo_contado']))
            . $fila('Diferencia', $texto, 'font-weight:700; color:' . $color . ';')
            . $fila('Retiro de caja', $bs($c['retiro']))
            . $fila('Queda en caja (fondo siguiente)', $bs($c['fondo_final']), 'font-weight:600;');

        if ($c['qr_esperado'] > 0 || $c['qr_verificado'] !== null) {
            $html .= $fila('QR esperado', $bs($c['qr_esperado']), 'border-top:1px solid rgba(255,255,255,.2);');

            if ($c['qr_verificado'] !== null) {
                $html .= $fila('QR verificado', $bs($c['qr_verificado']))
                    . $fila('Diferencia QR', ($c['qr_diferencia'] >= 0 ? '+' : '-') . $bs(abs($c['qr_diferencia'])));
            }
        }

        $html .= '</table>';

        return new HtmlString($html);
    }

    /**
     * El cierre en un paso (V4, parte 4c): cuánto efectivo tendría que haber, con de dónde sale, antes de contar. Lo
     * del QR va abajo, para mirar (no se escribe).
     */
    public static function deberiaHtml(array $c): HtmlString
    {
        $bs = fn (float $valor): string => e(\App\Services\CajaAhora::bs($valor));
        // «El fondo (Bs 100) más lo cobrado en efectivo (Bs 45), menos las salidas (Bs 12.50).»
        $frase = 'El fondo (' . $bs((float) $c['fondo_inicial']) . ') más lo cobrado en efectivo (' . $bs((float) $c['efectivo_cobrado']) . ')'
            . ((float) ($c['salidas'] ?? 0) > 0 ? ', menos las salidas (' . $bs((float) $c['salidas']) . ')' : '') . '.';

        $html = '<p style="font-size:1.5rem; font-weight:700; margin:0;">' . $bs((float) $c['efectivo_esperado']) . '</p>'
            . '<p style="opacity:.75; margin:.25rem 0 0;">' . $frase . '</p>';

        if ((float) $c['qr_esperado'] !== 0.0) {
            $html .= '<p style="opacity:.75; margin:.25rem 0 0;">Por QR: ' . $bs((float) $c['qr_esperado']) . ' (en la cuenta, no en la caja).</p>';
        }

        return new HtmlString($html);
    }

    /** «Cuadra», «Sobran Bs 5» o «Faltan Bs 5», con su color, y lo que queda de cambio para mañana. */
    public static function cuadraHtml(array $c): HtmlString
    {
        $diferencia = (float) $c['diferencia'];
        $cuadra = abs($diferencia) < 0.005;
        $color = $cuadra ? '#22c55e' : ($diferencia > 0 ? '#e8a33d' : '#ef4444');
        $texto = $cuadra ? 'Cuadra' : ($diferencia > 0 ? 'Sobran ' : 'Faltan ') . \App\Services\CajaAhora::bs(abs($diferencia));

        return new HtmlString('<p style="font-weight:700; color:' . $color . '; margin:0;">' . e($texto) . '</p>'
            . '<p style="opacity:.75; margin:.25rem 0 0;">Queda de cambio para mañana: ' . e(\App\Services\CajaAhora::bs((float) $c['fondo_final'])) . '.</p>');
    }

    private static function numero(mixed $valor): float
    {
        return round((float) str_replace(',', '.', (string) $valor), 2);
    }
}