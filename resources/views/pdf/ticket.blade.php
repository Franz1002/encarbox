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
            color: #24262b;
        }

        .header {
            background: #0b0c0e;
            padding: 18px 30px;
        }

        .header table {
            width: 100%;
        }

        .brand-name {
            font-size: 18px;
            font-weight: bold;
            color: #f2efe9;
            letter-spacing: -0.3px;
        }

        .brand-name span {
            color: #e8a33d;
        }

        .brand-tagline {
            font-size: 9px;
            color: #83848a;
            letter-spacing: 0.5px;
            text-transform: uppercase;
        }

        .container {
            padding: 26px 30px 10px 30px;
        }

        .codigo-box {
            border: 1.5px dashed #c98f4a;
            background: #fbf4e8;
            border-radius: 8px;
            padding: 16px 20px;
            text-align: center;
            margin-bottom: 22px;
        }

        .codigo-label {
            font-size: 10px;
            color: #8a7355;
            letter-spacing: 1.5px;
            text-transform: uppercase;
        }

        .codigo-valor {
            font-family: 'Courier', monospace;
            font-size: 30px;
            font-weight: bold;
            color: #1a1a1a;
            letter-spacing: 3px;
        }

        table.datos {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18px;
        }

        table.datos td {
            padding: 9px 0;
            font-size: 12px;
            border-bottom: 1px solid #ececec;
        }

        table.datos td.label {
            color: #8a8a8a;
            width: 42%;
            text-transform: uppercase;
            font-size: 10px;
            letter-spacing: 0.5px;
        }

        table.datos td.valor {
            font-family: 'Courier', monospace;
            font-weight: bold;
            text-align: right;
            color: #1a1a1a;
        }

        .qr-section {
            text-align: center;
            margin: 14px 0 6px 0;
        }

        .qr-caption {
            font-size: 9px;
            color: #9a9a9a;
            margin-top: 6px;
            letter-spacing: 0.5px;
            text-transform: uppercase;
        }

        .footer {
            background: #f7f7f5;
            padding: 16px 30px;
            font-size: 9.5px;
            color: #8a8a8a;
            text-align: center;
            border-top: 1px solid #ececec;
        }

        .footer strong {
            color: #1a1a1a;
        }
    </style>
</head>

<body>

    <div class="header">
        <table>
            <tr>
                <td width="26" valign="middle">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M12 2L21 7V17L12 22L3 17V7L12 2Z" stroke="#e8a33d" stroke-width="1.6" stroke-linejoin="round" fill="none"/>
                        <path d="M12 2V22M3 7L12 12L21 7" stroke="#e8a33d" stroke-width="1.6" stroke-linejoin="round" fill="none"/>
                    </svg>
                </td>
                <td valign="middle">
                    <div class="brand-name">Encar<span>box</span></div>
                    <div class="brand-tagline">Comprobante de encomienda</div>
                </td>
            </tr>
        </table>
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
            <img src="{{ $qrBase64 }}" width="110" height="110" alt="QR">
            <div class="qr-caption">Escanea para verificar</div>
        </div>

    </div>

    <div class="footer">
        <strong>Importante:</strong> comparte este código solo con la persona autorizada a recoger el paquete.<br>
        No lo compartas con terceros. ¡Gracias por confiar en Encarbox!
    </div>

</body>

</html>