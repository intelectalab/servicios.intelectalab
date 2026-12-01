<?php

namespace App\Modules\Purchasing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Support\Posting;
use App\Modules\Finance\Models\FinancialAccount;
use App\Modules\Finance\Support\Treasury;
use App\Modules\Purchasing\Models\Payable;
use App\Modules\Purchasing\Models\PaymentBatch;
use App\Modules\Purchasing\Models\PaymentBatchItem;
use App\Modules\Purchasing\Models\SupplierPayment;
use App\Modules\Purchasing\Support\PaymentBatchFileGenerator;
use App\Modules\Purchasing\Support\Purchasing;
use App\Services\AuditLogger;
use App\Services\LocalTime;
use App\Services\SequentialNumberGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PaymentBatchController extends Controller
{
    private const DOC_RATE = '(SELECT si.exchange_rate FROM supplier_invoices si WHERE si.id = payables.supplier_invoice_id)';

    /**
     * Lo que se transfiere al proveedor: el saldo menos la detracción aún no depositada (en la moneda
     * del comprobante). La detracción no va al proveedor: se deposita en su cuenta del Banco de la
     * Nación desde Cuentas por pagar, como en el pago manual.
     */
    private static function netToSupplier(Payable $payable): float
    {
        $balance = round((float) $payable->balance_amount, 2);
        $pendingPen = $payable->detraction_deposited ? 0.0 : round((float) $payable->detraction_amount, 2);
        $rate = $payable->currency === 'USD' ? (float) $payable->doc_rate : 1.0;
        $pendingDoc = $pendingPen > 0 && $rate > 0 ? min($balance, round($pendingPen / $rate, 2)) : 0.0;

        return round($balance - $pendingDoc, 2);
    }

    /**
     * Cuentas bancarias de cargo para armar un lote. Va con el permiso de crear lotes: quien arma el
     * lote no necesita poder pagar a mano (payables.pay), porque el lote lo aprueba otra persona.
     */
    public function options(Request $request)
    {
        $accounts = FinancialAccount::query()->where('tenant_id', $request->attributes->get('tenant_id'))->where('status', 'ACTIVE')->where('account_type', 'BANK')
            ->select('financial_accounts.*')->selectRaw(Treasury::BALANCE.' AS balance')->orderBy('name')->get()
            ->map(fn (FinancialAccount $account) => [
                'id' => $account->id, 'name' => $account->name, 'currency' => $account->currency, 'account_type' => $account->account_type,
                'balance' => round((float) $account->balance, 2),
            ])->all();

        return response()->json(['accounts' => $accounts]);
    }

    public function index(Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $status = $request->query('status');
        $search = trim((string) $request->query('search', ''));

        $query = PaymentBatch::where('tenant_id', $tenantId)
            ->with(['account:id,name,bank_name,currency,account_number'])
            ->when($status, fn ($q) => $q->where('status', $status))
            ->when($search !== '', fn ($q) => $q->where(function ($w) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $w->where('number', 'ILIKE', $like)->orWhere('note', 'ILIKE', $like);
            }))
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        return response()->json($query->paginate($request->integer('per_page', 20)));
    }

    public function show(string $id, Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $batch = PaymentBatch::where('tenant_id', $tenantId)
            ->with([
                'account:id,name,bank_name,currency,account_number',
                'items.payable.invoice',
                'items.supplier',
            ])
            ->findOrFail($id);

        $creator = DB::table('users')->where('id', $batch->created_by)->value('name');
        $approver = $batch->approved_by ? DB::table('users')->where('id', $batch->approved_by)->value('name') : null;

        return response()->json([
            'batch' => $batch,
            'creator_name' => $creator,
            'approver_name' => $approver,
        ]);
    }

    public function store(Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $userId = $request->user()->id;

        $data = $request->validate([
            'payable_ids' => ['required', 'array', 'min:1', 'max:200'],
            'payable_ids.*' => ['uuid', 'distinct'],
            'financial_account_id' => ['required', 'uuid'],
            'payment_date' => ['nullable', 'date'],
            'file_format' => ['required', 'in:BCP,BBVA,INTERBANK,GENERICO'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'payable_ids.required' => 'Selecciona al menos una cuenta por pagar.',
            'financial_account_id.required' => 'Selecciona la cuenta de cargo.',
        ]);

        $paymentDate = ! empty($data['payment_date']) ? $data['payment_date'] : LocalTime::today()->toDateString();

        $batch = DB::transaction(function () use ($tenantId, $userId, $data, $paymentDate) {
            $account = Treasury::lock($tenantId, $data['financial_account_id']);
            if (! $account || $account->status !== 'ACTIVE' || $account->account_type === 'DETRACTION') {
                throw ValidationException::withMessages(['financial_account_id' => ['La cuenta bancaria seleccionada no es válida.']]);
            }

            $payables = Payable::query()->where('payables.tenant_id', $tenantId)
                ->whereIn('payables.id', $data['payable_ids'])
                ->select('payables.*')->selectRaw(self::DOC_RATE.' AS doc_rate')
                ->lockForUpdate()->get();

            if ($payables->count() !== count($data['payable_ids'])) {
                throw ValidationException::withMessages(['payable_ids' => ['Alguna cuenta por pagar no existe o ya no está disponible.']]);
            }

            if ($payables->contains(fn ($p) => ! in_array($p->status, Payable::OPEN, true))) {
                throw ValidationException::withMessages(['payable_ids' => ['Alguna de las cuentas seleccionadas ya está pagada.']]);
            }

            // Moneda consistente con la cuenta
            if ($payables->contains(fn ($p) => $p->currency !== $account->currency)) {
                throw ValidationException::withMessages(['payable_ids' => ["Todas las cuentas deben estar en la moneda de la cuenta bancaria ({$account->currency})."]]);
            }

            // Verificar si alguna ya está en un lote abierto (DRAFT, SUBMITTED, APPROVED)
            $existingInBatch = DB::table('payment_batch_items')
                ->join('payment_batches', 'payment_batches.id', '=', 'payment_batch_items.batch_id')
                ->where('payment_batch_items.tenant_id', $tenantId)
                ->whereIn('payment_batch_items.payable_id', $data['payable_ids'])
                ->whereIn('payment_batches.status', ['DRAFT', 'SUBMITTED', 'APPROVED', 'SENT'])
                ->value('payment_batch_items.payable_id');

            if ($existingInBatch) {
                throw ValidationException::withMessages(['payable_ids' => ['Una o más cuentas ya están incluidas en otro lote de pago activo.']]);
            }

            // Cada línea: el neto para el proveedor y su cuenta. Nunca la cuenta de detracciones ni una
            // cuenta inventada: el banco transferiría a otra cuenta o rechazaría el archivo.
            $lines = [];
            $missing = [];
            foreach ($payables as $payable) {
                $net = self::netToSupplier($payable);
                if ($net < 0.01) {
                    throw ValidationException::withMessages(['payable_ids' => ['De alguna cuenta solo queda por depositar la detracción: págala desde Cuentas por pagar.']]);
                }
                $supplier = Purchasing::supplier($tenantId, $payable->supplier_id);
                $identity = Purchasing::identity($supplier);
                // La cuenta que se registra en la ficha del proveedor (Clientes y actores → rol Proveedor).
                $bankAccount = trim((string) ($supplier?->bank_account ?? ''));
                $bankCci = trim((string) ($supplier?->bank_cci ?? ''));
                if ($bankAccount === '' && $bankCci === '') {
                    $missing[] = $identity['name'] !== '' ? $identity['name'] : 'Proveedor sin nombre';

                    continue;
                }
                $lines[] = [
                    'payable' => $payable, 'net' => $net, 'name' => $identity['name'] !== '' ? $identity['name'] : 'Proveedor',
                    'document' => $identity['tax_id'], 'bank' => trim((string) ($supplier?->bank_name ?? '')) ?: $data['file_format'],
                    'account' => $bankAccount !== '' ? $bankAccount : null, 'cci' => $bankCci !== '' ? $bankCci : null,
                ];
            }
            if ($missing) {
                $names = implode(', ', array_unique($missing));
                throw ValidationException::withMessages(['payable_ids' => ["Sin cuenta bancaria registrada ({$names}): regístrala en la ficha del proveedor (Clientes y actores), quita esas cuentas del lote o págalas desde Cuentas por pagar."]]);
            }

            $batchNumber = SequentialNumberGenerator::next($tenantId, 'payment_batches', 'number', 'LP');

            $batch = PaymentBatch::create([
                'tenant_id' => $tenantId,
                'number' => $batchNumber,
                'financial_account_id' => $account->id,
                'currency' => $account->currency,
                'payment_date' => $paymentDate,
                'file_format' => $data['file_format'],
                'item_count' => count($lines),
                'total_amount' => round(array_sum(array_column($lines, 'net')), 2),
                'status' => 'DRAFT',
                'note' => $data['note'] ?? null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            foreach ($lines as $line) {
                PaymentBatchItem::create([
                    'tenant_id' => $tenantId,
                    'batch_id' => $batch->id,
                    'payable_id' => $line['payable']->id,
                    'supplier_id' => $line['payable']->supplier_id,
                    'amount' => $line['net'],
                    'beneficiary_name' => $line['name'],
                    'beneficiary_document' => $line['document'],
                    'beneficiary_bank' => $line['bank'],
                    'beneficiary_account' => $line['account'],
                    'beneficiary_cci' => $line['cci'],
                    'status' => 'INCLUDED',
                ]);
            }

            AuditLogger::log(
                tenantId: $tenantId,
                userId: $userId,
                action: 'payment_batch.create',
                entityType: 'PaymentBatch',
                entityId: $batch->id,
                metadata: [
                    'number' => $batch->number,
                    'items' => $batch->item_count,
                    'total' => $batch->total_amount,
                    'format' => $batch->file_format,
                ],
            );

            return $batch;
        });

        return response()->json($batch->load(['account', 'items']), 201);
    }

    public function submit(string $id, Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $batch = PaymentBatch::where('tenant_id', $tenantId)->findOrFail($id);

        if ($batch->status !== 'DRAFT' && $batch->status !== 'REJECTED') {
            throw ValidationException::withMessages(['status' => ['Solo se pueden enviar a aprobación lotes en borrador o rechazados.']]);
        }

        $batch->update([
            'status' => 'SUBMITTED',
            'rejection_reason' => null,
            'updated_by' => $request->user()->id,
        ]);

        AuditLogger::log(
            tenantId: $tenantId,
            userId: $request->user()->id,
            action: 'payment_batch.submit',
            entityType: 'PaymentBatch',
            entityId: $batch->id,
            metadata: ['number' => $batch->number],
        );

        return response()->json($batch);
    }

    public function approve(string $id, Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $userId = $request->user()->id;
        $batch = PaymentBatch::where('tenant_id', $tenantId)->findOrFail($id);

        if ($batch->status !== 'SUBMITTED') {
            throw ValidationException::withMessages(['status' => ['Solo se pueden aprobar lotes que estén en estado Por aprobar.']]);
        }

        // Segregación de funciones obligatoria: el aprobador no puede ser el mismo que creó el lote
        if ($batch->created_by === $userId) {
            throw ValidationException::withMessages(['approved_by' => ['Segregación de funciones: quien aprueba el lote no puede ser la misma persona que lo creó.']]);
        }

        $batch->update([
            'status' => 'APPROVED',
            'approved_by' => $userId,
            'approved_at' => now(),
            'updated_by' => $userId,
        ]);

        AuditLogger::log(
            tenantId: $tenantId,
            userId: $userId,
            action: 'payment_batch.approve',
            entityType: 'PaymentBatch',
            entityId: $batch->id,
            metadata: ['number' => $batch->number],
        );

        return response()->json($batch);
    }

    public function reject(string $id, Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $userId = $request->user()->id;
        $batch = PaymentBatch::where('tenant_id', $tenantId)->findOrFail($id);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ], ['reason.required' => 'Indica el motivo del rechazo del lote.']);

        if ($batch->status !== 'SUBMITTED') {
            throw ValidationException::withMessages(['status' => ['Solo se pueden rechazar lotes en estado Por aprobar.']]);
        }

        $batch->update([
            'status' => 'REJECTED',
            'rejection_reason' => $data['reason'],
            'updated_by' => $userId,
        ]);

        AuditLogger::log(
            tenantId: $tenantId,
            userId: $userId,
            action: 'payment_batch.reject',
            entityType: 'PaymentBatch',
            entityId: $batch->id,
            metadata: ['number' => $batch->number, 'reason' => $data['reason']],
        );

        return response()->json($batch);
    }

    public function downloadFile(string $id, Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $batch = PaymentBatch::where('tenant_id', $tenantId)->findOrFail($id);

        if (! in_array($batch->status, ['APPROVED', 'SENT', 'CONFIRMED'], true)) {
            throw ValidationException::withMessages(['status' => ['El archivo bancario solo puede descargarse una vez que el lote ha sido aprobado.']]);
        }

        $file = PaymentBatchFileGenerator::generate($batch);

        if ($batch->status === 'APPROVED') {
            $batch->update(['status' => 'SENT', 'sent_at' => now()]);
        }

        return response($file['content'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'attachment; filename="'.$file['filename'].'"',
        ]);
    }

    public function confirm(string $id, Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $userId = $request->user()->id;

        $batch = DB::transaction(function () use ($tenantId, $userId, $id) {
            $batch = PaymentBatch::where('tenant_id', $tenantId)->lockForUpdate()->findOrFail($id);

            if (! in_array($batch->status, ['APPROVED', 'SENT'], true)) {
                throw ValidationException::withMessages(['status' => ['Solo se pueden confirmar lotes aprobados o con archivo generado.']]);
            }

            $account = Treasury::lock($tenantId, $batch->financial_account_id);
            if (! $account || $account->status !== 'ACTIVE') {
                throw ValidationException::withMessages(['account' => ['La cuenta bancaria de cargo no está disponible.']]);
            }

            $items = PaymentBatchItem::where('tenant_id', $tenantId)
                ->where('batch_id', $batch->id)
                ->where('status', 'INCLUDED')
                ->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['items' => ['El lote no contiene cuentas pendientes de pago.']]);
            }

            // Como en el pago manual: no sale más de lo que la cuenta tiene en libros.
            $available = Treasury::balance($account->id);
            if ($available < round((float) $items->sum('amount'), 2) - 0.001) {
                $shown = number_format($available, 2);
                throw ValidationException::withMessages(['account' => ["Saldo insuficiente en {$account->name}: disponible {$shown}."]]);
            }

            $totalNet = 0.0;
            $paidDate = $batch->payment_date ? $batch->payment_date->toDateString() : LocalTime::today()->toDateString();

            foreach ($items as $item) {
                $payable = Payable::ignoringAccessScope()->where('payables.tenant_id', $tenantId)->where('payables.id', $item->payable_id)
                    ->select('payables.*')->selectRaw(self::DOC_RATE.' AS doc_rate')->lockForUpdate()->first();
                // Pagada por otro lado mientras el lote esperaba: no se paga dos veces y el detalle lo dice.
                $amountToPay = $payable && in_array($payable->status, Payable::OPEN, true)
                    ? min(self::netToSupplier($payable), round((float) $item->amount, 2)) : 0.0;
                if ($amountToPay < 0.01) {
                    $item->update(['status' => 'REJECTED', 'rejection_reason' => 'La cuenta por pagar ya no tenía saldo al confirmar el lote.']);

                    continue;
                }

                $supplierIdent = Purchasing::identity(Purchasing::supplier($tenantId, $item->supplier_id));

                $payment = SupplierPayment::create([
                    'tenant_id' => $tenantId,
                    'payment_number' => SequentialNumberGenerator::next($tenantId, 'supplier_payments', 'payment_number', 'PP'),
                    'supplier_id' => $item->supplier_id,
                    'financial_account_id' => $account->id,
                    'amount' => $amountToPay,
                    'currency' => $batch->currency,
                    'detraction_amount' => 0,
                    'payment_method' => 'TRANSFERENCIA',
                    'reference' => "LOTE {$batch->number}",
                    'paid_at' => $paidDate,
                    'status' => 'PAID',
                    'owner_user_id' => $userId,
                    'created_by' => $userId,
                ]);

                DB::table('supplier_payment_allocations')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'supplier_payment_id' => $payment->id,
                    'payable_id' => $payable->id,
                    'amount' => $amountToPay,
                ]);

                DB::table('payable_movements')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'payable_id' => $payable->id,
                    'movement_type' => 'PAYMENT',
                    'amount' => -1 * $amountToPay,
                    'reference' => "Lote {$batch->number} · {$payment->payment_number}",
                    'supplier_payment_id' => $payment->id,
                    'created_by' => $userId,
                ]);

                $item->update([
                    'status' => 'PAID',
                    'supplier_payment_id' => $payment->id,
                ]);

                Posting::supplierPayment($tenantId, $payment->id, $userId);

                AuditLogger::log(
                    tenantId: $tenantId,
                    userId: $userId,
                    action: 'supplier_invoice.payment',
                    entityType: 'SupplierInvoice',
                    entityId: $payable->supplier_invoice_id,
                    metadata: ['amount' => $amountToPay, 'note' => "Lote {$batch->number} · {$payment->payment_number}"],
                );

                $totalNet = round($totalNet + $amountToPay, 2);
            }

            if ($totalNet >= 0.01) {
                Treasury::move($account, -1 * $totalNet, 'SUPPLIER_PAYMENT', "Pago masivo lote {$batch->number} ({$items->count()} comprobantes)", [
                    'date' => $paidDate,
                    'ref_id' => $batch->id,
                    'op_number' => $batch->number,
                    'user_id' => $userId,
                ]);
            }

            $batch->update([
                'status' => 'CONFIRMED',
                'confirmed_at' => now(),
                'updated_by' => $userId,
            ]);

            AuditLogger::log(
                tenantId: $tenantId,
                userId: $userId,
                action: 'payment_batch.confirm',
                entityType: 'PaymentBatch',
                entityId: $batch->id,
                metadata: ['number' => $batch->number, 'total_paid' => $totalNet],
            );

            return $batch;
        });

        return response()->json($batch->load(['items', 'account']));
    }

    public function destroy(string $id, Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $batch = PaymentBatch::where('tenant_id', $tenantId)->findOrFail($id);

        if (! in_array($batch->status, ['DRAFT', 'REJECTED', 'CANCELLED'], true)) {
            throw ValidationException::withMessages(['status' => ['Solo se pueden anular o eliminar lotes en borrador o rechazados.']]);
        }

        $batch->update(['status' => 'CANCELLED', 'updated_by' => $request->user()->id]);

        AuditLogger::log(
            tenantId: $tenantId,
            userId: $request->user()->id,
            action: 'payment_batch.cancel',
            entityType: 'PaymentBatch',
            entityId: $batch->id,
            metadata: ['number' => $batch->number],
        );

        return response()->json(['success' => true]);
    }
}
