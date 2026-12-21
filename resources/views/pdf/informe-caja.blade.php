<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Informe de caja</title>
    <style>
        @page { margin: 26px 30px; }
        body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #111827; }
        h1 { font-size: 18px; margin: 0; letter-spacing: 1px; }
        h2 { font-size: 12px; margin: 18px 0 6px; border-bottom: 1px solid #111827; padding-bottom: 3px; }
        .muted { color: #6b7280; }
        table { width: 100%; border-collapse: collapse; }
        th { background: #1f2937; color: #ffffff; text-align: left; padding: 4px 6px; font-size: 9px; }
        td { padding: 4px 6px; border-bottom: 1px solid #e5e7eb; }
        .num { text-align: right; }
        .total td { font-weight: bold; border-top: 1px solid #111827; border-bottom: none; }
        .kpi td { border: 1px solid #d1d5db; padding: 8px 10px; width: 20%; }
        .kpi .etiqueta { font-size: 8px; color: #6b7280; text-transform: uppercase; }
        .kpi .valor { font-size: 15px; font-weight: bold; }
        .firmas td { width: 50%; padding: 40px 30px 0; border: none; text-align: center; }
        .firmas .linea { border-top: 1px solid #111827; padding-top: 4px; }
        .aviso { color: #92400e; }
    </style>
</head>
<body>
    <h1>ENCARBOX</h1>
    <p class="muted" style="margin:2px 0 0;">Informe de caja · Custodia y entrega de encomiendas</p>
    <p style="margin:6px 0 0;">
        <strong>Período:</strong> {{ $desde->format('d/m/Y') }} al {{ $hasta->format('d/m/Y') }}
        &nbsp;·&nbsp; <strong>Generado:</strong> {{ $generado->format('d/m/Y H:i') }} por {{ $generado_por }}
    </p>

    <h2>Resumen</h2>
    <table class="kpi">
        <tr>
            {{-- Con salidas (V4, parte 4c), el total ya las tiene restadas --}}
            <td><div class="etiqueta">{{ $totales['salidas_cantidad'] > 0 ? 'Cobros menos salidas' : 'Total cobrado' }}</div><div class="valor">Bs {{ number_format($totales['total'], 2) }}</div></td>
            <td><div class="etiqueta">Efectivo</div><div class="valor">Bs {{ number_format($totales['efectivo'], 2) }}</div></td>
            <td><div class="etiqueta">QR</div><div class="valor">Bs {{ number_format($totales['qr'], 2) }}</div></td>
            <td><div class="etiqueta">Movimientos</div><div class="valor">{{ $totales['cantidad'] }}</div></td>
            <td><div class="etiqueta">Montos modificados</div><div class="valor">{{ $totales['modificados'] }}</div></td>
        </tr>
    </table>

    <h2>Por tipo de cobro</h2>
    <table>
        <thead>
            <tr>
                <th>Tipo</th>
                <th class="num">Cantidad</th>
                <th class="num">Efectivo (Bs)</th>
                <th class="num">QR (Bs)</th>
                <th class="num">Total (Bs)</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($por_tipo as $fila)
                <tr>
                    <td>{{ $fila['tipo'] }}</td>
                    <td class="num">{{ $fila['cantidad'] }}</td>
                    <td class="num">{{ number_format($fila['efectivo'], 2) }}</td>
                    <td class="num">{{ number_format($fila['qr'], 2) }}</td>
                    <td class="num">{{ number_format($fila['total'], 2) }}</td>
                </tr>
            @endforeach
            {{-- Los gastos y retiros (V4, parte 4c), en negativo: el total queda como lo que entró menos lo que salió --}}
            @if ($totales['salidas_cantidad'] > 0)
                <tr>
                    <td>Salidas (gastos y retiros)</td>
                    <td class="num">{{ $totales['salidas_cantidad'] }}</td>
                    <td class="num">{{ number_format($totales['salidas_efectivo'], 2) }}</td>
                    <td class="num">{{ number_format($totales['salidas_qr'], 2) }}</td>
                    <td class="num">{{ number_format($totales['salidas'], 2) }}</td>
                </tr>
            @endif
            <tr class="total">
                <td>TOTAL</td>
                <td class="num">{{ $totales['cantidad'] }}</td>
                <td class="num">{{ number_format($totales['efectivo'], 2) }}</td>
                <td class="num">{{ number_format($totales['qr'], 2) }}</td>
                <td class="num">{{ number_format($totales['total'], 2) }}</td>
            </tr>
        </tbody>
    </table>

    <h2>Por día</h2>
    <table>
        <thead>
            <tr>
                <th>Fecha</th>
                <th class="num">Almacenaje</th>
                <th class="num">Recargo</th>
                <th class="num">Domicilio</th>
                <th class="num">Ajuste</th>
                <th class="num">Efectivo</th>
                <th class="num">QR</th>
                <th class="num">Total (Bs)</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($por_dia as $fila)
                <tr>
                    <td>{{ $fila['fecha']->format('d/m/Y') }}</td>
                    <td class="num">{{ number_format($fila['registro'], 2) }}</td>
                    <td class="num">{{ number_format($fila['recargo'], 2) }}</td>
                    <td class="num">{{ number_format($fila['domicilio'], 2) }}</td>
                    <td class="num">{{ number_format($fila['ajuste'], 2) }}</td>
                    <td class="num">{{ number_format($fila['efectivo'], 2) }}</td>
                    <td class="num">{{ number_format($fila['qr'], 2) }}</td>
                    <td class="num">{{ number_format($fila['total'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="8" class="muted">Sin movimientos en este período.</td></tr>
            @endforelse
        </tbody>
    </table>

    <h2>Por usuario (quién cobró)</h2>
    <table>
        <thead>
            <tr>
                <th>Usuario</th>
                <th class="num">Movimientos</th>
                <th class="num">Efectivo (Bs)</th>
                <th class="num">QR (Bs)</th>
                <th class="num">Total (Bs)</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($por_usuario as $fila)
                <tr>
                    <td>{{ $fila['usuario'] }}</td>
                    <td class="num">{{ $fila['cantidad'] }}</td>
                    <td class="num">{{ number_format($fila['efectivo'], 2) }}</td>
                    <td class="num">{{ number_format($fila['qr'], 2) }}</td>
                    <td class="num">{{ number_format($fila['total'], 2) }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="muted">Sin movimientos en este período.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if ($revisar->count() > 0)
        <h2 class="aviso">Montos modificados y ajustes manuales ({{ $revisar->count() }})</h2>
        <table>
            <thead>
                <tr>
                    <th>Fecha</th>
                    <th>Tipo</th>
                    <th>Código</th>
                    <th>Cobró</th>
                    <th class="num">Monto (Bs)</th>
                    <th class="num">Calculado (Bs)</th>
                    <th>Motivo / nota</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($revisar->take(200) as $m)
                    <tr>
                        <td>{{ $m->fecha->format('d/m/Y H:i') }}</td>
                        <td>{{ \App\Models\Movimiento::TIPOS[$m->tipo] ?? $m->tipo }}</td>
                        <td>{{ $m->codigo }}</td>
                        <td>{{ $m->user_nombre }}</td>
                        <td class="num">{{ number_format((float) $m->monto, 2) }}</td>
                        <td class="num">{{ $m->calculado !== null ? number_format((float) $m->calculado, 2) : '—' }}</td>
                        <td>{{ $m->nota ?: $m->concepto }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if ($revisar->count() > 200)
            <p class="muted">Se muestran 200 de {{ $revisar->count() }}. El detalle completo está en el Excel.</p>
        @endif
    @endif

    <p class="muted" style="margin-top:14px;">
        El detalle de los {{ $totales['cantidad'] }} movimientos del período está en el informe en Excel.
    </p>

    <table class="firmas">
        <tr>
            <td><div class="linea">Elaborado por</div></td>
            <td><div class="linea">Revisado por (contador)</div></td>
        </tr>
    </table>
</body>
</html>