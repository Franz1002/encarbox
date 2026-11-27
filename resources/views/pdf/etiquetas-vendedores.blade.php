{{-- Una hoja de etiquetas en blanco para los vendedores (EtiquetasVendedoresController, 27 de noviembre, a pedido de
     Franz): etiquetas de 60 × 30 mm en 3 columnas, en una hoja adhesiva entera (carta, oficio o A4: $papel, de
     EtiquetasVendedoresController::PAPELES, con su ancho y su alto en mm y cuántas filas entran), para la impresora de
     tinta de la oficina, con líneas punteadas para recortar. Una sola hoja: cuántas se imprimen se elige en «Copias», en la ventana de imprimir. La grilla va centrada
     en la hoja (la impresora deja 3 mm sin imprimir en cada borde). Cada etiqueta va en su lugar exacto
     (position: absolute), así ninguna empuja a otra --}}
@php
    $ancho = 60;
    $alto = 30;
    $columnas = \App\Http\Controllers\EtiquetasVendedoresController::COLUMNAS;
    $filas = $papel['filas'];
    $izquierda = ($papel['ancho'] - $columnas * $ancho) / 2;
    $arriba = ($papel['alto'] - $filas * $alto) / 2;
    $mm = fn (float $valor): string => number_format($valor, 2, '.', '') . 'mm';
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Etiquetas para los vendedores</title>
    <style>
        @page { margin: 0; }
        body { margin: 0; }
        .celda { position: absolute; width: 60mm; height: 30mm; }
        /* Las líneas para recortar: claras, para que no se vean si el corte se corre un poco */
        .corte-v { position: absolute; width: 0; border-left: 0.2mm dashed #c3cadb; }
        .corte-h { position: absolute; height: 0; border-top: 0.2mm dashed #c3cadb; }
    </style>
    @include('pdf.parciales.etiqueta-vendedor-estilo')
</head>
<body>
    @for ($f = 0; $f < $filas; $f++)
        @for ($c = 0; $c < $columnas; $c++)
            <div class="celda" style="left: {{ $mm($izquierda + $c * $ancho) }}; top: {{ $mm($arriba + $f * $alto) }};">
                @include('pdf.parciales.etiqueta-vendedor', ['icono' => $icono])
            </div>
        @endfor
    @endfor

    @for ($c = 0; $c <= $columnas; $c++)
        <div class="corte-v" style="left: {{ $mm($izquierda + $c * $ancho) }}; top: {{ $mm($arriba) }}; height: {{ $mm($filas * $alto) }};"></div>
    @endfor
    @for ($f = 0; $f <= $filas; $f++)
        <div class="corte-h" style="left: {{ $mm($izquierda) }}; top: {{ $mm($arriba + $f * $alto) }}; width: {{ $mm($columnas * $ancho) }};"></div>
    @endfor
</body>
</html>
