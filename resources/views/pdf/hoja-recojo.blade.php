{{-- La hoja de recojo en blanco (HojaRecojoController, 22 de diciembre, a pedido de Franz): carta acostada, partida en dos
     mitades iguales por la línea del medio. El original, para la oficina, y la copia, para quien entrega; las dos con las
     dos firmas, para que sirvan de constancia. Cada cosa va en su lugar exacto, en mm (position: absolute), como en las
     etiquetas. Sin fondos de color: en la impresora de tinta no salen bien. No dice «vendedora»: también se les recoge a
     vendedores y a tiendas (Franz eligió «Nombre o tienda») --}}
@php
    $ancho = \App\Http\Controllers\HojaRecojoController::ANCHO;
    $alto = \App\Http\Controllers\HojaRecojoController::ALTO;
    $mitad = $ancho / 2;
    $mm = fn (float $valor): string => number_format($valor, 2, '.', '') . 'mm';
    // 12 mm libres a cada lado de cada mitad
    $util = $mitad - 24;
    $firma = ($util - 10) / 2;
    $partes = [
        ['izquierda' => 12, 'cual' => 'ORIGINAL', 'para' => 'Para Encarbox'],
        ['izquierda' => $mitad + 12, 'cual' => 'COPIA', 'para' => 'Para quien entrega'],
    ];
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Hoja de recojo</title>
    <style>
        @page { margin: 0; }
        body { margin: 0; color: #001147; font-family: 'DejaVu Sans', sans-serif; }
        div, img { position: absolute; line-height: 1; white-space: nowrap; }
        .corte { width: 0; border-left: 0.3mm dashed #7f8bb0; }
        .marca { font-size: 17pt; font-weight: bold; letter-spacing: 1pt; }
        .cual { font-size: 12pt; font-weight: bold; color: #00785a; text-align: right; }
        .para { font-size: 8.5pt; text-align: right; }
        .titulo { font-size: 14pt; font-weight: bold; text-align: center; letter-spacing: 0.5pt; }
        .raya { height: 0; border-top: 0.5mm solid #00b383; }
        .dato { font-size: 11pt; font-weight: bold; }
        .linea { height: 0; border-top: 0.3mm solid #7f8bb0; }
        .total { border: 0.6mm solid #001147; border-radius: 2.5mm; }
        .texto { font-size: 9pt; white-space: normal; line-height: 1.45; }
        .bajo { font-size: 9pt; font-weight: bold; text-align: center; }
        .bajo2 { font-size: 8pt; text-align: center; color: #46527a; }
    </style>
</head>
<body>
    @foreach ($partes as $parte)
        <div class="mitad" style="left: {{ $mm($parte['izquierda']) }}; top: 0; width: {{ $mm($util) }}; height: {{ $mm($alto) }};">
            @if ($icono)
                <img src="{{ $icono }}" alt="" style="left: 0; top: 13mm; width: 12mm; height: 12mm;">
            @endif
            <div class="marca" style="left: 15mm; top: 16.5mm;">ENCARBOX</div>
            <div class="cual" style="left: 65mm; top: 15mm; width: {{ $mm($util - 65) }};">{{ $parte['cual'] }}</div>
            <div class="para" style="left: 65mm; top: 21mm; width: {{ $mm($util - 65) }};">{{ $parte['para'] }}</div>
            <div class="raya" style="left: 0; top: 29mm; width: {{ $mm($util) }};"></div>

            <div class="titulo" style="left: 0; top: 37mm; width: {{ $mm($util) }};">CONSTANCIA DE RECOJO</div>

            <div class="dato" style="left: 0; top: 55mm;">Fecha</div>
            <div class="linea" style="left: 42mm; top: 59.5mm; width: 55mm;"></div>

            <div class="dato" style="left: 0; top: 72mm;">Nombre o tienda</div>
            <div class="linea" style="left: 42mm; top: 76.5mm; width: {{ $mm($util - 42) }};"></div>

            <div class="dato" style="left: 0; top: 94mm;">Total de</div>
            <div class="dato" style="left: 0; top: 99.5mm;">paquetes</div>
            <div class="total" style="left: 42mm; top: 87mm; width: 55mm; height: 22mm;"></div>

            <div class="texto" style="left: 0; top: 121mm; width: {{ $mm($util) }};">Encarbox recogió el total de paquetes escrito arriba. Las dos partes lo contaron y están de acuerdo.</div>

            <div class="linea" style="left: 0; top: 167mm; width: {{ $mm($firma) }};"></div>
            <div class="bajo" style="left: 0; top: 169.5mm; width: {{ $mm($firma) }};">Entregó</div>
            <div class="bajo2" style="left: 0; top: 174mm; width: {{ $mm($firma) }};">Nombre y firma</div>

            <div class="linea" style="left: {{ $mm($firma + 10) }}; top: 167mm; width: {{ $mm($firma) }};"></div>
            <div class="bajo" style="left: {{ $mm($firma + 10) }}; top: 169.5mm; width: {{ $mm($firma) }};">Recogió</div>
            <div class="bajo2" style="left: {{ $mm($firma + 10) }}; top: 174mm; width: {{ $mm($firma) }};">Nombre y firma, Encarbox</div>

            <div class="bajo2" style="left: 0; top: 194mm; width: {{ $mm($util) }};">{{ $direccion }}</div>
            <div class="bajo2" style="left: 0; top: 199mm; width: {{ $mm($util) }};">{{ $consultas !== '' ? $consultas . ' · ' : '' }}encarbox.org</div>
        </div>
    @endforeach

    {{-- La línea del medio, para partirla --}}
    <div class="corte" style="left: {{ $mm($mitad) }}; top: 6mm; height: {{ $mm($alto - 12) }};"></div>
</body>
</html>
