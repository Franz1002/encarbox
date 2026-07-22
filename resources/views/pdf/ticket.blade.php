<!DOCTYPE html>
<html>

<head>
    <meta charset="UTF-8">
    <style>
        @page {
            margin: 0;
        }

        body {
            font-family: 'Helvetica', sans-serif;
            margin: 0;
            padding: 0;
            color: #1b3a5c;
        }

        .header {
            background: linear-gradient(90deg, #14532d, #1a9e88);
            padding: 24px 30px;
        }

        .header img {
            height: 50px;
        }

        .container {
            padding: 24px 30px;
        }

        .codigo-box {
            background: #f0f9f7;
            border: 2px solid #1a9e88;
            border-radius: 10px;
            padding: 16px 20px;
            text-align: center;
            margin-bottom: 20px;
        }

        .codigo-label {
            font-size: 11px;
            color: #5f5e5a;
            letter-spacing: 1px;
            text-transform: uppercase;
        }

        .codigo-valor {
            font-size: 32px;
            font-weight: bold;
            color: #1b3a5c;
            letter-spacing: 2px;
        }

        table.datos {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }

        table.datos td {
            padding: 8px 0;
            font-size: 13px;
            border-bottom: 1px solid #e5e5e5;
        }

        table.datos td.label {
            color: #5f5e5a;
            width: 40%;
        }

        table.datos td.valor {
            font-weight: bold;
            text-align: right;
        }

        .qr-section {
            text-align: center;
            margin: 20px 0;
        }

        .footer {
            background: #f7f7f5;
            padding: 16px 30px;
            font-size: 10px;
            color: #888780;
            text-align: center;
        }

        .footer strong {
            color: #1b3a5c;
        }
    </style>
</head>

<body>

    <div class="header">
        <img src="{{ public_path('images/logo.png') }}" alt="Encarbox">
    </div>

    <div class="container">

        <div class="codigo-box">
            <div class="codigo-label">Código de recojo</div>
            <div class="codigo-valor">{{ $package->codigo }}</div>
        </div>

        <table class="datos">
            <tr>
                <td class="label">Fecha y hora</td>
                <td class="valor">{{ $package->created_at->format('d/m/Y H:i') }}</td>
            </tr>
            <tr>
                <td class="label">Remitente</td>
                <td class="valor">{{ $package->remitente_nombre }}</td>
            </tr>
            <tr>
                <td class="label">Destinatario</td>
                <td class="valor">{{ $package->destinatario_nombre }}</td>
            </tr>
            <tr>
                <td class="label">Descripción</td>
                <td class="valor">{{ $package->descripcion }}</td>
            </tr>
            <tr>
                <td class="label">Ubicación</td>
                <td class="valor">{{ $package->ubicacion ?? '—' }}</td>
            </tr>
            <tr>
                <td class="label">Costo de almacenaje</td>
                <td class="valor">Bs. {{ number_format($package->costo_almacenaje, 2) }}</td>
            </tr>
        </table>

        <div class="qr-section">
            {!! QrCode::size(120)->generate($package->codigo) !!}
        </div>

    </div>

    <div class="footer">
        <strong>Importante:</strong> comparte este código solo con la persona autorizada a recoger el paquete.<br>
        No lo compartas con terceros. ¡Gracias por confiar en Encarbox!
    </div>

</body>

</html>