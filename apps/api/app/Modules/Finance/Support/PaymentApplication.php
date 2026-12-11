<?php

namespace App\Modules\Finance\Support;

use App\Modules\Accounting\Support\Posting;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentAllocation;
use App\Modules\Finance\Models\Receivable;
use App\Modules\Finance\Models\ReceivableMovement;
use App\Services\AuditLogger;
use App\Services\LocalTime;
use Illuminate\Support\Facades\DB;

/**
 * Aplicación de un cobro a cuentas por cobrar: una sola implementación, para que el dinero se
 * mueva igual venga de donde venga. La usan la pantalla de Cobros (una persona registra el cobro)
 * y la confirmación de una pasarela de pago (no hay persona: `$userId` va en null).
 *
 * Se extrajo de `PaymentController` sin cambiarle el comportamiento.
 */
class PaymentApplication
{
    /** Lo aplicado del cobro a cuentas por cobrar. */
    public static function allocated(Payment $payment): float
    {
        return round((float) DB::table('payment_allocations')->where('payment_id', $payment->id)->sum('amount'), 2);
    }

    /** Lo que queda del cobro sin aplicar ni reembolsar. */
    public static function free(Payment $payment): float
    {
        return round((float) $payment->amount - (float) $payment->refunded_amount - self::allocated($payment), 2);
    }

    public static function statusOf(Payment $payment): string
    {
        $allocated = self::allocated($payment);

        return match (true) {
            (float) $payment->refunded_amount >= (float) $payment->amount - 0.009 => 'REFUNDED',
            $allocated < 0.01 => 'CONFIRMED',
            $allocated + (float) $payment->refunded_amount >= (float) $payment->amount - 0.009 => 'ALLOCATED',
            default => 'PARTIALLY_ALLOCATED',
        };
    }

    /**
     * Reparte el saldo libre del cobro entre cuentas por cobrar del cliente y de su moneda, la
     * más antigua primero. Devuelve lo aplicado. Debe llamarse dentro de una transacción.
     *
     * @param  string[]|null  $receivableIds  cuentas elegidas; null = todas las pendientes
     * @param  ?string  $userId  quien lo registra; null cuando lo confirma una pasarela
     */
    public static function apply(Payment $payment, ?array $receivableIds, ?string $userId): float
    {
        $available = self::free($payment);

        // Por su modelo: solo las cuentas que la persona alcanza. Se bloquean hasta terminar.
        $targets = Receivable::query()
            ->where('customer_id', $payment->customer_id)->where('currency', $payment->currency)->whereIn('status', Receivable::OPEN)
            ->when($receivableIds !== null, fn ($q) => $q->whereIn('id', $receivableIds))
            ->orderByRaw('due_date ASC NULLS LAST')->orderBy('created_at')->orderBy('id')
            ->lockForUpdate()->get();

        $applied = 0.0;
        foreach ($targets as $receivable) {
            if ($available < 0.01) {
                break;
            }
            $amount = round(min($available, (float) $receivable->balance_amount), 2);
            if ($amount < 0.01) {
                continue;
            }

            // En dólares la cuenta nació al tipo de cambio de la emisión y se cobra al del día del cobro.
            $difference = 0.0;
            if ($payment->currency === 'USD' && $payment->exchange_rate) {
                $issuedAt = (float) DB::table('invoices')->where('id', $receivable->invoice_id)->value('exchange_rate');
                $difference = $issuedAt > 0 ? round($amount * ((float) $payment->exchange_rate - $issuedAt), 2) : 0.0;
            }

            $allocation = PaymentAllocation::where('payment_id', $payment->id)->where('receivable_id', $receivable->id)->first();
            if ($allocation) {
                $allocation->update(['amount' => round((float) $allocation->amount + $amount, 2), 'fx_difference_pen' => round((float) $allocation->fx_difference_pen + $difference, 2)]);
            } else {
                PaymentAllocation::create([
                    'tenant_id' => $payment->tenant_id, 'payment_id' => $payment->id, 'receivable_id' => $receivable->id,
                    'amount' => $amount, 'fx_difference_pen' => $difference,
                ]);
            }
            // El saldo y el estado de la cuenta los actualiza la base con este movimiento.
            $movement = ReceivableMovement::create([
                'tenant_id' => $payment->tenant_id, 'receivable_id' => $receivable->id, 'movement_type' => 'PAYMENT',
                'amount' => -1 * $amount, 'reference' => $payment->payment_number, 'payment_id' => $payment->id, 'created_by' => $userId,
            ]);
            // La diferencia de cambio de esta aplicación va al libro diario.
            Posting::receivableFx($payment->tenant_id, $movement->id, $difference, LocalTime::today()->toDateString(), $payment->payment_number, $payment->customer_id, $userId);

            $available = round($available - $amount, 2);
            $applied = round($applied + $amount, 2);
        }

        if ($applied >= 0.01) {
            $previous = $payment->status;
            $payment->update(['status' => self::statusOf($payment)]);
            AuditLogger::log(
                tenantId: $payment->tenant_id,
                userId: $userId,
                action: 'payment.allocate',
                entityType: 'Payment',
                entityId: $payment->id,
                metadata: array_filter([
                    'from' => $previous !== $payment->status ? $previous : null,
                    'to' => $previous !== $payment->status ? $payment->status : null,
                    'amount' => $applied,
                ]),
            );
        }

        return $applied;
    }
}
