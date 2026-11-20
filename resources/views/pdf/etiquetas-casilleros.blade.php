{{-- Las etiquetas de los casilleros (EtiquetasCasillerosController): 3 por fila y 6 filas por hoja carta, con el
     código grande y un borde punteado para recortarlas. Las columnas son fijas y el tamaño de cada código viene medido
     del controlador ($tamanos): un nombre largo ("MOSTRADORES") va más chico, sin ensanchar su columna ni salirse.
     dompdf: tablas y CSS simple, sin flex ni grid --}}
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Etiquetas de los casilleros</title>
    <style>
        @page { margin: 12mm 10mm; }
        body { font-family: DejaVu Sans, sans-serif; color: #111; margin: 0; }
        table { width: 100%; table-layout: fixed; border-collapse: separate; border-spacing: 3mm; page-break-inside: auto; }
        tr { page-break-inside: avoid; }
        td {
            width: 33.33%;
            height: 38mm;
            border: 1px dashed #999;
            text-align: center;
            vertical-align: middle;
        }
        .codigo { font-weight: bold; letter-spacing: 1pt; line-height: 1; white-space: nowrap; }
        .marca { font-size: 8pt; color: #555; margin-top: 2mm; letter-spacing: 2pt; }
    </style>
</head>
<body>
    <table>
        @foreach (array_chunk($codigos, 3) as $fila)
            <tr>
                @foreach ($fila as $codigo)
                    <td>
                        <div class="codigo" style="font-size: {{ (int) ($tamanos[$codigo] ?? 30) }}pt;">{{ $codigo }}</div>
                        <div class="marca">ENCARBOX</div>
                    </td>
                @endforeach
                @for ($i = count($fila); $i < 3; $i++)
                    <td style="border: none;"></td>
                @endfor
            </tr>
        @endforeach
    </table>
</body>
</html>
