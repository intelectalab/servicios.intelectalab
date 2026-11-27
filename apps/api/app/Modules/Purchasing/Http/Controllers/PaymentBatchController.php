<?php

namespace App\Modules\Purchasing\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Support\Posting;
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

            $payables = Payable::query()->where('tenant_id', $tenantId)
                ->whereIn('id', $data['payable_ids'])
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

            $batchNumber = SequentialNumberGenerator::next($tenantId, 'payment_batches', 'number', 'LP');

            $batch = PaymentBatch::create([
                'tenant_id' => $tenantId,
                'number' => $batchNumber,
                'financial_account_id' => $account->id,
                'currency' => $account->currency,
                'payment_date' => $paymentDate,
                'file_format' => $data['file_format'],
                'item_count' => $payables->count(),
                'total_amount' => $payables->sum('balance_amount'),
                'status' => 'DRAFT',
                'note' => $data['note'] ?? null,
                'created_by' => $userId,
                'updated_by' => $userId,
            ]);

            foreach ($payables as $payable) {
                $supplier = Purchasing::supplier($tenantId, $payable->supplier_id);
                $supplierIdent = Purchasing::identity($supplier);

                // Obtener datos bancarios del proveedor si existen en metadata o fallback
                $meta = [];
                if ($supplier?->party?->party_type === 'PERSON') {
                    $meta = $supplier->party->person->metadata ?? [];
                } elseif ($supplier?->party?->organization) {
                    $meta = $supplier->party->organization->metadata ?? [];
                }

                $bankName = $meta['bank_name'] ?? $data['file_format'];
                $bankAccount = $meta['bank_account'] ?? ($supplier->detraction_account ?? null);
                $bankCci = $meta['bank_cci'] ?? null;

                if (! $bankAccount && ! $bankCci) {
                    // Si no tiene cuenta registrada, asignamos cuenta por defecto para que el usuario pueda editarla en el lote
                    $bankAccount = '00000000000000000000';
                }

                PaymentBatchItem::create([
                    'tenant_id' => $tenantId,
                    'batch_id' => $batch->id,
                    'payable_id' => $payable->id,
                    'supplier_id' => $payable->supplier_id,
                    'amount' => $payable->balance_amount,
                    'beneficiary_name' => $supplierIdent['name'] ?? 'Proveedor',
                    'beneficiary_bank' => $bankName,
                    'beneficiary_account' => $bankAccount,
                    'beneficiary_cci' => $bankCci,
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

            $totalNet = 0.0;
            $paidDate = $batch->payment_date ? $batch->payment_date->toDateString() : LocalTime::today()->toDateString();

            foreach ($items as $item) {
                $payable = Payable::ignoringAccessScope()->where('tenant_id', $tenantId)->where('id', $item->payable_id)->lockForUpdate()->first();
                if (! $payable || ! in_array($payable->status, Payable::OPEN, true)) {
                    continue;
                }

                $amountToPay = min((float) $payable->balance_amount, (float) $item->amount);
                if ($amountToPay <= 0) {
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

                $totalNet += $amountToPay;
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
