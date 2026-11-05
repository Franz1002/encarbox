<?php

return [
    // V1: apagado. En la V2 se enciende cuando la API oficial de WhatsApp esté lista.
    'whatsapp_enabled' => env('WHATSAPP_ENABLED', false),

    // Nombre con el que compartiste la impresora en Windows
    'impresora_tickets' => env('IMPRESORA_TICKETS', 'TICKET'),
];