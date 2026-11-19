<?php

namespace App\Modules\Services\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Core\Http\Controllers\TenantSettingsController;
use App\Modules\Finance\Support\CreditLimit;
use App\Modules\Operations\Models\ContractedService;
use App\Modules\Operations\Models\WorkOrder;
use App\Modules\Services\Models\Contract;
use App\Modules\Services\Models\ContractItem;
use App\Modules\Services\Models\Order;
use App\Modules\Services\Models\OrderItem;
use App\Modules\Services\Models\Quotation;
use App\Modules\Services\Models\QuotationItem;
use App\Services\AuditHistory;
use App\Services\AuditLogger;
use App\Services\ColumnFilters;
use App\Services\ListSort;
use App\Services\SequentialNumberGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\Notifier;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Services\LocalTime;

class ContractController extends Controller
{
    public const SLA_LEVELS = ['ESTANDAR', 'PREMIUM'];

    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));

        $query = Contract::with('customer.party.person', 'customer.party.organization', 'quotation:id,quotation_number')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->query('customer_id')))
            ->when($search !== '', function ($q) use ($search) {
                // Por número de contrato o por nombre del cliente.
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function ($w) use ($like) {
                    $w->where('contract_number', 'ILIKE', $like)
                        ->orWhereHas('customer.party.organization', fn ($o) => $o
                            ->where('legal_name', 'ILIKE', $like)
                            ->orWhere('trade_name', 'ILIKE', $like))
                        ->orWhereHas('customer.party.person', fn ($p) => $p
                            ->whereRaw("concat_ws(' ', given_names, family_name) ILIKE ?", [$like]));
                });
            });

        ColumnFilters::apply($query, $request, [
            'number' => ColumnFilters::text('contracts.contract_number'),
            'customer' => ColumnFilters::text(ListSort::customerName('contracts')),
            'start_date' => ColumnFilters::date('contracts.start_date'),
            'total' => ColumnFilters::number('contracts.total_value'),
        ]);

        ListSort::apply($query, $request, [
            'number' => 'contracts.contract_number',
            'customer' => ListSort::customerName('contracts'),
            'start_date' => 'contracts.start_date',
            'sla' => ListSort::labels('contracts.sla_level', ['ESTANDAR' => 'Estándar', 'PREMIUM' => 'Premium']),
            'total' => 'contracts.total_value',
            'status' => ListSort::labels('contracts.status', [
                'DRAFT' => 'Borrador', 'ACTIVE' => 'Vigente', 'SUSPENDED' => 'Suspendido', 'TERMINATED' => 'Terminado', 'EXPIRED' => 'Vencido',
            ]),
        ], fn ($q) => $q->orderByDesc('created_at')->orderByDesc('id'));

        return response()->json($query->paginate($request->integer('per_page', 20)));
    }

    public function show(string $contract)
    {
        return response()->json($this->detail($this->find($contract)));
    }

    public function generateFromQuotation(string $quotation, Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $quotation = Quotation::findOrFail($quotation);

        if ($quotation->status !== 'APPROVED') {
            throw ValidationException::withMessages([
                'status' => ["Solo se puede generar un contrato desde una cotización aprobada. Estado actual: {$quotation->status}."],
            ]);
        }

        // Sin importar quién lo generó: la cotización da un solo contrato.
        $existing = Contract::ignoringAccessScope()->where('quotation_id', $quotation->id)->first();
        if ($existing) {
            throw ValidationException::withMessages([
                'quotation_id' => ['Esta cotización ya tiene un contrato generado.'],
            ]);
        }

        $contract = DB::transaction(function () use ($quotation, $tenantId, $request) {
            $contractNumber = SequentialNumberGenerator::next(
                $tenantId,
                'contracts',
                'contract_number',
                'CTR'
            );

            // Como el prototipo: nace vigente desde mañana y por un año, con las
            // condiciones de la cotización; todo se puede ajustar mientras sea borrador.
            $contract = Contract::create([
                'tenant_id' => $tenantId,
                'customer_id' => $quotation->customer_id,
                'quotation_id' => $quotation->id,
                'contract_number' => $contractNumber,
                'status' => 'DRAFT',
                'currency' => $quotation->currency,
                'start_date' => $request->start_date ?? \App\Services\LocalTime::today()->addDay()->toDateString(),
                'end_date' => $request->end_date ?? \App\Services\LocalTime::today()->addDays(366)->toDateString(),
                'total_value' => $quotation->total,
                'terms' => $request->terms ?? $quotation->notes,
                'sla_level' => 'ESTANDAR',
                'created_by' => $request->user()->id,
                // El contrato sigue en la sede de la venta, la genere quien la genere.
                'branch_id' => $quotation->branch_id,
            ]);

            AuditLogger::log(
                tenantId: $tenantId,
                userId: $request->user()->id,
                action: 'contract.generate',
                entityType: 'Contract',
                entityId: $contract->id,
                metadata: [
                    'contract_number' => $contractNumber,
                    'quotation_id' => $quotation->id,
                    'to' => 'DRAFT',
                    'note' => "Desde {$quotation->quotation_number}",
                ],
            );

            // Outbox pendiente aquí también: la generación de un contrato
            // es otro punto donde, según la arquitectura, se espera un
            // evento (para crear la orden de trabajo / servicio contratado
            // automáticamente). No lo invento sin definición confirmada.

            $quotationItems = QuotationItem::where('quotation_id', $quotation->id)->get();

            foreach ($quotationItems as $item) {
                ContractItem::create([
                    'tenant_id' => $tenantId,
                    'contract_id' => $contract->id,
                    'service_id' => $item->service_id,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'line_total' => $item->line_total,
                    'service_snapshot' => $item->service_snapshot,
                ]);
            }

            return $contract;
        });

        return response()->json($contract, 201);
    }

    /** Vigencia, nivel de servicio y condiciones: solo mientras el contrato está en borrador. */
    public function update(string $contract, Request $request)
    {
        $contract = $this->find($contract);
        $this->assertStatus($contract, ['DRAFT'], 'editar');

        $data = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after:start_date'],
            'sla_level' => ['required', 'in:'.implode(',', self::SLA_LEVELS)],
            'terms' => ['nullable', 'string', 'max:5000'],
            'rate_card_id' => ['nullable', 'uuid'],
        ], [
            'start_date.required' => 'Indica la fecha de inicio.',
            'end_date.required' => 'Indica la fecha de fin.',
            'end_date.after' => 'El fin debe ser posterior al inicio.',
        ]);

        // Tarifario del contrato: vigente, general o del mismo cliente (RN-COM-16).
        if (! empty($data['rate_card_id'])) {
            $card = DB::table('rate_cards')->where('id', $data['rate_card_id'])->first();
            if (! $card || $card->status !== 'ACTIVE' || ($card->customer_id && $card->customer_id !== $contract->customer_id)) {
                throw ValidationException::withMessages(['rate_card_id' => ['El tarifario debe estar vigente y ser general o de este cliente.']]);
            }
        }
        // Sin el campo en la petición, el tarifario no cambia.
        $data['rate_card_id'] = array_key_exists('rate_card_id', $data) ? ($data['rate_card_id'] ?: null) : $contract->rate_card_id;

        $before = ['start_date' => $contract->start_date?->toDateString(), 'end_date' => $contract->end_date?->toDateString(), 'sla_level' => $contract->sla_level, 'rate_card_id' => $contract->rate_card_id];
        $contract->update($data);

        AuditLogger::log(
            tenantId: $request->attributes->get('tenant_id'),
            userId: $request->user()->id,
            action: 'contract.update',
            entityType: 'Contract',
            entityId: $contract->id,
            beforeData: $before,
            afterData: ['start_date' => $data['start_date'], 'end_date' => $data['end_date'], 'sla_level' => $data['sla_level'], 'rate_card_id' => $data['rate_card_id']],
        );

        return response()->json($this->detail($contract));
    }

    /**
     * Borrador → Vigente. Exige líneas y fecha de inicio; opcionalmente genera un
     * servicio contratado por cada línea, que Operaciones recibe en PENDIENTE.
     */
    public function activate(string $contract, Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $contract = $this->find($contract);
        $this->assertStatus($contract, ['DRAFT'], 'activar');

        $data = $request->validate(['generate_services' => ['nullable', 'boolean']]);

        if (! $contract->items()->exists() || ! $contract->start_date) {
            throw ValidationException::withMessages([
                'status' => ['El contrato activo requiere líneas y vigencia.'],
            ]);
        }
        // Enviado a firma, no se activa hasta que firmen las dos partes o se anule la solicitud,
        // aunque la empresa no exija la firma (activarlo antes casi siempre es un error).
        \App\Modules\Services\Support\ContractSignatures::expireStale($contract->id);
        $signatureStatus = DB::table('contracts')->where('id', $contract->id)->value('signature_status');
        if (in_array($signatureStatus, ['PENDING', 'DECLINED'], true)) {
            throw ValidationException::withMessages([
                'status' => [$signatureStatus === 'PENDING'
                    ? 'El contrato está enviado a firma: actívalo cuando firmen el cliente y la empresa, o anula la solicitud.'
                    : 'El cliente rechazó la firma: anula la solicitud (o envíalo de nuevo) antes de activar el contrato.'],
            ]);
        }
        // RN-COM-09: si la empresa lo exige, firmado por el cliente y la empresa.
        if (TenantSettingsController::settings($tenantId)['require_signature'] && $signatureStatus !== 'SIGNED') {
            throw ValidationException::withMessages([
                'status' => ['El contrato debe estar firmado por el cliente y la empresa antes de activarse. Envíalo a firma.'],
            ]);
        }
        // Límite de crédito del cliente: según la regla de la empresa, motivo obligatorio o bloqueo.
        $credit = CreditLimit::guard($request, $contract->customer, (float) $contract->total_value, $contract->currency);

        $generated = DB::transaction(function () use ($contract, $tenantId, $data) {
            $contract->update(['status' => 'ACTIVE']);

            if (! ($data['generate_services'] ?? true)) {
                return 0;
            }

            $created = 0;
            foreach ($contract->items()->whereNotNull('service_id')->get() as $item) {
                DB::table('contracted_services')->insert([
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'customer_id' => $contract->customer_id,
                    'contract_id' => $contract->id,
                    'contract_item_id' => $item->id,
                    'service_id' => $item->service_id,
                    // Responsable y sede: los del contrato (de ellos depende quién lo alcanza).
                    'owner_user_id' => $contract->created_by,
                    'branch_id' => $contract->branch_id,
                    'status' => 'PENDING',
                    'start_date' => $contract->start_date,
                    'end_date' => $contract->end_date,
                    'quantity' => $item->quantity,
                    'price' => $item->unit_price,
                    'recurring' => ($item->service_snapshot['billing_mode'] ?? null) === 'RECURRING',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                $created++;
            }

            // Operaciones activa los servicios: avisa a quien los gestiona y los alcanza.
            $service = $created ? ContractedService::ignoringAccessScope()->where('contract_id', $contract->id)->first() : null;
            if ($service) {
                Notifier::send('contract.activated', 'Contrato activado', "{$contract->contract_number}: {$created} servicio(s) contratado(s) pendientes de activar",
                    '/contracted-services', Notifier::withPermission('contracted_services.manage', $service));
            }

            return $created;
        });

        $this->audit($request, $contract, 'contract.activate', array_filter([
            'from' => 'DRAFT',
            'to' => 'ACTIVE',
            'note' => implode(' · ', array_filter([$generated ? "Servicios contratados generados: {$generated}" : null, $credit])) ?: null,
        ]));

        return response()->json($this->detail($contract));
    }

    public function suspend(string $contract, Request $request)
    {
        return $this->transition($request, $this->find($contract), ['ACTIVE'], 'SUSPENDED', 'suspender', 'contract.suspend', true);
    }

    public function reactivate(string $contract, Request $request)
    {
        return $this->transition($request, $this->find($contract), ['SUSPENDED'], 'ACTIVE', 'reactivar', 'contract.reactivate');
    }

    public function terminate(string $contract, Request $request)
    {
        return $this->transition($request, $this->find($contract), ['ACTIVE', 'SUSPENDED'], 'TERMINATED', 'terminar', 'contract.terminate', true);
    }

    public function expire(string $contract, Request $request)
    {
        return $this->transition($request, $this->find($contract), ['ACTIVE'], 'EXPIRED', 'marcar vencido', 'contract.expire');
    }

    /** Orden desde un contrato vigente, con sus líneas. Una por contrato. */
    public function createOrder(string $contract, Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $contract = $this->find($contract);

        if ($contract->status !== 'ACTIVE') {
            throw ValidationException::withMessages(['status' => ['El contrato debe estar vigente.']]);
        }
        if (Order::ignoringAccessScope()->where('contract_id', $contract->id)->exists()) {
            throw ValidationException::withMessages(['contract_id' => ['El contrato ya tiene una orden.']]);
        }

        $order = DB::transaction(function () use ($contract, $tenantId, $request) {
            $number = SequentialNumberGenerator::next($tenantId, 'orders', 'order_number', 'ORD');

            $order = Order::create([
                'tenant_id' => $tenantId,
                'customer_id' => $contract->customer_id,
                'contract_id' => $contract->id,
                'quotation_id' => $contract->quotation_id,
                'order_number' => $number,
                'status' => 'DRAFT',
                'order_date' => LocalTime::today()->toDateString(),
                'currency' => $contract->currency,
                'total' => $contract->total_value,
                'notes' => "Orden desde {$contract->contract_number}",
                'created_by' => $request->user()->id,
                'branch_id' => $contract->branch_id,
            ]);

            foreach ($contract->items as $item) {
                OrderItem::create([
                    'tenant_id' => $tenantId,
                    'order_id' => $order->id,
                    'service_id' => $item->service_id,
                    'description' => $item->description,
                    'quantity' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'line_total' => $item->line_total,
                    'service_snapshot' => $item->service_snapshot,
                ]);
            }

            AuditLogger::log(
                tenantId: $tenantId,
                userId: $request->user()->id,
                action: 'order.generate',
                entityType: 'Order',
                entityId: $order->id,
                metadata: ['order_number' => $number, 'contract_id' => $contract->id, 'to' => 'DRAFT', 'note' => "Orden desde {$contract->contract_number}"],
            );

            return $order;
        });

        return response()->json($order->load('items'), 201);
    }

    private function find(string $contract): Contract
    {
        abort_unless(Str::isUuid($contract), 404);

        return Contract::findOrFail($contract);
    }

    private function detail(Contract $contract): array
    {
        $contract->load(
            'items',
            'customer.party.person',
            'customer.party.organization',
            'quotation:id,quotation_number',
            'creator:id,name',
            'orders:id,contract_id,order_number,status',
        );

        // Dirección del cliente (su contacto), para el PDF del contrato.
        $address = $contract->customer
            ? DB::table('contacts')
                ->where('party_id', $contract->customer->party_id)
                ->where('contact_type', 'ADDRESS')
                ->orderByDesc('is_primary')
                ->orderBy('created_at')
                ->value('value')
            : null;

        return [
            ...$contract->toArray(),
            'customer_contact' => ['address' => $address],
            'rate_card' => $contract->rate_card_id
                ? DB::table('rate_cards')->where('id', $contract->rate_card_id)->first(['id', 'code', 'name', 'status', 'currency'])
                : null,
            'contracted_services' => DB::table('contracted_services')
                ->join('services', 'services.id', '=', 'contracted_services.service_id')
                ->where('contracted_services.contract_id', $contract->id)
                ->orderBy('contracted_services.created_at')
                ->get([
                    'contracted_services.id', 'contracted_services.status', 'contracted_services.quantity',
                    'contracted_services.recurring', 'services.code as service_code', 'services.name as service_name',
                    DB::raw('(SELECT count(*) FROM work_orders WHERE work_orders.contracted_service_id = contracted_services.id) AS work_orders_count'),
                    // Los proyectos aún no se enlazan a un servicio contratado (solo al contrato).
                    DB::raw('0 AS projects_count'),
                ]),
            // Nacen cuando Operaciones activa un servicio contratado recurrente.
            'recurring_instances' => DB::table('recurring_service_instances as ri')
                ->join('contracted_services as cs', 'cs.id', '=', 'ri.contracted_service_id')
                ->join('services', 'services.id', '=', 'cs.service_id')
                ->where('cs.contract_id', $contract->id)
                ->orderBy('ri.created_at')
                ->get([
                    'ri.id', 'ri.status', 'ri.frequency', 'ri.next_cycle_date', 'services.name as service_name',
                    // Lo pactado en la instancia (con IGV), no el precio vigente del catálogo.
                    DB::raw('round(round(ri.unit_price * ri.quantity, 2) * 1.18, 2) AS amount'),
                ]),
            'history' => AuditHistory::for('Contract', $contract->id),
            // Firma electrónica: la solicitud más reciente, si la empresa la exige y quién puede firmar por el cliente.
            'signature' => ($latest = \App\Modules\Services\Support\ContractSignatures::forContract($contract->id)->first())
                ? \App\Modules\Services\Support\ContractSignatures::present($latest)
                : null,
            'signature_required' => TenantSettingsController::settings($contract->tenant_id)['require_signature'],
            // Límite de crédito: aviso mientras el contrato está en borrador (al activar se controla).
            'credit' => $contract->status === 'DRAFT'
                ? CreditLimit::warning(request(), $contract->customer, (float) $contract->total_value, $contract->currency)
                : null,
            'signature_signers' => \App\Modules\Services\Support\ContractSignatures::signers($contract->customer_id),
        ];
    }

    private function transition(Request $request, Contract $contract, array $from, string $to, string $verb, string $action, bool $needsReason = false)
    {
        $this->assertStatus($contract, $from, $verb);

        $reason = null;
        if ($needsReason) {
            $reason = $request->validate(
                ['reason' => ['required', 'string', 'max:1000']],
                ['reason.required' => 'Indica el motivo.'],
            )['reason'];
        }

        // Terminado o vencido, el contrato cierra sus servicios: no con trabajo en curso, lo vea
        // o no quien lo cierra.
        if (in_array($to, ['TERMINATED', 'EXPIRED'], true)) {
            $busy = DB::table('contracted_services as cs')
                ->join('services', 'services.id', '=', 'cs.service_id')
                ->where('cs.contract_id', $contract->id)
                ->whereIn('cs.status', ['PENDING', 'ACTIVE', 'SUSPENDED'])
                ->whereExists(fn ($open) => $open->from('work_orders')->whereColumn('work_orders.contracted_service_id', 'cs.id')->whereIn('work_orders.status', WorkOrder::OPEN))
                ->orderBy('services.name')
                ->pluck('services.name');
            if ($busy->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'status' => ["No se puede {$verb} el contrato: ".($busy->count() === 1 ? 'el servicio ' : 'los servicios ').$busy->join(', ', ' y ')
                        .' '.($busy->count() === 1 ? 'tiene' : 'tienen').' órdenes de trabajo abiertas. Ciérralas o cancélalas primero.'],
                ]);
            }
        }

        $previous = $contract->status;
        $note = DB::transaction(function () use ($request, $contract, $to, $reason) {
            $contract->update(['status' => $to]);

            return $this->cascadeToServices($request, $contract, $to, $reason);
        });
        $this->audit($request, $contract, $action, array_filter(['from' => $previous, 'to' => $to, 'note' => collect([$reason, $note])->filter()->join(' · ')]));

        return response()->json($this->detail($contract));
    }

    /**
     * Los servicios contratados siguen al contrato, y con ellos sus instancias recurrentes:
     * se suspenden con él, vuelven al reactivarlo (solo los que se suspendieron con él) y se
     * cierran si termina (cancelados) o vence (completados; los que no empezaron, cancelados).
     * Cada servicio deja su propio movimiento en el historial. Devuelve la nota para el contrato.
     */
    private function cascadeToServices(Request $request, Contract $contract, string $to, ?string $reason): ?string
    {
        $from = match ($to) {
            'SUSPENDED' => ['ACTIVE'],
            'ACTIVE' => ['SUSPENDED'],
            default => ['PENDING', 'ACTIVE', 'SUSPENDED'],
        };
        $services = ContractedService::ignoringAccessScope()
            ->where('contract_id', $contract->id)
            ->whereIn('status', $from)
            ->when($to === 'ACTIVE', fn ($query) => $query->where('suspended_by_contract', true))
            ->get();

        $why = match ($to) {
            'SUSPENDED' => "Contrato {$contract->contract_number} suspendido".($reason ? ": {$reason}" : ''),
            'ACTIVE' => "Contrato {$contract->contract_number} reactivado",
            'TERMINATED' => "Contrato {$contract->contract_number} terminado".($reason ? ": {$reason}" : ''),
            default => "Contrato {$contract->contract_number} vencido",
        };

        foreach ($services as $service) {
            $next = match ($to) {
                'SUSPENDED' => 'SUSPENDED',
                'ACTIVE' => 'ACTIVE',
                'EXPIRED' => $service->status === 'PENDING' ? 'CANCELLED' : 'COMPLETED',
                default => 'CANCELLED',
            };
            $previous = $service->status;
            // Quien tenga la ficha del servicio abierta verá que cambió (409) en vez de pisarlo.
            DB::table('contracted_services')->where('id', $service->id)->update([
                'status' => $next,
                'status_reason' => in_array($next, ['SUSPENDED', 'CANCELLED'], true) ? $why : null,
                'suspended_by_contract' => $next === 'SUSPENDED',
                'lock_version' => DB::raw('lock_version + 1'),
                'updated_at' => now(),
            ]);

            $instances = DB::table('recurring_service_instances')->where('contracted_service_id', $service->id);
            if ($next === 'SUSPENDED') {
                $instances->where('status', 'ACTIVE')->update(['status' => 'SUSPENDED', 'suspended_at' => now(), 'updated_at' => now()]);
            } elseif ($next === 'ACTIVE') {
                $instances->where('status', 'SUSPENDED')->update(['status' => 'ACTIVE', 'suspended_at' => null, 'updated_at' => now()]);
            } else {
                $instances->whereIn('status', ['ACTIVE', 'SUSPENDED'])->update(['status' => 'CANCELLED', 'updated_at' => now()]);
            }

            AuditLogger::log(
                tenantId: $request->attributes->get('tenant_id'),
                userId: $request->user()->id,
                action: match ($next) {
                    'SUSPENDED' => 'contracted_service.suspend',
                    'ACTIVE' => 'contracted_service.reactivate',
                    'COMPLETED' => 'contracted_service.complete',
                    default => 'contracted_service.cancel',
                },
                entityType: 'ContractedService',
                entityId: $service->id,
                metadata: ['from' => $previous, 'to' => $next, 'note' => $why],
            );
        }

        $count = $services->count();
        if ($count === 0) {
            return null;
        }
        $verb = match ($to) {
            'SUSPENDED' => $count === 1 ? 'suspendido' : 'suspendidos',
            'ACTIVE' => $count === 1 ? 'reactivado' : 'reactivados',
            default => $count === 1 ? 'cerrado' : 'cerrados',
        };

        return "{$count} ".($count === 1 ? 'servicio contratado' : 'servicios contratados')." {$verb} con el contrato";
    }

    private function audit(Request $request, Contract $contract, string $action, array $metadata = []): void
    {
        AuditLogger::log(
            tenantId: $request->attributes->get('tenant_id'),
            userId: $request->user()->id,
            action: $action,
            entityType: 'Contract',
            entityId: $contract->id,
            metadata: $metadata,
        );
    }

    private function assertStatus(Contract $contract, array $expected, string $verb): void
    {
        if (! in_array($contract->status, $expected, true)) {
            throw ValidationException::withMessages([
                'status' => ["No se puede {$verb} un contrato en estado {$contract->status}."],
            ]);
        }
    }
}
