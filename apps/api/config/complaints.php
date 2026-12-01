<?php

/**
 * Libro de Reclamaciones de la plataforma (Ley 29571): datos del proveedor que van en cada hoja y
 * plazo de respuesta. Se pueden cambiar por .env sin tocar el código.
 */
return [
    'provider_name' => env('COMPLAINTS_PROVIDER_NAME', 'GRUPO DE SOLUCIONES CREATIVAS'),
    'provider_ruc' => env('COMPLAINTS_PROVIDER_RUC', '20607431117'),
    'provider_address' => env('COMPLAINTS_PROVIDER_ADDRESS', 'Lima, Perú'),
    // Días hábiles para responder (el reglamento fija 15, improrrogables).
    'response_days' => (int) env('COMPLAINTS_RESPONSE_DAYS', 15),
    // A quién avisar de una hoja nueva además de los superadmins (opcional).
    'notify_email' => env('COMPLAINTS_NOTIFY_EMAIL'),
];
