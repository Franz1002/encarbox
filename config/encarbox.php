<?php

return [
    // La demo (desde el 24 de noviembre, a pedido de Franz: para capacitar y para su currículum). Solo en una copia
    // aparte, como demo.encarbox.org, con su propia base: nunca en el sistema de verdad. Con DEMO=true nada sale a
    // clientes de verdad: los WhatsApp y los tickets se muestran en la pantalla, se entra con un botón por rol y
    // hay una pantalla para hacer de cliente (App\Support\Demo). Mira "Demo" en CLAUDE.md.
    'demo' => (bool) env('DEMO', false),

    // Respuesta automática del número de avisos (máximo una vez cada 24 h por cliente). Desde que el
    // personal lee y responde en el panel (Conversaciones), ya no manda al cliente a otro número:
    // le dice que lo leyeron, y deja los otros dos por si es urgente y nadie mira el panel ese día.
    'whatsapp_respuesta_automatica' => "Hola, gracias por escribir a Encarbox. Recibimos su mensaje y le responderemos por aquí en horario de oficina.\n\n"
        // Los números solos (4 de diciembre): WhatsApp los deja tocar, y las direcciones wa.me se veían largas
        . 'Si es urgente, escríbanos al WhatsApp 62208746 o al 67547583.',
    // API oficial de WhatsApp (V2)
    'whatsapp_api_enabled' => env('WHATSAPP_API_ENABLED', false),

    // Plantillas aprobadas por Meta
    'whatsapp_plantillas' => [
        'idioma' => 'es',
        // Desde el 30 de noviembre, las nuevas (App\Services\WhatsApp\PlantillasNuevas): el horario y el almacenaje como
        // variables y el domicilio primero. Las de antes eran aviso_paquete_con_pdf y aviso_paquete_destinatario
        'aviso_con_pdf' => env('WA_PLANTILLA_AVISO_PDF', 'aviso_paquete_pdf_v2'),
        'aviso_solo_texto' => env('WA_PLANTILLA_AVISO_TEXTO', 'aviso_paquete_texto_v2'),
        // Desde el 4 de diciembre, la del ticket como imagen (PlantillasNuevas::AVISO_IMAGEN): se usa sola cuando Meta
        // la aprueba; mientras tanto, la del PDF. Vacía, nunca
        'aviso_con_imagen' => env('WA_PLANTILLA_AVISO_IMAGEN', 'aviso_paquete_imagen_v3'),
        // Desde el 9 de diciembre, la de un pedido de la tienda a domicilio (PlantillasNuevas::AVISO_DOMICILIO): pide la
        // ubicación de una vez. Se usa sola cuando Meta la aprueba; mientras tanto, el aviso de siempre. Vacía, nunca
        'aviso_domicilio' => env('WA_PLANTILLA_AVISO_DOMICILIO', 'aviso_paquete_domicilio_v1'),
        // Desde el 21 de diciembre (5a), las de cada sucursal (PlantillasNuevas::DE_SUCURSAL): la dirección, el horario y
        // el celular de consultas de la sucursal del paquete. Cada una se usa sola cuando Meta la aprueba; mientras tanto,
        // las de arriba. Vacía, nunca
        'aviso_imagen_sucursal' => env('WA_PLANTILLA_AVISO_IMAGEN_SUCURSAL', 'aviso_paquete_imagen_v4'),
        'aviso_texto_sucursal' => env('WA_PLANTILLA_AVISO_TEXTO_SUCURSAL', 'aviso_paquete_texto_v3'),
        'aviso_domicilio_sucursal' => env('WA_PLANTILLA_AVISO_DOMICILIO_SUCURSAL', 'aviso_paquete_domicilio_v2'),
        // Comprobante para el remitente: encabezado con PDF y las variables
        // nombre_remitente, cantidad_paquetes y numero_recibo
        'comprobante_remitente' => env('WA_PLANTILLA_COMPROBANTE', 'comprobante_remitente'),
    ],

    // Lo que cobra Meta por cada plantilla entregada, en dólares, para Bolivia ("Resto de Latinoamérica"),
    // vigente desde el 1 de octubre de 2026. Solo se usa para estimar el gasto cuando Meta no da su cifra
    // (pantalla "Costos y límite"). Si Meta cambia la tarifa, se cambia aquí.
    // Utilidad, USD 0,0113 desde el 3 de diciembre (antes 0,013): lo confirman las estadísticas de Meta
    // del 5 de septiembre al 3 de diciembre de 2026, 197 plantillas de utilidad por USD 2,23.
    'whatsapp_tarifas' => [
        'utility' => 0.0113,
        'authentication' => 0.0113,
        'marketing' => 0.0851,
    ],

    // Enviar solo, al registrar, el comprobante al remitente (un mensaje por recibo).
    // Va aparte de whatsapp_api_enabled: se enciende recién cuando Meta aprueba su plantilla.
    'whatsapp_comprobante_remitente' => env('WHATSAPP_COMPROBANTE_REMITENTE', false),

    // Imprimir solos el ticket y los talones al registrar (apágalo si no hay impresora)
    'imprimir_al_registrar' => env('IMPRIMIR_AL_REGISTRAR', true),

    // Nombre con el que compartiste la impresora en Windows
    'impresora_tickets' => env('IMPRESORA_TICKETS', 'TICKET'),

    // Cómo llega el ticket a la térmica:
    //  "directa": el sistema corre en la misma PC que tiene la impresora (como en la oficina sin hosting).
    //  "cola": el sistema está en el hosting y no llega a la impresora. Deja cada ticket en espera y
    //          la PC de la oficina lo pide y lo imprime con `php artisan impresion:atender`.
    'impresion' => env('IMPRESION', 'directa'),

    // Para la cola: la dirección del sistema en el hosting (solo hace falta en la PC de la oficina)
    // y la clave que comparten el hosting y esa PC. La clave es secreta: va en los dos .env.
    'impresion_url' => env('IMPRESION_URL'),
    'impresion_token' => env('IMPRESION_TOKEN'),

    // La tienda en línea (sistema aparte, mira "Tienda en línea") trae de aquí a sus vendedoras: nombre, celular y logo.
    // La clave la comparten los dos .env (aquí TIENDA_TOKEN; en la tienda, ENCARBOX_TOKEN). Sin clave, la consulta no existe.
    'tienda_token' => env('TIENDA_TOKEN'),

    // Fuentes para dibujar el talón. En Windows, Arial. En el hosting (Linux), Liberation Sans,
    // que viene con el proyecto y mide lo mismo que Arial: el talón sale igual.
    'fuente_regular' => env('FUENTE_REGULAR', PHP_OS_FAMILY === 'Windows'
        ? 'C:/Windows/Fonts/arial.ttf'
        : resource_path('fuentes/LiberationSans-Regular.ttf')),
    'fuente_negrita' => env('FUENTE_NEGRITA', PHP_OS_FAMILY === 'Windows'
        ? 'C:/Windows/Fonts/arialbd.ttf'
        : resource_path('fuentes/LiberationSans-Bold.ttf')),

    // Datos que salen en el encabezado de los tickets. Desde el 21 de diciembre, la dirección, el horario y el celular
    // salen de la sucursal principal (Administración → Sucursales, App\Services\Sucursales::aplicarAConfig): los de
    // aquí, y los de 'oficina' y 'sitio' que dicen lo mismo, son solo lo que queda si la tabla todavía no existe
    'negocio' => [
        'nombre' => 'ENCARBOX',
        'lema' => 'Custodia y entrega de encomiendas',
        'direccion' => 'Calle Colombia #235 (Baptista y España)',
        // En el ticket térmico va en una línea con el celular: «Calle Colombia #235 · Cel 62208746»
        'direccion_corta' => 'Calle Colombia #235',
        // Va en el ticket térmico (línea de 48 letras: si no entra, la impresora la parte en cualquier letra) y en
        // el comprobante en PDF: corto. Desde el 28 de noviembre, con el domingo. Desde el 21 de diciembre se arma solo
        // con el horario de la sucursal (App\Services\Sucursales::corto), más parejo: este queda solo si no hay tabla
        'horario' => 'Lun-Vie 9-19 · Sab 9-17 · Dom 9-14',
        'celular' => '62208746',
    ],
    // Ubicación de la oficina (para medir la distancia de los domicilios)
    'oficina' => [
        'lat' => -17.391183,
        'lng' => -66.157566,
    ],

    // Almacenaje: el costo del paquete cubre este número de días. Pasado ese plazo
    // se cobra de nuevo el mismo costo por cada período adicional.
    'periodo_dias' => (int) env('PERIODO_DIAS', 7),

    // Hasta este día (incluido, hora de Bolivia), el almacenaje es una sola tarifa, aunque el paquete lleve más
    // semanas: el paro del transporte de fines de noviembre de 2026 (sin micros ni trufis, la gente no podía venir).
    // Lo pidió Franz el 3 de diciembre: para todos los paquetes, también el almacenaje que se suma a un domicilio.
    // Desde el día siguiente vuelve la cuenta de siempre, desde el registro. null: sin tope.
    'almacenaje_una_tarifa_hasta' => '2026-12-05',

    // Costo sugerido al registrar (se puede cambiar en cada paquete según el tamaño)
    'costo_por_defecto' => (float) env('COSTO_POR_DEFECTO', 3),

    // Los precios que se eligen con un toque al lado de la tarifa, en Registrar y Editar (5 de diciembre, a pedido de
    // Franz: Bs 2 para los más chicos). Solo en el sistema: los del sitio web son los de sitio.tarifas
    'tarifas_rapidas' => [2, 3, 5, 7],

    // Lo que más se escribe en la descripción, de un toque (22 de diciembre, a pedido de Franz: casi siempre es «Varios»)
    'descripciones_rapidas' => ['Varios', 'Artículos del hogar', 'Electrónicos', 'Accesorios'],

    // Los adornos del sitio público (22 de diciembre, a pedido de Franz; App\Support\Fiestas). Días de Bolivia, los dos
    // incluidos: se encienden y se apagan solos. Para el año que viene, basta cambiar las fechas y los saludos
    'fiestas' => [
        'navidad' => [
            'desde' => '2026-12-22',
            'hasta' => '2026-12-26',
            'saludo' => 'Felices fiestas te desea Encarbox',
            'saludo_usted' => 'Felices fiestas le desea Encarbox',
        ],
        'ano-nuevo' => [
            'desde' => '2026-12-27',
            'hasta' => '2027-01-04',
            'saludo' => 'Feliz Año Nuevo 2027 te desea Encarbox',
            'saludo_usted' => 'Feliz Año Nuevo 2027 le desea Encarbox',
        ],
    ],

    // Líneas de términos al pie del recibo del remitente (lo completo está en /terminos del sitio). Que se retira con el
    // código y el celular ya lo dice el recibo, junto al código (20 de noviembre: recibos más cortos)
    'terminos' => [
        'No respondemos por contenido no declarado.',
    ],

    // Datos del sitio público (página web)
    'sitio' => [
        'nombre' => 'Encarbox',
        'lema' => 'Custodia y entrega de encomiendas',
        'eslogan' => 'Tú vendes, nosotros entregamos.',
        'direccion' => 'Calle Colombia #235, entre calles Baptista y España',
        // El horario en una frase (sin punto final: va dentro de oraciones y en el WhatsApp de "Retiro en oficina").
        // Desde el 28 de noviembre de 2026 (lo pidió Franz): de lunes a viernes de 9:00 a 19:00, los sábados de 9:00 a
        // 17:00 y, por primera vez, los domingos de 9:00 a 14:00
        'horario' => 'Lunes a viernes de 9:00 a 19:00, sábados de 9:00 a 17:00 y domingos de 9:00 a 14:00',
        // El mismo horario por tramos: para mostrarlo en líneas, para los buscadores (Google lo usa para decir si la
        // oficina está abierta), para el mensaje de los 7 días y para saber si la oficina está abierta
        // (App\Support\Horario: los avisos al celular y la impresora). Si cambia el de arriba, cambiar también este.
        'horarios' => [
            ['dias' => 'Lunes a viernes', 'horas' => 'de 9:00 a 19:00', 'semana' => ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'], 'abre' => '09:00', 'cierra' => '19:00'],
            ['dias' => 'Sábados', 'horas' => 'de 9:00 a 17:00', 'semana' => ['Saturday'], 'abre' => '09:00', 'cierra' => '17:00'],
            ['dias' => 'Domingos', 'horas' => 'de 9:00 a 14:00', 'semana' => ['Sunday'], 'abre' => '09:00', 'cierra' => '14:00'],
        ],
        'whatsapp' => '59162208746',
        // El número que atiende el sistema (la API de Meta), no una persona. «Pedir mi enlace» de los vendedores va ahí
        // (21 de diciembre): el sistema le contesta solo con su enlace (App\Services\EnlaceVendedor::pidioSuEnlace)
        'whatsapp_sistema' => '59169769192',
        'telefonos' => ['62208746', '67547583'],
        'mapa_url' => 'https://www.google.com/maps/search/?api=1&query=-17.391183,-66.157566',
        // Las direcciones de las redes se cargan en el .env. Una red sin dirección no aparece
        // en el sitio; WhatsApp aparece siempre.
        'redes' => [
            'Instagram' => env('SITIO_INSTAGRAM', ''),
            'Facebook' => env('SITIO_FACEBOOK', ''),
            'TikTok' => env('SITIO_TIKTOK', ''),
        ],
        // Lo que paga el destinatario por el almacenaje, según el tamaño (el tarifario de los afiches).
        // Es por cada período de periodo_dias. Si cambian los precios, se cambian aquí.
        'tarifas' => [
            ['nombre' => 'Paquetes y cajas pequeñas a medianas', 'detalle' => 'Hasta 30 × 30 × 30 cm', 'bs' => 3],
            ['nombre' => 'Contenedor Encarbox', 'detalle' => 'El volumen de una bolsa negra', 'bs' => 5],
            ['nombre' => 'Pedidos voluminosos o de varios ítems', 'detalle' => 'Más que un contenedor', 'bs' => 7],
        ],
        // El «desde Bs 18» del domicilio ya no va aquí: sale de Zonas y precios (CotizarDomicilio::desde)
        // La sucursal que está por abrir: el sitio dice «Muy pronto» y anota a las tiendas de allá (ProximaSucursal). Se
        // apaga sola al activarla en Administración → Sucursales, o dejándolo vacío
        'proxima_sucursal' => 'Quillacollo',
        // Recojo sin costo para el vendedor que junta al menos esta cantidad de pedidos
        'recojo_gratis_desde' => 10,
        // Una promoción, desde menos hasta un día (App\Services\RecojoGratis): ['desde' => 5, 'hasta' => '2026-12-31',
        // 'motivo' => 'Por Navidad']. null: ninguna. La de Navidad la quitó Franz el mismo 22 de diciembre: se mantiene en 10
        'recojo_promocion' => null,
        'plazo_custodia_dias' => 30,
        'plazo_abandono_dias' => 15,
        // El enlace de la ficha de Encarbox en Google que abre la ventana para dejar una reseña (Perfil de Empresa →
        // «Pedir reseñas»; lo pasó Franz el 27 de noviembre). Va en el seguimiento de un paquete entregado y en la página
        // del vendedor (parciales/resena-google.blade.php). Vacío, no se pide reseña en ningún lado
        'resenas_google' => 'https://g.page/r/CZe8J6hdtkp4ECE/review',
        'tope_sin_valor_bs' => 100,
        'titular_legal' => env('SITIO_TITULAR_LEGAL', ''),
        'nit' => env('SITIO_NIT', ''),
    ],

    // El respaldo de cada noche (scripts/hosting/respaldo-encarbox.sh) deja aquí cómo le fue. Si falla, o si
    // pasan estas horas sin uno bueno, el panel se lo avisa al superusuario (App\Services\EstadoRespaldo)
    'respaldo' => [
        'estado' => storage_path('app/respaldo.json'),
        'horas_sin_respaldo' => 30,
    ],

    // Los casilleros del mueble (App\Services\Casilleros, desde el 19 de noviembre). Son solo los valores con los
    // que empieza "Armar los casilleros": después se cambian en la pantalla Casilleros (ajuste "casilleros")
    'casilleros' => [
        'filas' => ['A', 'B', 'C', 'D', 'E', 'F', 'G'],
        'columnas' => 13,
        // Cuántos paquetes chicos entran en un casillero
        'lugares' => 5,
        // Cuánto ocupa un paquete según su tarifa, que ya dice el tamaño: hasta Bs 3, 1 lugar; hasta Bs 5 (un
        // contenedor), 2. Lo que paga más (lo voluminoso) ocupa el casillero entero
        'tarifas' => [
            ['hasta' => 3, 'lugares' => 1],
            ['hasta' => 5, 'lugares' => 2],
        ],
        // Adonde va lo que no entra en ningún casillero, en orden: el sistema propone el primero y los demás se eligen
        // en la lista del registro (Franz, 19 de noviembre: "piso o mesa")
        'otros' => ['PISO', 'MESA'],
    ],

    // Registrar con la cámara del celular (App\Services\CapturaEtiquetas, desde el 2 de diciembre). Cada foto leída gasta
    // del cupo gratis de OCR.space (25.000 al mes, unas 800 por día): pasado este número en un día no se lee ninguna más
    // (la foto llega igual a la PC). Así un celular que se trabe mandando fotos no se come el cupo del mes
    'capturas' => [
        'lecturas_por_dia' => (int) env('ETIQUETAS_LECTURAS_POR_DIA', 400),
    ],
];