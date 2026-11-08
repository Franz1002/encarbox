<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\HtmlString;

class CierreCaja extends Model
{
    protected $table = 'cierres_caja';

    protected $fillable = [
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

    protected static function booted(): void
    {
        static::creating(function (CierreCaja $cierre) {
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

    public static function ultimo(): ?self
    {
        return static::query()->latest('id')->first();
    }

    /** ¿Hay movimientos en el libro que todavía no pertenecen a ningún cierre? */
    public static function hayPendientes(): bool
    {
        return (int) Movimiento::max('id') > (int) static::max('hasta_id');
    }

    /** Cantidad de movimientos sin cerrar hasta el punto indicado. */
    public static function contarPendientes(int $hastaId): int
    {
        $desdeId = (int) static::max('hasta_id');

        return Movimiento::where('id', '>', $desdeId)->where('id', '<=', $hastaId)->count();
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
    ): array {
        $movimientos = Movimiento::query()
            ->where('id', '>', $desdeId)
            ->where('id', '<=', $hastaId);

        $filas = (clone $movimientos)
            ->selectRaw('tipo, metodo, COUNT(*) as n, SUM(monto) as total')
            ->groupBy('tipo', 'metodo')
            ->get();

        $porTipo = [];

        foreach (array_keys(Movimiento::TIPOS) as $tipo) {
            $porTipo[$tipo] = ['n' => 0, 'efectivo' => 0.0, 'qr' => 0.0];
        }

        foreach ($filas as $fila) {
            $porTipo[$fila->tipo] ??= ['n' => 0, 'efectivo' => 0.0, 'qr' => 0.0];
            $porTipo[$fila->tipo]['n'] += (int) $fila->n;

            if (in_array($fila->metodo, ['efectivo', 'qr'], true)) {
                $porTipo[$fila->tipo][$fila->metodo] += round((float) $fila->total, 2);
            }
        }

        $efectivoCobrado = round(array_sum(array_column($porTipo, 'efectivo')), 2);
        $qrEsperado = round(array_sum(array_column($porTipo, 'qr')), 2);
        $efectivoEsperado = round($fondoInicial + $efectivoCobrado, 2);

        return [
            'movimientos' => (int) array_sum(array_column($porTipo, 'n')),
            'primer_fecha' => (clone $movimientos)->min('fecha'),
            'ultima_fecha' => (clone $movimientos)->max('fecha'),
            'fondo_inicial' => round($fondoInicial, 2),
            'efectivo_cobrado' => $efectivoCobrado,
            'efectivo_esperado' => $efectivoEsperado,
            'efectivo_contado' => round($contado, 2),
            'diferencia' => round($contado - $efectivoEsperado, 2),
            'retiro' => round($retiro, 2),
            'fondo_final' => round($contado - $retiro, 2),
            'qr_esperado' => $qrEsperado,
            'qr_verificado' => $qrVerificado !== null ? round($qrVerificado, 2) : null,
            'qr_diferencia' => $qrVerificado !== null ? round($qrVerificado - $qrEsperado, 2) : null,
            'por_tipo' => $porTipo,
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
            'efectivo_esperado' => (float) $this->efectivo_esperado,
            'efectivo_contado' => (float) $this->efectivo_contado,
            'diferencia' => (float) $this->diferencia,
            'retiro' => (float) $this->retiro,
            'fondo_final' => (float) $this->fondo_final,
            'qr_esperado' => (float) $this->qr_esperado,
            'qr_verificado' => $this->qr_verificado !== null ? (float) $this->qr_verificado : null,
            'qr_diferencia' => $this->qr_diferencia !== null ? (float) $this->qr_diferencia : null,
            'por_tipo' => $this->resumen['por_tipo'] ?? [],
        ];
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

    private static function numero(mixed $valor): float
    {
        return round((float) str_replace(',', '.', (string) $valor), 2);
    }
}