{{--
    Lista de entregas a domicilio de un día, para imprimir y hacer firmar. La arma
    App\Services\ListaEntregas y se abre con "Lista para firmar" en el Mapa de domicilios y en Mi ruta.

    Es una hoja para escribir encima: fondo blanco, renglones marcados y poca tinta. Cada
    repartidor tiene su lista, que empieza en hoja nueva, y el encabezado se repite en todas.
    La hoja pasa por las manos de todos los clientes de la ruta: por eso cada paquete va con el
    número de su adhesivo (#0457) y no con su código de retiro.
    Es para dompdf: solo tablas y CSS simple. Hoja carta acostada.
--}}
@use('App\Services\ListaEntregas')
@use('App\Support\Telefono')
@use('Illuminate\Support\Str')
@php
    // El logo va dentro del PDF, sobre una etiqueta del mismo azul que su fondo. dompdf necesita
    // la extensión GD de PHP para poner un PNG: si falta, va el nombre escrito y la lista sale igual
    $archivoLogo = public_path('img/logo-documentos.png');
    $logo = is_file($archivoLogo) && function_exists('imagecreatefrompng')
        ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($archivoLogo))
        : null;

    // Sin nada que entregar sale igual una hoja, con el aviso
    $hojas = $listas->isEmpty()
        ? collect([['repartidor' => $pedido, 'paquetes' => collect(), 'bultos' => 0]])
        : $listas;
@endphp
<!DOCTYPE html>
<html lang="es">

<head>
    <meta charset="UTF-8">
    <title>Lista de entregas · {{ $dia }}</title>
    <style>
        /* Márgenes que cualquier impresora respeta. Abajo queda el lugar del pie, que se repite */
        @page {
            margin: 34px 38px 58px 38px;
        }

        body {
            font-family: 'Helvetica', sans-serif;
            margin: 0;
            padding: 0;
            color: #0b1b4d;
            font-size: 11px;
        }

        .otra-hoja {
            page-break-before: always;
        }

        table.lista {
            width: 100%;
            border-collapse: collapse;
        }

        /* El encabezado completo se repite si la lista sigue en otra hoja */
        table.lista thead {
            display: table-header-group;
        }

        table.lista tr {
            page-break-inside: avoid;
        }

        /* Encabezado: marca, día y repartidor */
        .cabecera td {
            padding: 0 0 7px 0;
            vertical-align: middle;
            border-bottom: 2px solid #001147;
        }

        .sello {
            width: 114px;
            padding: 6px 10px 5px 10px;
            background: #001147;
            border-radius: 5px;
        }

        /* Solo se usa si falta el archivo del logo */
        .marca {
            font-size: 16px;
            font-weight: bold;
            color: #ffffff;
            letter-spacing: 1px;
        }

        .cabecera td.titulos {
            padding-left: 10px;
        }

        .titulo {
            font-size: 19px;
            font-weight: bold;
            color: #001147;
        }

        .dia {
            font-size: 12.5px;
            color: #26346a;
        }

        .reparte {
            text-align: right;
        }

        .rotulo {
            font-size: 8.5px;
            color: #4a5885;
            letter-spacing: 0.5px;
            text-transform: uppercase;
        }

        .repartidor {
            font-size: 15px;
            font-weight: bold;
            color: #0b1b4d;
        }

        .cuenta {
            font-size: 11px;
            color: #26346a;
        }

        /* Títulos de las columnas */
        .columnas th {
            padding: 7px 7px 6px 7px;
            background: #f3f6fb;
            border-bottom: 1.5px solid #001147;
            font-size: 8.5px;
            color: #26346a;
            letter-spacing: 0.5px;
            text-transform: uppercase;
            text-align: left;
        }

        .columnas th.n {
            text-align: center;
        }

        /* Filas altas, para escribir y firmar dentro. Con esta medida entran 11 por hoja */
        table.lista tbody td {
            height: 47px;
            padding: 5px 7px;
            border-bottom: 1px solid #8f9cc0;
            vertical-align: middle;
        }

        .n {
            width: 26px;
            text-align: center;
        }

        /* El mismo número de parada que muestra el mapa. El renglón es más bajo que el círculo
           porque dompdf deja los números un poco caídos: así quedan en el centro */
        .parada {
            width: 24px;
            height: 24px;
            margin: 0 auto;
            border-radius: 12px;
            background: #001147;
            color: #ffffff;
            font-size: 12px;
            font-weight: bold;
            line-height: 21px;
            text-align: center;
        }

        /* Sin ubicación en el mapa: no es una parada numerada del recorrido */
        .parada.hueca {
            width: 22px;
            height: 22px;
            border: 1px solid #001147;
            background: #ffffff;
            color: #001147;
            line-height: 19px;
        }

        .paquete {
            width: 92px;
        }

        .numero {
            font-family: 'Courier', monospace;
            font-size: 15px;
            font-weight: bold;
            color: #001147;
        }

        .dato {
            font-size: 9.5px;
            color: #4a5885;
        }

        .dato strong {
            color: #0b1b4d;
        }

        .destinatario {
            width: 168px;
        }

        .nombre {
            font-size: 13px;
            font-weight: bold;
            color: #0b1b4d;
        }

        .celular {
            font-family: 'Courier', monospace;
            font-size: 12px;
            color: #26346a;
        }

        .direccion {
            font-size: 11px;
            line-height: 1.25;
            color: #0b1b4d;
        }

        .direccion .falta {
            font-size: 9.5px;
            color: #4a5885;
        }

        /* Las dos columnas que llena a mano quien recibe */
        table.lista tbody td.recibe,
        table.lista tbody td.firma {
            border-left: 1px solid #8f9cc0;
        }

        table.lista tbody td.firma {
            border-right: 1px solid #8f9cc0;
        }

        .recibe {
            width: 212px;
        }

        .firma {
            width: 178px;
        }

        .renglon {
            height: 9px;
            padding-top: 11px;
            border-bottom: 1px dotted #4a5885;
            font-size: 8px;
            line-height: 9px;
            color: #4a5885;
        }

        .renglon.segundo {
            padding-top: 15px;
        }

        table.lista tbody td.vacia {
            padding: 34px 0;
            font-size: 13px;
            font-weight: bold;
            color: #0b1b4d;
            text-align: center;
        }

        .aclaracion {
            margin-top: 4px;
            font-size: 11px;
            font-weight: normal;
            color: #4a5885;
        }

        .pie {
            position: fixed;
            left: 0;
            right: 0;
            bottom: -30px;
            height: 12px;
            font-size: 8.5px;
            line-height: 12px;
            color: #4a5885;
        }

        .pie strong {
            color: #001147;
        }
    </style>
</head>

<body>

    <div class="pie">
        <strong>{{ $negocio['nombre'] }}</strong> · {{ $negocio['direccion'] }}, Cochabamba · WhatsApp {{ $negocio['celular'] }}
        · Lista generada el {{ $generada }}
    </div>

    @foreach ($hojas as $hoja)
        <table class="lista {{ $loop->first ? '' : 'otra-hoja' }}">
            <thead>
                <tr class="cabecera">
                    <td colspan="2">
                        <div class="sello">
                            @if ($logo)
                                <img src="{{ $logo }}" width="114" height="27" alt="{{ $negocio['nombre'] }}">
                            @else
                                <span class="marca">{{ $negocio['nombre'] }}</span>
                            @endif
                        </div>
                    </td>
                    <td colspan="2" class="titulos">
                        <div class="titulo">Lista de entregas a domicilio</div>
                        <div class="dia">{{ $dia }}</div>
                    </td>
                    <td colspan="2" class="reparte">
                        @if ($hoja['repartidor'])
                            <div class="rotulo">Repartidor</div>
                            <div class="repartidor">{{ $hoja['repartidor'] }}</div>
                        @endif
                        @if ($hoja['paquetes']->isNotEmpty())
                            <div class="cuenta">
                                {{ $hoja['paquetes']->count() === 1 ? '1 entrega' : $hoja['paquetes']->count() . ' entregas' }}
                                · {{ $hoja['bultos'] === 1 ? '1 bulto' : $hoja['bultos'] . ' bultos' }}
                            </div>
                        @endif
                    </td>
                </tr>
                <tr class="columnas">
                    <th class="n">N.º</th>
                    <th class="paquete">Paquete</th>
                    <th class="destinatario">Destinatario</th>
                    <th>Dirección y referencia</th>
                    <th class="recibe">Recibí conforme</th>
                    <th class="firma">Firma</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($hoja['paquetes'] as $paquete)
                    @php $ubicado = ListaEntregas::ubicado($paquete); @endphp
                    <tr>
                        <td class="n">
                            <div class="parada {{ $ubicado ? '' : 'hueca' }}">{{ $loop->iteration }}</div>
                        </td>
                        <td class="paquete">
                            <div class="numero">{{ ListaEntregas::numero($paquete) }}</div>
                            @if (filled($paquete->ubicacion))
                                <div class="dato">Casillero {{ Str::limit((string) $paquete->ubicacion, 16) }}</div>
                            @endif
                            @if ((int) $paquete->bultos > 1 || $paquete->fragil)
                                <div class="dato">
                                    <strong>{{ collect([(int) $paquete->bultos > 1 ? (int) $paquete->bultos . ' bultos' : null, $paquete->fragil ? 'Frágil' : null])->filter()->implode(' · ') }}</strong>
                                </div>
                            @endif
                        </td>
                        <td class="destinatario">
                            <div class="nombre">{{ Str::limit((string) $paquete->destinatario_nombre, 60) }}</div>
                            <div class="celular">{{ Telefono::corto($paquete->destinatario_telefono) }}</div>
                        </td>
                        <td class="direccion">
                            {!! nl2br(e(Str::limit(trim((string) $paquete->domicilio_direccion), 200))) !!}
                            @if (! $ubicado)
                                <div class="falta">Sin ubicación en el mapa</div>
                            @elseif (blank($paquete->domicilio_direccion))
                                <div class="falta">Sin dirección escrita: tiene la ubicación en el mapa</div>
                            @endif
                        </td>
                        <td class="recibe">
                            <div class="renglon">Nombre</div>
                            <div class="renglon segundo">Carnet</div>
                        </td>
                        <td class="firma"></td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="vacia">
                            No hay entregas a domicilio por hacer este día.
                            <div class="aclaracion">En la lista entran los domicilios ya pagados: los que el mapa muestra como «Por entregar» o «En ruta».</div>
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    @endforeach

</body>

</html>
