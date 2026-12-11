<?php

namespace App\Modules\Finance\Gateways;

/** En qué quedó un pago según el proveedor. Es lo único que el ERP deja decidir a la pasarela. */
final class PaymentOutcome
{
    private function __construct(
        /** PAID, PENDING, FAILED o CANCELLED. */
        public readonly string $status,
        /** Importe que el proveedor dice haber cobrado, en la moneda de abajo. */
        public readonly ?float $amount = null,
        public readonly ?string $currency = null,
        /** Identificador del pago del lado del proveedor: va al cobro como número de operación. */
        public readonly ?string $reference = null,
        public readonly ?string $message = null,
        /** Respuesta completa, para guardarla. Sin secretos. */
        public readonly array $raw = [],
    ) {}

    public static function paid(float $amount, string $currency, ?string $reference, ?string $message = null, array $raw = []): self
    {
        return new self('PAID', $amount, $currency, $reference, $message, $raw);
    }

    public static function pending(?string $message = null, ?string $reference = null, array $raw = []): self
    {
        return new self('PENDING', null, null, $reference, $message ?? 'El pago está en proceso.', $raw);
    }

    public static function failed(?string $message = null, ?string $reference = null, array $raw = []): self
    {
        return new self('FAILED', null, null, $reference, $message ?? 'El pago no se completó.', $raw);
    }

    public static function cancelled(?string $message = null, array $raw = []): self
    {
        return new self('CANCELLED', null, null, null, $message ?? 'El cliente canceló el pago.', $raw);
    }

    public function paidOk(): bool
    {
        return $this->status === 'PAID';
    }
}
