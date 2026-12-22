{{--
    Comprobante del remitente: un recibo con todos sus paquetes. Lo arma
    App\Services\ComprobanteRemitente y va por WhatsApp o se abre desde la lista de paquetes.

    Lo recibe el cliente, así que lleva el logo y los colores de la marca (azul #001147 y
    verde #00e0a0), como el sitio web. Es para dompdf: solo tablas y CSS simple.
    Hoja A5, para que se lea bien en el celular.
--}}
@use('App\Services\CobroDomicilio')
@use('App\Support\Telefono')
@php
    $dias = (int) config('encarbox.periodo_dias');

    // El logo va dentro del PDF. Su fondo es el mismo azul de la franja, así se funde con ella.
    $archivoLogo = public_path('img/logo-documentos.png');
    $logo = is_file($archivoLogo) ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($archivoLogo)) : null;
@endphp
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <title>Comprobante {{ $numero }}</title>
    <style>
        /* Arriba, aire para las hojas siguientes; abajo, el lugar del pie, que se repite en todas */
        @page {
            margin: 22px 0 48px 0;
        }

        body {
            font-family: 'Helvetica', sans-serif;
            margin: 0;
            padding: 0;
            color: #0b1b4d;
            font-size: 11px;
        }

        /* En la primera hoja la franja sube hasta el borde */
        .cabecera {
            margin-top: -22px;
            background: #001147;
            padding: 15px 26px 14px 26px;
        }

        .cabecera table {
            width: 100%;
        }

        /* Solo se usa si falta el archivo del logo */
        .marca {
            font-size: 20px;
            font-weight: bold;
            color: #ffffff;
            letter-spacing: 1px;
        }

        .cabecera .recibo {
            text-align: right;
        }

        .recibo-rotulo {
            font-size: 8.5px;
            color: #c8d2ee;
            letter-spacing: 0.6px;
            text-transform: uppercase;
        }

        .recibo-numero {
            font-family: 'Courier', monospace;
            font-size: 18px;
            font-weight: bold;
            color: #00e0a0;
        }

        .contenido {
            padding: 18px 26px 0 26px;
        }

        table.datos {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 16px;
        }

        table.datos td {
            padding: 0 0 2px 0;
            vertical-align: top;
        }

        .rotulo {
            font-size: 9px;
            color: #4a5885;
            letter-spacing: 0.5px;
            text-transform: uppercase;
        }

        .dato {
            font-size: 12.5px;
            font-weight: bold;
            color: #0b1b4d;
        }

        .dato-chico {
            font-size: 11px;
            color: #4a5885;
        }

        table.paquetes {
            width: 100%;
            border-collapse: collapse;
        }

        /* El encabezado de la tabla se repite si la lista sigue en otra hoja */
        table.paquetes thead {
            display: table-header-group;
        }

        table.paquetes th {
            padding: 7px 6px;
            background: #f3f6fb;
            border-bottom: 1.5px solid #001147;
            font-size: 9px;
            color: #4a5885;
            letter-spacing: 0.5px;
            text-transform: uppercase;
            text-align: left;
        }

        table.paquetes td {
            padding: 8px 6px;
            border-bottom: 1px solid #dbe3f3;
            vertical-align: middle;
        }

        table.paquetes tr {
            page-break-inside: avoid;
        }

        .n {
            width: 18px;
            color: #4a5885;
            font-size: 10px;
        }

        .destinatario {
            font-size: 12px;
            font-weight: bold;
            color: #0b1b4d;
        }

        .detalle {
            font-size: 9.5px;
            color: #4a5885;
        }

        /* Lo pagó el remitente al dejarlo (App\Services\PagoRemitente): el verde del enlace */
        .pagado {
            font-size: 9.5px;
            font-weight: bold;
            color: #00785a;
        }

        .celular {
            width: 70px;
            font-family: 'Courier', monospace;
            font-size: 12px;
            white-space: nowrap;
        }

        .codigo {
            width: 104px;
            text-align: right;
            white-space: nowrap;
        }

        /* El código, como una etiqueta: es lo que el destinatario presenta para retirar */
        .codigo span {
            font-family: 'Courier', monospace;
            font-size: 13px;
            font-weight: bold;
            color: #001147;
            background: #e3faf2;
            border: 1px dashed #00785a;
            border-radius: 4px;
            padding: 4px 6px;
            white-space: nowrap;
        }

        .notas {
            margin-top: 16px;
            padding: 11px 14px;
            background: #f3f6fb;
            border-left: 3px solid #00e0a0;
            font-size: 10.5px;
            color: #26346a;
            page-break-inside: avoid;
        }

        .notas p {
            margin: 0 0 4px 0;
        }

        .notas p.ultima {
            margin: 0;
        }

        .notas strong {
            color: #0b1b4d;
        }

        /* Su enlace privado: el QR y el enlace para tocar (en el celular no se puede escanear la propia pantalla) */
        .enlace {
            margin-top: 14px;
            border: 1px solid #dbe3f3;
            border-radius: 6px;
            page-break-inside: avoid;
            white-space: normal;
        }

        .enlace td {
            padding: 10px 12px;
            vertical-align: middle;
        }

        .enlace-titulo {
            font-size: 12px;
            font-weight: bold;
            color: #001147;
        }

        .enlace-texto {
            margin-top: 2px;
            font-size: 10px;
            color: #26346a;
        }

        .enlace-url {
            margin-top: 4px;
            font-size: 9.5px;
            word-wrap: break-word;
        }

        .enlace-url a {
            color: #00785a;
        }

        .pie {
            position: fixed;
            left: 0;
            right: 0;
            bottom: -48px;
            height: 34px;
            padding: 8px 26px 0 26px;
            border-top: 1px solid #dbe3f3;
            background: #ffffff;
            font-size: 8.5px;
            color: #4a5885;
            text-align: center;
        }

        .pie strong {
            color: #001147;
        }
    </style>
</head>

<body>

    <div class="pie">
        <strong>{{ $negocio['nombre'] }}</strong> · {{ $negocio['direccion'] }}, Cochabamba<br>
        {{ $negocio['horario'] }} · Consultas por WhatsApp: {{ $negocio['celular'] }}
    </div>

    <div class="cabecera">
        <table>
            <tr>
                <td valign="middle">
                    @if ($logo)
                        <img src="{{ $logo }}" width="186" height="44" alt="{{ $negocio['nombre'] }}">
                    @else
                        <span class="marca">{{ $negocio['nombre'] }}</span>
                    @endif
                </td>
                <td width="170" valign="middle" class="recibo">
                    <div class="recibo-rotulo">Comprobante de recepción</div>
                    <div class="recibo-numero">{{ $numero }}</div>
                </td>
            </tr>
        </table>
    </div>

    <div class="contenido">

        <table class="datos">
            <tr>
                <td width="58%">
                    <div class="rotulo">Remitente</div>
                    <div class="dato">{{ $primero->remitente_nombre }}</div>
                    <div class="dato-chico">Celular {{ Telefono::corto($primero->remitente_telefono) }}</div>
                </td>
                <td width="42%" style="text-align: right;">
                    <div class="rotulo">Recibido el</div>
                    <div class="dato">{{ $primero->created_at->format('d/m/Y') }}</div>
                    <div class="dato-chico">{{ $primero->created_at->format('H:i') }} · {{ $cantidad }}</div>
                </td>
            </tr>
        </table>

        <table class="paquetes">
            <thead>
                <tr>
                    <th class="n">N.º</th>
                    <th>Destinatario</th>
                    <th>Celular</th>
                    <th class="codigo">Código de retiro</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($paquetes as $i => $paquete)
                    <tr>
                        <td class="n">{{ $i + 1 }}</td>
                        <td>
                            <div class="destinatario">{{ $paquete->destinatario_nombre }}</div>
                            <div class="detalle">
                                {{ \Illuminate\Support\Str::limit((string) $paquete->descripcion, (int) $paquete->bultos > 1 ? 38 : 50) }}@if ((int) $paquete->bultos > 1) · {{ (int) $paquete->bultos }} bultos @endif
                            </div>
                            @if ($paquete->sucursal_origen_id !== null && filled($paquete->sucursal?->nombre))
                                {{-- Viaja a otra sucursal (App\Services\Traslados): dónde lo recoge su cliente --}}
                                <div class="detalle"><strong>Se recoge en {{ $paquete->sucursal->nombre }}</strong>{{ filled($paquete->sucursal->direccion) ? ': ' . $paquete->sucursal->direccion : '' }}</div>
                            @endif
                            @if (\App\Services\EnvioAOtroLugar::enviado($paquete))
                                <div class="detalle"><strong>{{ \App\Services\EnvioAOtroLugar::resumen($paquete) }}</strong></div>
                            @endif
                            @if (\App\Services\PagoRemitente::pagado($paquete))
                                <div class="pagado">Almacenaje pagado: {{ CobroDomicilio::bs((float) $paquete->remitente_pago) }}</div>
                            @endif
                        </td>
                        <td class="celular">{{ Telefono::corto($paquete->destinatario_telefono) }}</td>
                        <td class="codigo"><span>{{ $paquete->codigo }}</span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>

        <div class="notas">
            <p><strong>Cada destinatario retira su paquete con su código y su número de celular.</strong></p>
            @php
                $pagados = $paquetes->filter(fn ($p) => \App\Services\PagoRemitente::pagado($p));
                $comoPago = $pagados->isNotEmpty() && $pagados->first()->remitente_pago_metodo === 'qr' ? 'por QR' : 'en efectivo';
            @endphp
            @if ($pagados->isEmpty())
                <p>
                    El almacenaje lo paga el destinatario al retirar:
                    {{ $tarifaUnica ? '' : 'desde ' }}{{ CobroDomicilio::bs($tarifaDesde) }} por cada {{ $dias }} días.
                </p>
            @elseif ($pagados->count() === $paquetes->count())
                <p>
                    <strong>Usted pagó el almacenaje de los primeros {{ $dias }} días: {{ CobroDomicilio::bs((float) $pagados->sum('remitente_pago')) }} {{ $comoPago }}.</strong>
                    Si un paquete se queda más tiempo, lo que siga lo paga el destinatario al retirar.
                </p>
            @else
                <p>
                    <strong>Usted pagó el almacenaje de los primeros {{ $dias }} días de {{ $pagados->count() === 1 ? 'un paquete' : $pagados->count() . ' paquetes' }}: {{ CobroDomicilio::bs((float) $pagados->sum('remitente_pago')) }} {{ $comoPago }}.</strong>
                    El de los demás lo paga el destinatario al retirar, por cada {{ $dias }} días.
                </p>
            @endif
            <p class="ultima">Comparta cada código solo con su destinatario. No respondemos por contenido no declarado.</p>
        </div>

        @if ($vendedorQr)
            <table class="enlace" width="100%">
                <tr>
                    <td style="width: 76px; padding-right: 4px;"><img src="{{ $vendedorQr }}" width="76" height="76" alt="QR de su enlace"></td>
                    <td style="width: 100%;">
                        <div class="enlace-titulo">Vea cómo van todos sus paquetes</div>
                        <div class="enlace-texto">Escanee el código o toque el enlace. Es solo para usted: no lo comparta.</div>
                        <div class="enlace-url"><a href="{{ $vendedorUrl }}">{{ $vendedorUrl }}</a></div>
                    </td>
                </tr>
            </table>
        @endif

    </div>

</body>

</html>
