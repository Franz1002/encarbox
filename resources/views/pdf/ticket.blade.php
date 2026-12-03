{{--
    Ticket de un paquete para su destinatario: va con el aviso de WhatsApp y se abre con
    "Ver ticket" en la lista de paquetes.

    Lo recibe el cliente, así que lleva el logo y los colores de la marca (azul #001147 y
    verde #00e0a0), igual que el comprobante del remitente. Es para dompdf: solo tablas y CSS simple.
--}}
@php
    // El logo va dentro del PDF. Su fondo es el mismo azul de la franja, así se funde con ella.
    $archivoLogo = public_path('img/logo-documentos.png');
    $logo = is_file($archivoLogo) ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($archivoLogo)) : null;
@endphp
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <title>Encarbox {{ $package->codigo }}</title>
    <style>
        /* El margen de abajo es el lugar del pie, que queda fijo al final de la hoja */
        @page {
            margin: 0 0 48px 0;
        }

        body {
            font-family: 'Helvetica', sans-serif;
            margin: 0;
            padding: 0;
            color: #0b1b4d;
        }

        .header {
            background: #001147;
            padding: 15px 24px 14px 24px;
        }

        .header table {
            width: 100%;
        }

        /* Solo se usa si falta el archivo del logo */
        .brand-name {
            font-size: 18px;
            font-weight: bold;
            color: #ffffff;
            letter-spacing: 1px;
        }

        .brand-tagline {
            font-size: 8.5px;
            color: #c8d2ee;
            letter-spacing: 0.6px;
            text-transform: uppercase;
            text-align: right;
        }

        .container {
            padding: 20px 24px 0 24px;
        }

        /* El código, como una etiqueta: es lo que el destinatario presenta para retirar */
        .codigo-box {
            border: 1.5px dashed #00785a;
            background: #e3faf2;
            border-radius: 8px;
            padding: 13px 16px;
            text-align: center;
            margin-bottom: 14px;
        }

        .codigo-label {
            font-size: 10px;
            color: #00785a;
            letter-spacing: 1.5px;
            text-transform: uppercase;
        }

        .codigo-valor {
            font-family: 'Courier', monospace;
            font-size: 30px;
            font-weight: bold;
            color: #001147;
            letter-spacing: 3px;
        }

        table.datos {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 12px;
        }

        table.datos td {
            padding: 7.5px 0;
            font-size: 12px;
            border-bottom: 1px solid #dbe3f3;
        }

        table.datos td.label {
            color: #4a5885;
            width: 42%;
            text-transform: uppercase;
            font-size: 10px;
            letter-spacing: 0.5px;
        }

        table.datos td.valor {
            font-family: 'Courier', monospace;
            font-weight: bold;
            text-align: right;
            color: #0b1b4d;
        }

        .qr-section {
            text-align: center;
            margin: 0;
        }

        .qr-caption {
            font-size: 9px;
            color: #4a5885;
            margin-top: 4px;
            letter-spacing: 0.5px;
            text-transform: uppercase;
        }

        .footer {
            position: fixed;
            left: 0;
            right: 0;
            bottom: -48px;
            height: 30px;
            padding: 9px 24px;
            background: #f3f6fb;
            border-top: 1px solid #dbe3f3;
            font-size: 9px;
            color: #4a5885;
            text-align: center;
        }

        .footer strong {
            color: #001147;
        }
    </style>
</head>

<body>

    <div class="footer">
        <strong>Importante:</strong> comparte este código solo con la persona autorizada a recoger el paquete.<br>
        No lo compartas con terceros. ¡Gracias por confiar en Encarbox!
    </div>

    <div class="header">
        <table>
            <tr>
                <td valign="middle">
                    @if ($logo)
                        <img src="{{ $logo }}" width="152" height="36" alt="Encarbox">
                    @else
                        <span class="brand-name">ENCARBOX</span>
                    @endif
                </td>
                <td width="150" valign="middle">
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
                @if (\App\Services\PagoRemitente::pagado($package))
                    {{-- Lo pagó el remitente al dejarlo (App\Services\PagoRemitente): los primeros días ya están pagados --}}
                    <td class="valor">Pagado por el remitente ({{ config('encarbox.periodo_dias') }} días)</td>
                @else
                    <td class="valor">Bs. {{ number_format($package->costo_almacenaje, 2) }}</td>
                @endif
            </tr>
        </table>

        <div class="qr-section">
            <img src="{{ $qrBase64 }}" width="100" height="100" alt="QR">
            <div class="qr-caption">Escanee para ver su paquete</div>
        </div>

    </div>

</body>

</html>
