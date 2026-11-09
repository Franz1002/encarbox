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
    // Líneas de términos al pie del ticket (versión corta de /terminos)
    'terminos' => [
        'El almacenaje lo paga el destinatario al retirar,',
        'por cada ' . (int) env('PERIODO_DIAS', 7) . ' dias o fraccion.',
        'Retiro con codigo y celular del destinatario.',
        'Plazo maximo de custodia: 30 dias.',
        'No revisamos el contenido. No respondemos por',
        'contenido no declarado. Sin valor declarado,',
        'responsabilidad maxima Bs 100.',
        'Valores (dinero, joyas, documentos): solo en',
        'sobre cerrado y con valor declarado.',
    ],

    // Datos del sitio público (página web)
    // Datos del sitio público (página web)
    'sitio' => [
        'nombre' => 'Encarbox',
        'lema' => 'Custodia y entrega de encomiendas',
        'eslogan' => 'Tú vendes, nosotros entregamos.',
        'direccion' => 'Calle Colombia #235, entre calles Baptista y España',
        'horario' => 'Lunes a domingo, de 8:00 a 18:00',
        'whatsapp' => '59162208746',
        'telefonos' => ['62208746', '67547583'],
        'mapa_url' => 'https://www.google.com/maps/search/?api=1&query=-17.391183,-66.157566',
        'mapa_embed' => 'https://maps.google.com/maps?q=-17.391183,-66.157566&z=17&output=embed',
        'redes' => [
            'Instagram' => env('SITIO_INSTAGRAM', ''),
            'Facebook' => env('SITIO_FACEBOOK', ''),
            'TikTok' => env('SITIO_TIKTOK', ''),
        ],
        'plazo_custodia_dias' => 30,
        'plazo_abandono_dias' => 15,
        'tope_sin_valor_bs' => 100,
        'titular_legal' => env('SITIO_TITULAR_LEGAL', ''),
        'nit' => env('SITIO_NIT', ''),
    ],
];