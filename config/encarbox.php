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

    // Días de almacenaje sin recargo
    'dias_gratis' => 7,

    // Líneas de términos al pie del ticket (se definen con los socios)
    'terminos' => [
        // 'No nos responsabilizamos por contenido no declarado.',
    ],
];