{{-- Cómo se ve una etiqueta en blanco para los vendedores (parciales/etiqueta-vendedor.blade.php): la usan el PDF
     (pdf/etiquetas-vendedores.blade.php, con dompdf) y la vista previa de la página «Etiquetas en blanco», así las dos
     se ven igual. Medidas en mm, la de verdad: 60 × 30. Cada parte va en su lugar exacto (position: absolute): dompdf no
     centra bien una imagen dentro de una tabla, y así lo que se escribe nunca se sale de la etiqueta. Los colores son
     los de la marca, fijos: es lo que sale en el papel, también con el panel en el tema oscuro --}}
<style>
    .etv {
        position: relative;
        width: 60mm;
        height: 30mm;
        overflow: hidden;
        background: #fff;
        color: #001147;
        font-family: 'DejaVu Sans', sans-serif;
    }

    .etv div,
    .etv img {
        position: absolute;
        line-height: 1;
        white-space: nowrap;
    }

    /* El borde verde redondeado, como el de la etiqueta de las cajas de la oficina. Va 1 mm adentro de la línea de
       corte, así un corte que se corre un poco no se come el borde */
    .etv__borde {
        left: 1mm;
        top: 1mm;
        width: 57.3mm;
        height: 27.3mm;
        border: 0.35mm solid #00b383;
        border-radius: 2.2mm;
    }

    /* El cubo en su cuadrito y el nombre */
    .etv__icono {
        left: 3mm;
        top: 2.4mm;
        width: 4.2mm;
        height: 4.2mm;
    }

    .etv__marca {
        left: 8.4mm;
        top: 3.2mm;
        font-size: 7.8pt;
        font-weight: bold;
        letter-spacing: 0.8pt;
    }

    /* La dirección del sitio, a la derecha del nombre */
    .etv__web {
        left: 30mm;
        top: 3.5mm;
        width: 26.2mm;
        color: #00785a;
        font-size: 5.4pt;
        font-weight: bold;
        letter-spacing: 0.15pt;
        text-align: right;
    }

    /* La franja azul con su título */
    .etv__titulo {
        left: 3mm;
        top: 7.6mm;
        width: 54mm;
        height: 2.55mm;
        padding-top: 0.85mm;
        background: #001147;
        color: #fff;
        font-size: 4.9pt;
        font-weight: bold;
        letter-spacing: 0.9pt;
        text-align: center;
    }

    /* Los tres datos, cada uno con su renglón para escribir con lapicero */
    .etv__dato {
        left: 3mm;
        font-size: 6.6pt;
        font-weight: bold;
    }

    .etv__dato span {
        color: #00b383;
    }

    .etv__linea {
        left: 15.6mm;
        width: 41.4mm;
        height: 0;
        border-top: 0.25mm solid #a9b4d3;
    }

    .etv__d1 { top: 12.6mm; }
    .etv__d2 { top: 18.1mm; }
    .etv__d3 { top: 23.6mm; }
    .etv__l1 { top: 15.5mm; }
    .etv__l2 { top: 21mm; }
    .etv__l3 { top: 26.5mm; }
</style>
