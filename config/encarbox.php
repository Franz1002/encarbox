<?php

return [
    // V1: apagado. En la V2 se enciende cuando la API oficial de WhatsApp esté lista.
    'whatsapp_enabled' => env('WHATSAPP_ENABLED', false),

    // Imprimir solos el ticket y los talones al registrar (apágalo si no hay impresora)
    'imprimir_al_registrar' => env('IMPRIMIR_AL_REGISTRAR', true),

    // Nombre con el que compartiste la impresora en Windows
    'impresora_tickets' => env('IMPRESORA_TICKETS', 'TICKET'),

    // Fuentes para dibujar el talón (Windows las trae instaladas)
    'fuente_regular' => env('FUENTE_REGULAR', 'C:/Windows/Fonts/arial.ttf'),
    'fuente_negrita' => env('FUENTE_NEGRITA', 'C:/Windows/Fonts/arialbd.ttf'),

    // Datos que salen en el encabezado de los tickets
    'negocio' => [
        'nombre' => 'ENCARBOX',
        'lema' => 'Custodia y entrega de encomiendas',
        'direccion' => 'Calle Colombia #235 (Baptista y España)',
        'horario' => 'Lun a Dom 8:00 a 18:00',
        'celular' => '62208746',
    ],

    // Almacenaje: el costo del paquete cubre este número de días. Pasado ese plazo
    // se cobra de nuevo el mismo costo por cada período adicional.
    'periodo_dias' => (int) env('PERIODO_DIAS', 7),

    // Costo sugerido al registrar (se puede cambiar en cada paquete según el tamaño)
    'costo_por_defecto' => (float) env('COSTO_POR_DEFECTO', 3),

    // Líneas de términos al pie del ticket (se definen con los socios)
    'terminos' => [
        // 'No nos responsabilizamos por contenido no declarado.',
    ],
];