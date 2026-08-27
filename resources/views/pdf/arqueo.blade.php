<!DOCTYPE html>
<html>
<head>
    <meta charset="UTF-8">
    <style>
        @page { margin: 30px; }
        body { font-family: 'Helvetica', sans-serif; color: #1b3a5c; font-size: 11px; }
        .header { display: flex; align-items: center; margin-bottom: 4px; }
        .header img { height: 40px; }
        .titulo { font-size: 16px; font-weight: bold; margin-top: 10px; }
        .subtitulo { font-size: 12px; color: #5f5e5a; margin-bottom: 16px; }
        table { width: 100%; border-collapse: collapse; }
        th {
            background: #14806f;
            color: white;
            padding: 6px 8px;
            text-align: left;
            font-size: 10px;
        }
        td {
            padding: 6px 8px;
            border-bottom: 1px solid #e5e5e5;
            font-size: 10px;
        }
        tfoot td {
            font-weight: bold;
            border-top: 2px solid #1b3a5c;
            border-bottom: none;
            font-size: 12px;
        }
        .badge {
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 9px;
        }
        .badge-pendiente { background: #fef3c7; color: #92400e; }
        .badge-entregado { background: #d1fae5; color: #065f46; }
        .badge-abandonado { background: #fee2e2; color: #991b1b; }
    </style>
</head>
<body>

    <div class="header">
        <img src="{{ public_path('images/logo.png') }}" alt="Encarbox">
    </div>

    <div class="titulo">Arqueo de caja</div>
    <div class="subtitulo">
        Del {{ \Carbon\Carbon::parse($desde)->format('d/m/Y') }} al {{ \Carbon\Carbon::parse($hasta)->format('d/m/Y') }}
        — Generado el {{ now()->format('d/m/Y H:i') }}
    </div>

    <table>
        <thead>
            <tr>
                <th>Código</th>
                <th>Fecha</th>
                <th>Remitente</th>
                <th>Destinatario</th>
                <th>Descripción</th>
                <th>Estado</th>
                <th>Costo (Bs.)</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($paquetes as $paquete)
                <tr>
                    <td>{{ $paquete->codigo }}</td>
                    <td>{{ $paquete->created_at->format('d/m/Y H:i') }}</td>
                    <td>{{ $paquete->remitente_nombre }}</td>
                    <td>{{ $paquete->destinatario_nombre }}</td>
                    <td>{{ $paquete->descripcion }}</td>
                    <td><span class="badge badge-{{ $paquete->estado }}">{{ ucfirst($paquete->estado) }}</span></td>
                    <td>{{ number_format($paquete->costo_almacenaje, 2) }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="6">TOTAL ({{ $paquetes->count() }} paquetes)</td>
                <td>Bs. {{ number_format($total, 2) }}</td>
            </tr>
        </tfoot>
    </table>

</body>
</html>