<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\ExchangeRate;
use App\Modules\Finance\Support\Billing;
use App\Modules\Finance\Support\Recurrence;
use App\Modules\Finance\Support\Treasury;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Services\LocalTime;
use Illuminate\Support\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Finanzas → Flujo de caja proyectado (P-TRE-02): 13 semanas desde hoy, en soles.
 *
 * - Saldo inicial: las cuentas de banco y caja (sin la cuenta de detracciones, que solo paga tributos).
 * - Entradas: cuentas por cobrar por vencer (por su vencimiento) y los ciclos de los servicios
 *   recurrentes vigentes, que se cobrarán a los días de crédito del cliente.
 * - Salidas: cuentas por pagar por vencer (su saldo, detracción incluida) y las órdenes de compra
 *   aprobadas sin facturar (por su fecha requerida o a 30 días de aprobadas).
 * - Lo vencido (por cobrar y por pagar) va aparte: la pantalla decide si sumarlo a la primera semana.
 * - En dólares se convierte con el tipo de cambio de venta de hoy. Es solo de consulta: no guarda nada.
 */
class CashFlowController extends Controller
{
    public const WEEKS = 13;

    private const EXCLUDED = ['DETRACTION'];

    public function index(Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $today = LocalTime::today();
        $end = $today->copy()->addDays(self::WEEKS * 7 - 1);
        $rate = (float) (ExchangeRate::current('USD')?->sell ?? 0);
        $pen = fn (float $amount, string $currency) => $currency === 'USD' ? ($rate > 0 ? round($amount * $rate, 2) : 0.0) : round($amount, 2);
        $missingRate = false;

        // Saldo inicial.
        $accounts = DB::table('financial_accounts')->where('tenant_id', $tenantId)->where('status', 'ACTIVE')
            ->orderBy('account_type')->orderBy('name')
            ->get(['id', 'name', 'account_type', 'currency', DB::raw(Treasury::BALANCE.' AS balance')]);
        $opening = 0.0;
        $detraction = 0.0;
        $accountRows = [];
        foreach ($accounts as $account) {
            $missingRate = $missingRate || ($account->currency === 'USD' && $rate <= 0 && (float) $account->balance != 0.0);
            $value = $pen((float) $account->balance, $account->currency);
            if (in_array($account->account_type, self::EXCLUDED, true)) {
                $detraction += $value;
            } else {
                $opening += $value;
            }
            $accountRows[] = ['name' => $account->name, 'type' => $account->account_type, 'currency' => $account->currency,
                'balance' => round((float) $account->balance, 2), 'pen' => $value, 'counts' => ! in_array($account->account_type, self::EXCLUDED, true)];
        }

        $items = [];
        $add = function (string $kind, string $date, float $amount, string $currency, string $reference, ?string $party, ?string $link) use (&$items, $pen, $rate, &$missingRate) {
            if ($amount == 0.0) {
                return;
            }
            $missingRate = $missingRate || ($currency === 'USD' && $rate <= 0);
            $items[] = ['kind' => $kind, 'date' => $date, 'amount' => round($amount, 2), 'currency' => $currency, 'pen' => $pen($amount, $currency),
                'reference' => $reference, 'party' => $party, 'link' => $link];
        };
        $customer = "(SELECT COALESCE(o.trade_name, o.legal_name, concat_ws(' ', p.given_names, p.family_name)) FROM customers c
            LEFT JOIN organizations o ON o.party_id = c.party_id LEFT JOIN persons p ON p.party_id = c.party_id WHERE c.id = %s)";
        $supplier = "(SELECT COALESCE(o.trade_name, o.legal_name, concat_ws(' ', p.given_names, p.family_name)) FROM suppliers s
            LEFT JOIN organizations o ON o.party_id = s.party_id LEFT JOIN persons p ON p.party_id = s.party_id WHERE s.id = %s)";

        // Cuentas por cobrar con saldo.
        DB::table('receivables')->join('invoices', 'invoices.id', '=', 'receivables.invoice_id')
            ->where('receivables.tenant_id', $tenantId)->whereIn('receivables.status', ['OPEN', 'PARTIAL'])->where('receivables.balance_amount', '>', 0)
            ->where(fn ($q) => $q->whereNull('receivables.due_date')->orWhere('receivables.due_date', '<=', $end->toDateString()))
            ->get(['receivables.id', 'receivables.due_date', 'receivables.balance_amount', 'receivables.currency', 'invoices.invoice_number',
                DB::raw(sprintf($customer, 'receivables.customer_id').' AS party')])
            ->each(fn ($r) => $add(($r->due_date && $r->due_date < $today->toDateString()) ? 'OVERDUE_RECEIVABLE' : 'RECEIVABLE',
                $r->due_date ?? $today->toDateString(), (float) $r->balance_amount, $r->currency, (string) $r->invoice_number, $r->party, '/receivables'));

        // Ciclos recurrentes: se facturan en su fecha y se cobran a los días de crédito del cliente.
        $instances = DB::table('recurring_service_instances as i')
            ->join('contracted_services as cs', 'cs.id', '=', 'i.contracted_service_id')
            ->join('services as s', 's.id', '=', 'cs.service_id')
            ->leftJoin('customers as c', 'c.id', '=', 'i.customer_id')
            ->where('i.tenant_id', $tenantId)->where('i.status', 'ACTIVE')->whereNotNull('i.next_cycle_date')
            ->get(['i.id', 'i.next_cycle_date', 'i.frequency', 'i.interval_value', 'i.unit_price', 'i.quantity', 'i.currency', 'i.end_date',
                's.name as service', 'c.payment_terms_days', DB::raw(sprintf($customer, 'i.customer_id').' AS party')]);
        foreach ($instances as $instance) {
            $terms = $instance->payment_terms_days !== null ? (int) $instance->payment_terms_days : Billing::DEFAULT_TERMS_DAYS;
            $cycle = Carbon::parse($instance->next_cycle_date);
            for ($guard = 0; $guard < 120 && $cycle->lte($end); $guard++) {
                if ($instance->end_date && $cycle->toDateString() > $instance->end_date) {
                    break;
                }
                $collect = $cycle->copy()->addDays($terms);
                if ($collect->gte($today) && $collect->lte($end)) {
                    $add('RECURRING', $collect->toDateString(), Billing::withTax((float) $instance->unit_price * (float) $instance->quantity),
                        $instance->currency ?: 'PEN', "{$instance->service} · ciclo {$cycle->format('d/m/Y')}", $instance->party, "/recurring/{$instance->id}");
                }
                $cycle = Recurrence::nextDate($cycle, (string) $instance->frequency, (int) ($instance->interval_value ?: 1));
            }
        }

        // Cuentas por pagar con saldo.
        DB::table('payables')->join('supplier_invoices as si', 'si.id', '=', 'payables.supplier_invoice_id')
            ->where('payables.tenant_id', $tenantId)->whereIn('payables.status', ['OPEN', 'PARTIAL'])->where('payables.balance_amount', '>', 0)
            ->where('payables.due_date', '<=', $end->toDateString())
            ->get(['payables.due_date', 'payables.balance_amount', 'payables.currency', 'si.doc_number AS number',
                DB::raw(sprintf($supplier, 'payables.supplier_id').' AS party')])
            ->each(fn ($p) => $add($p->due_date < $today->toDateString() ? 'OVERDUE_PAYABLE' : 'PAYABLE', $p->due_date, -(float) $p->balance_amount,
                $p->currency, (string) $p->number, $p->party, '/payables'));

        // Órdenes de compra aprobadas, lo que aún no se factura (el compromiso de pago).
        DB::table('purchase_orders')->where('tenant_id', $tenantId)->whereIn('status', ['APPROVED', 'PARTIALLY_RECEIVED', 'RECEIVED'])
            ->select('id', 'order_number', 'total', 'currency', 'needed_by', 'approved_at', DB::raw(PurchaseOrder::INVOICED.' AS invoiced'),
                DB::raw(sprintf($supplier, 'purchase_orders.supplier_id').' AS party'))
            ->get()
            ->each(function ($po) use ($add, $today, $end) {
                $pending = (float) $po->total - (float) $po->invoiced;
                if ($pending <= 0.005) {
                    return;
                }
                $date = $po->needed_by ?: Carbon::parse($po->approved_at ?? $today)->addDays(30)->toDateString();
                $date = max($date, $today->toDateString());
                if ($date <= $end->toDateString()) {
                    $add('PURCHASE', $date, -$pending, $po->currency, (string) $po->order_number, $po->party, "/purchase-orders/{$po->id}");
                }
            });

        // Semanas.
        $weeks = [];
        $balance = $opening;
        for ($w = 0; $w < self::WEEKS; $w++) {
            $from = $today->copy()->addDays($w * 7);
            $to = $from->copy()->addDays(6);
            $in = fn (string $kind) => round(collect($items)->where('kind', $kind)->filter(fn ($i) => $i['date'] >= $from->toDateString() && $i['date'] <= $to->toDateString())->sum('pen'), 2);
            $row = [
                'index' => $w + 1, 'from' => $from->toDateString(), 'to' => $to->toDateString(),
                'receivables' => $in('RECEIVABLE'), 'recurring' => $in('RECURRING'),
                'payables' => -$in('PAYABLE'), 'purchases' => -$in('PURCHASE'),
            ];
            $row['inflows'] = round($row['receivables'] + $row['recurring'], 2);
            $row['outflows'] = round($row['payables'] + $row['purchases'], 2);
            $row['net'] = round($row['inflows'] - $row['outflows'], 2);
            $row['opening'] = round($balance, 2);
            $balance += $row['net'];
            $row['closing'] = round($balance, 2);
            $weeks[] = $row;
        }

        usort($items, fn ($a, $b) => [$a['date'], $a['kind']] <=> [$b['date'], $b['kind']]);

        return response()->json([
            'today' => $today->toDateString(),
            'end' => $end->toDateString(),
            'rate' => $rate > 0 ? $rate : null,
            'missing_rate' => $missingRate,
            'opening' => round($opening, 2),
            'detraction' => round($detraction, 2),
            'accounts' => $accountRows,
            'overdue' => [
                'receivables' => round(collect($items)->where('kind', 'OVERDUE_RECEIVABLE')->sum('pen'), 2),
                'payables' => round(-collect($items)->where('kind', 'OVERDUE_PAYABLE')->sum('pen'), 2),
            ],
            'weeks' => $weeks,
            'items' => array_slice($items, 0, 3000),
        ]);
    }
}
