<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'whatsapp' => [
        'token' => env('WHATSAPP_TOKEN'),
        'phone_number_id' => env('WHATSAPP_PHONE_NUMBER_ID'),
        'waba_id' => env('WHATSAPP_WABA_ID'),
        'verify_token' => env('WHATSAPP_VERIFY_TOKEN'),
        'app_secret' => env('WHATSAPP_APP_SECRET'),
        'version' => env('WHATSAPP_API_VERSION', 'v25.0'),
    ],

    // El mapa detallado del panel (Mapbox). La clave empieza con "pk." y es pública por diseño: viaja al
    // navegador. La cuenta de Encarbox se creó sin tarjeta: usa el token público predeterminado, que no
    // se puede restringir por dirección pero tampoco puede generar una factura. Sin clave se usa el mapa
    // propio. El uso se cuenta en App\Services\UsoMapas.
    'mapbox' => [
        'token' => env('MAPBOX_TOKEN'),
        // Los tipos de mapa que se eligen con el botón de capas del mapa. Uno vacío no se ofrece.
        // El satélite se quitó el 16 de noviembre de 2026: con la clave de Encarbox no cargó. Para probarlo
        // de nuevo: MAPBOX_ESTILO_SATELITE=mapbox://styles/mapbox/satellite-streets-v12
        'estilos' => [
            'calles' => env('MAPBOX_ESTILO_CALLES', 'mapbox://styles/mapbox/streets-v12'),
            'oscuro' => env('MAPBOX_ESTILO_OSCURO', 'mapbox://styles/mapbox/dark-v11'),
            'satelite' => env('MAPBOX_ESTILO_SATELITE'),
        ],
    ],

    // Distancia por calle para el precio del domicilio (App\Services\RutaPorCalle). La clave es gratuita
    // (cuenta en openrouteservice.org) y es secreta: va solo en el .env. Sin clave se usa la estimación.
    'openrouteservice' => [
        'key' => env('ORS_API_KEY'),
        'perfil' => env('ORS_PERFIL', 'driving-car'),
        // Solo si el servicio vuelve a cambiar de dirección, como en noviembre de 2026. Vacío: la de RutaPorCalle::URL
        'url' => env('ORS_URL'),
    ],

    // La lectura de las etiquetas con la cámara del celular (App\Services\LecturaEtiquetas, desde el 2 de diciembre):
    // OCR.space, gratis (lo eligió Franz: «tiene que ser gratis»), con 25.000 fotos al mes y sin tarjeta. La clave llega
    // al correo al registrarse en ocr.space/ocrapi/freekey; va solo en el .env, puesta con scripts/hosting/clave-lectura.sh.
    // Sin clave, la foto llega igual a la PC y los datos se escriben mirándola
    'ocrspace' => [
        'key' => env('OCR_SPACE_KEY'),
        // Los motores que se prueban, en orden: el 3 lee la letra a mano; el 2, la impresa. Si uno falla, el siguiente
        'motores' => env('OCR_SPACE_MOTORES', '3,2'),
        // Solo si OCR.space cambia de dirección. Vacío: la del plan gratis (LecturaEtiquetas::URL)
        'url' => env('OCR_SPACE_URL'),
    ],

];
