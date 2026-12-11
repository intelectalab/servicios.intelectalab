<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Pasarelas de pago del portal
    |--------------------------------------------------------------------------
    |
    | Código => clase que cumple App\Modules\Finance\Gateways\PaymentGateway.
    | Cada empresa conecta las que quiera en Finanzas → Pasarelas de pago, con sus credenciales
    | en el Credential Vault; el cliente elige en el portal entre las que estén activas.
    |
    | Quitar una de aquí la deja de ofrecer sin tocar la base: las conexiones se conservan.
    |
    */

    'providers' => [
        'izipay' => \App\Modules\Finance\Gateways\Providers\IzipayGateway::class,
        'mercadopago' => \App\Modules\Finance\Gateways\Providers\MercadoPagoGateway::class,
        'paypal' => \App\Modules\Finance\Gateways\Providers\PayPalGateway::class,
    ],

    /*
    | A dónde vuelve el cliente desde la pasarela. Se completa con el dominio del portal.
    */
    'return_path' => '/portal/invoices?pago=ok',
    'cancel_path' => '/portal/invoices?pago=cancelado',
];
