<?php

return [
    /*
    | Servicio que consulta el padrón de RUC (SUNAT) y de DNI (Reniec).
    |
    |   fake   No sale a la red: reconoce unos pocos documentos fijos (ver FakePartyLookupProvider).
    |          Es lo que usan las pruebas y sirve para la demostración.
    |
    |   http   Servicio real. Hay que llenar url_ruc, url_dni y token de abajo. En el Perú estos
    |          servicios se contratan por volumen de consultas; el sistema guarda en caché cada
    |          respuesta (ver `cache_hours`) para no pagar dos veces por el mismo RUC.
    */
    'driver' => env('PARTY_LOOKUP_DRIVER', 'fake'),

    /*
    | Direcciones del servicio. Solo https y puerto 443. El número va como parámetro de consulta
    | con el nombre de `query_parameter`.
    */
    'url_ruc' => env('PARTY_LOOKUP_URL_RUC', ''),
    'url_dni' => env('PARTY_LOOKUP_URL_DNI', ''),
    'token' => env('PARTY_LOOKUP_TOKEN'),
    'query_parameter' => env('PARTY_LOOKUP_QUERY', 'numero'),
    'timeout' => (int) env('PARTY_LOOKUP_TIMEOUT', 8),

    /*
    | Qué campo del JSON del proveedor corresponde a cada dato. Se pueden poner varios nombres
    | separados por coma y se toma el primero que venga con contenido; así el mismo mapa sirve
    | para proveedores que nombran distinto. Los valores de abajo son los nombres más comunes
    | entre los servicios peruanos: confírmalos con la documentación del que contrates.
    */
    'fields' => [
        'name' => env('PARTY_LOOKUP_FIELD_NAME', 'razonSocial,nombre,nombre_o_razon_social,nombreCompleto'),
        'trade_name' => env('PARTY_LOOKUP_FIELD_TRADE_NAME', 'nombreComercial'),
        'address' => env('PARTY_LOOKUP_FIELD_ADDRESS', 'direccion,domicilioFiscal'),
        'status' => env('PARTY_LOOKUP_FIELD_STATUS', 'estado'),
        'condition' => env('PARTY_LOOKUP_FIELD_CONDITION', 'condicion'),
        'given_names' => env('PARTY_LOOKUP_FIELD_GIVEN_NAMES', 'nombres'),
        // Los dos apellidos por separado, como los guarda la ficha de persona.
        'paternal_surname' => env('PARTY_LOOKUP_FIELD_PATERNAL_SURNAME', 'apellidoPaterno,apellido_paterno'),
        'maternal_surname' => env('PARTY_LOOKUP_FIELD_MATERNAL_SURNAME', 'apellidoMaterno,apellido_materno'),
    ],

    /*
    | Horas que se guarda en caché una respuesta. El padrón cambia poco y la consulta se paga, así
    | que conviene que sea alto; pero el estado de un RUC (activo, baja, no habido) sí cambia, y
    | por eso no es indefinido. La caché es común a todas las empresas: un RUC es público y no
    | pertenece a ninguna.
    */
    'cache_hours' => (int) env('PARTY_LOOKUP_CACHE_HOURS', 72),
];
