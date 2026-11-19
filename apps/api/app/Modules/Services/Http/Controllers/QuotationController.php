<?php

namespace App\Modules\Services\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\CheckPermission;
use App\Modules\Core\Http\Controllers\TenantSettingsController;
use App\Modules\Core\Models\Customer;
use App\Modules\Crm\Models\CrmOpportunity;
use App\Modules\Finance\Models\ExchangeRate;
use App\Modules\Finance\Support\CreditLimit;
use App\Modules\Services\Http\Requests\StoreQuotationRequest;
use App\Modules\Services\Models\Quotation;
use App\Modules\Services\Models\QuotationApproval;
use App\Modules\Services\Models\QuotationItem;
use App\Modules\Services\Models\Service;
use App\Modules\Services\Models\ServicePrice;
use App\Services\AuditHistory;
use App\Modules\Portal\Models\PortalRequest;
use App\Modules\Services\Support\QuotationAuthorization;
use App\Services\AuditLogger;
use App\Services\MessageCenter;
use App\Services\ColumnFilters;
use App\Services\ListSort;
use App\Services\SequentialNumberGenerator;
use Illuminate\Http\Request;
use App\Services\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class QuotationController extends Controller
{
    // Días de validez con los que nace una nueva versión.
    private const VALIDITY_DAYS = 15;

    private const DETAIL_RELATIONS = [
        'items.service.currentPrice',
        'customer.party.person',
        'customer.party.organization',
        'creator:id,name',
        'contract:id,quotation_id,contract_number,status',
        'order:id,quotation_id,order_number,status',
        'approvals.approver:id,name',
        'previous:id,quotation_number',
        'supersededBy:id,previous_id,quotation_number',
    ];

    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));

        $query = Quotation::with('items', 'customer.party.person', 'customer.party.organization', 'creator:id,name', 'supersededBy:id,previous_id')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->query('customer_id')))
            ->when($request->filled('source'), function ($q) use ($request) {
                // Sin origen registrado, la cotización es directa.
                $source = strtoupper((string) $request->query('source'));
                $source === 'DIRECT'
                    ? $q->where(fn ($w) => $w->whereNull('source_type')->orWhere('source_type', 'DIRECT'))
                    : $q->where('source_type', $source);
            })
            ->when($search !== '', function ($q) use ($search) {
                // Por número de cotización o por nombre del cliente.
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function ($w) use ($like) {
                    $w->where('quotation_number', 'ILIKE', $like)
                        ->orWhereHas('customer.party.organization', fn ($o) => $o
                            ->where('legal_name', 'ILIKE', $like)
                            ->orWhere('trade_name', 'ILIKE', $like))
                        ->orWhereHas('customer.party.person', fn ($p) => $p
                            ->whereRaw("concat_ws(' ', given_names, family_name) ILIKE ?", [$like]));
                });
            });

        ColumnFilters::apply($query, $request, [
            'number' => ColumnFilters::text('quotations.quotation_number'),
            'customer' => ColumnFilters::text(ListSort::customerName('quotations')),
            'valid_until' => ColumnFilters::date('quotations.valid_until'),
            'total' => ColumnFilters::number('quotations.total'),
            'creator' => ColumnFilters::text('(SELECT u.name FROM users u WHERE u.id = quotations.created_by)'),
        ]);

        ListSort::apply($query, $request, [
            'number' => 'quotations.quotation_number',
            'customer' => ListSort::customerName('quotations'),
            'source' => ListSort::labels("COALESCE(quotations.source_type, 'DIRECT')", ['DIRECT' => 'Directa', 'OPPORTUNITY' => 'CRM', 'PORTAL' => 'Portal']),
            'valid_until' => 'quotations.valid_until',
            'total' => 'quotations.total',
            'creator' => '(SELECT u.name FROM users u WHERE u.id = quotations.created_by)',
            'status' => ListSort::labels('quotations.status', [
                'DRAFT' => 'Borrador', 'SUBMITTED' => 'Enviada', 'APPROVED' => 'Aprobada', 'REJECTED' => 'Rechazada', 'EXPIRED' => 'Vencida', 'CANCELLED' => 'Cancelada',
            ]),
        ], fn ($q) => $q->orderByDesc('created_at')->orderByDesc('id'));

        return response()->json($query->paginate($request->integer('per_page', 20)));
    }

    /** Conteo y monto por estado, para los indicadores y pestañas del listado. */
    public function summary()
    {
        $byStatus = [];

        $rows = Quotation::query()
            ->selectRaw('status, currency, count(*) as count, coalesce(sum(total), 0) as amount')
            ->groupBy('status', 'currency')
            ->get();

        foreach ($rows as $row) {
            $byStatus[$row->status] ??= ['count' => 0, 'amounts' => []];
            $byStatus[$row->status]['count'] += (int) $row->count;
            $byStatus[$row->status]['amounts'][$row->currency] = (float) $row->amount;
        }

        return response()->json([
            'total' => array_sum(array_column($byStatus, 'count')),
            'by_status' => (object) $byStatus,
        ]);
    }

    public function show(string $quotation)
    {
        $quotation = Quotation::findOrFail($quotation);

        return response()->json($this->detail($quotation));
    }

    public function store(StoreQuotationRequest $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $this->assertSellable($request);
        $currency = $request->currency ?? 'PEN';
        $exchangeRate = $this->exchangeRateFor($currency);
        $portalRequest = $this->portalRequestToQuote($request);
        $opportunity = $portalRequest ? null : $this->opportunityToQuote($request);

        $quotation = DB::transaction(function () use ($request, $tenantId, $currency, $exchangeRate, $portalRequest, $opportunity) {
            $quotationNumber = SequentialNumberGenerator::next(
                $tenantId,
                'quotations',
                'quotation_number',
                'COT'
            );

            [$itemsData, $totals] = $this->buildItems($request->items, $tenantId, $request->customer_id, $currency, $exchangeRate !== null ? (float) $exchangeRate : null);

            $quotation = Quotation::create([
                'tenant_id' => $tenantId,
                'customer_id' => $request->customer_id,
                'quotation_number' => $quotationNumber,
                'status' => 'DRAFT',
                'currency' => $currency,
                'exchange_rate' => $exchangeRate,
                // Sin fecha, la vigencia por defecto de la empresa (Configuración → Comercial).
                'valid_until' => $request->valid_until
                    ?? now('America/Lima')->addDays(TenantSettingsController::settings($tenantId)['quotation_validity_days'])->toDateString(),
                ...$totals,
                'notes' => $request->notes,
                'source_type' => $portalRequest ? 'PORTAL' : ($opportunity ? 'OPPORTUNITY' : null),
                'source_id' => $portalRequest?->id ?? $opportunity?->id,
                'created_by' => $request->user()->id,
            ]);

            foreach ($itemsData as $itemData) {
                $itemData['quotation_id'] = $quotation->id;
                QuotationItem::create($itemData);
            }

            AuditLogger::log(
                tenantId: $tenantId,
                userId: $request->user()->id,
                action: 'quotation.create',
                entityType: 'Quotation',
                entityId: $quotation->id,
                metadata: ['quotation_number' => $quotationNumber, 'total' => $quotation->total],
            );

            // La solicitud del portal queda cotizada y enlazada a esta cotización.
            if ($portalRequest) {
                $previous = $portalRequest->status;
                $portalRequest->update(['status' => 'QUOTED', 'quotation_id' => $quotation->id] + $portalRequest->claimFor($request->user()->id));
                AuditLogger::log(
                    tenantId: $tenantId,
                    userId: $request->user()->id,
                    action: 'portal_request.quote',
                    entityType: 'PortalRequest',
                    entityId: $portalRequest->id,
                    metadata: ['from' => $previous, 'to' => 'QUOTED', 'note' => "Cotizada con {$quotationNumber}"],
                );
            }

            // Una solicitud del portal que llegó al CRM queda cotizada al cotizar su oportunidad.
            if ($opportunity) {
                PortalRequest::ignoringAccessScope()->where('crm_opportunity_id', $opportunity->id)
                    ->whereIn('status', ['SUBMITTED', 'IN_REVIEW'])->get()
                    ->each(function (PortalRequest $linked) use ($request, $tenantId, $quotation, $quotationNumber) {
                        $previous = $linked->status;
                        $linked->update(['status' => 'QUOTED', 'quotation_id' => $quotation->id] + $linked->claimFor($request->user()->id));
                        AuditLogger::log(
                            tenantId: $tenantId, userId: $request->user()->id, action: 'portal_request.quote', entityType: 'PortalRequest', entityId: $linked->id,
                            metadata: ['from' => $previous, 'to' => 'QUOTED', 'note' => "Cotizada con {$quotationNumber} desde su oportunidad"],
                        );
                    });
            }

            return $quotation;
        });

        return response()->json($quotation->load('items.service'), 201);
    }

    /** Solo las cotizaciones en borrador se editan; las demás necesitan una nueva versión. */
    public function update(string $quotation, StoreQuotationRequest $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $quotation = Quotation::findOrFail($quotation);

        if ($quotation->status !== 'DRAFT') {
            throw ValidationException::withMessages([
                'status' => ['Solo las cotizaciones en BORRADOR se pueden editar. Crea una nueva versión.'],
            ]);
        }
        $this->assertSellable($request);

        // Sin cambio de moneda se conserva el tipo de cambio con el que se convirtieron las líneas.
        $currency = $request->currency ?? $quotation->currency;
        $exchangeRate = $currency === $quotation->currency && ($currency === 'PEN' || $quotation->exchange_rate !== null)
            ? $quotation->exchange_rate
            : $this->exchangeRateFor($currency);

        DB::transaction(function () use ($request, $tenantId, $quotation, $currency, $exchangeRate) {
            $before = ['total' => $quotation->total, 'items' => $quotation->items()->count()];
            [$itemsData, $totals] = $this->buildItems($request->items, $tenantId, $request->customer_id, $currency, $exchangeRate !== null ? (float) $exchangeRate : null);

            $quotation->update([
                'customer_id' => $request->customer_id,
                'currency' => $currency,
                'exchange_rate' => $exchangeRate,
                'valid_until' => $request->valid_until,
                'notes' => $request->notes,
                ...$totals,
            ]);

            QuotationItem::where('quotation_id', $quotation->id)->delete();
            foreach ($itemsData as $itemData) {
                $itemData['quotation_id'] = $quotation->id;
                QuotationItem::create($itemData);
            }

            AuditLogger::log(
                tenantId: $tenantId,
                userId: $request->user()->id,
                action: 'quotation.update',
                entityType: 'Quotation',
                entityId: $quotation->id,
                beforeData: $before,
                afterData: ['total' => $quotation->total, 'items' => count($itemsData)],
            );
            // Si cambiaron montos o descuentos, la autorización interna deja de valer.
            QuotationAuthorization::refresh($request, $quotation);
        });

        return response()->json($quotation->load('items.service'));
    }

    public function submit(string $quotation, Request $request)
    {
        $quotation = Quotation::findOrFail($quotation);
        $this->assertStatus($quotation, ['DRAFT'], 'enviar');

        if (!$quotation->items()->exists()) {
            throw ValidationException::withMessages([
                'items' => ['La cotización necesita al menos una línea para enviarse.'],
            ]);
        }

        // Reglas de aprobación: si la alcanzan, necesita su autorización interna antes de enviarse.
        QuotationAuthorization::assertReady($quotation);

        $response = $this->transition($request, $quotation, 'SUBMITTED', 'quotation.submit');
        Notifier::send('quotation.submitted', 'Cotización por aprobar', "{$quotation->quotation_number} · ".Notifier::money($quotation->total, $quotation->currency),
            "/quotations/{$quotation->id}", array_diff(Notifier::withPermission('quotations.approve', $quotation), [$quotation->created_by]));
        // Correo al cliente (plantilla y canal en Administración → Notificaciones).
        if ($quotation->customer_id) {
            MessageCenter::customer($quotation->tenant_id, 'customer.quotation_sent', $quotation->customer_id, [
                'numero' => $quotation->quotation_number,
                'total' => Notifier::money($quotation->total, $quotation->currency),
                'vigencia' => $quotation->valid_until ? \Illuminate\Support\Carbon::parse($quotation->valid_until)->format('d/m/Y') : '—',
            ], "/portal/quotations/{$quotation->id}");
        }

        return $response;
    }

    public function approve(string $quotation, Request $request)
    {
        $quotation = Quotation::findOrFail($quotation);
        $this->assertStatus($quotation, ['SUBMITTED'], 'aprobar');

        if ($quotation->valid_until && $quotation->valid_until->toDateString() < \App\Services\LocalTime::today()->toDateString()) {
            throw ValidationException::withMessages([
                'status' => ['No se puede aprobar una cotización vencida.'],
            ]);
        }

        if ($this->ownApprovalBlocked($quotation, $request)) {
            throw ValidationException::withMessages([
                'status' => ['Segregación de funciones: no puedes aprobar tu propia cotización.'],
            ]);
        }

        $data = $request->validate(['comment' => ['nullable', 'string', 'max:1000']]);

        // Límite de crédito del cliente: según la regla de la empresa, motivo obligatorio o bloqueo.
        $credit = CreditLimit::guard($request, $quotation->customer, (float) $quotation->total, $quotation->currency);
        $comment = implode(' · ', array_filter([trim((string) ($data['comment'] ?? '')), $credit])) ?: null;

        // Outbox pendiente aquí también: este es el punto exacto donde,
        // según la arquitectura, debería dispararse un evento
        // "quotation.approved". No lo invento sin definición confirmada.

        return $this->decide($request, $quotation, 'APPROVED', 'quotation.approve', $comment);
    }

    public function reject(string $quotation, Request $request)
    {
        $quotation = Quotation::findOrFail($quotation);
        $this->assertStatus($quotation, ['SUBMITTED'], 'rechazar');

        $data = $request->validate(
            ['reason' => ['required', 'string', 'max:1000']],
            ['reason.required' => 'Indica el motivo del rechazo.'],
        );

        return $this->decide($request, $quotation, 'REJECTED', 'quotation.reject', $data['reason']);
    }

    public function expire(string $quotation, Request $request)
    {
        $quotation = Quotation::findOrFail($quotation);
        $this->assertStatus($quotation, ['SUBMITTED'], 'marcar vencida');

        return $this->transition($request, $quotation, 'EXPIRED', 'quotation.expire');
    }

    public function cancel(string $quotation, Request $request)
    {
        $quotation = Quotation::findOrFail($quotation);
        $this->assertStatus($quotation, ['DRAFT', 'SUBMITTED'], 'cancelar');

        return $this->transition($request, $quotation, 'CANCELLED', 'quotation.cancel');
    }

    /**
     * Nueva versión en borrador: copia las líneas con el precio vigente del
     * catálogo. La anterior se conserva sin cambios (si estaba enviada, se cancela).
     */
    public function newVersion(string $quotation, Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $quotation = Quotation::findOrFail($quotation);

        if ($quotation->status === 'DRAFT') {
            throw ValidationException::withMessages(['status' => ['La cotización en borrador se edita directamente.']]);
        }
        if ($quotation->status === 'CANCELLED') {
            throw ValidationException::withMessages(['status' => ['No se puede versionar una cotización cancelada.']]);
        }
        if ($quotation->supersededBy()->exists()) {
            throw ValidationException::withMessages(['status' => ['Ya existe una versión más reciente.']]);
        }
        if ($quotation->contract()->exists()) {
            throw ValidationException::withMessages(['status' => ['La cotización ya se convirtió en contrato.']]);
        }

        // En dólares, el precio vigente del catálogo (soles) se convierte al tipo de cambio de hoy;
        // si hoy no hay ninguno registrado, se usa el de la cotización original.
        $exchangeRate = null;
        if ($quotation->currency !== 'PEN') {
            $rate = ExchangeRate::current($quotation->currency)?->sell ?? $quotation->exchange_rate;
            $exchangeRate = $rate !== null ? (float) $rate : null;
        }

        $version = DB::transaction(function () use ($request, $tenantId, $quotation, $exchangeRate) {
            $number = SequentialNumberGenerator::next($tenantId, 'quotations', 'quotation_number', 'COT');

            $items = $quotation->items()->get()->map(function (QuotationItem $item) use ($quotation, $exchangeRate, $tenantId) {
                $quantity = (float) $item->quantity;
                $oldGross = $quantity * (float) $item->unit_price;
                // El precio que corresponde hoy: tarifario del contrato, del cliente, general o catálogo (RN-COM-16).
                $resolved = $item->service_id
                    ? \App\Modules\Services\Support\PriceResolver::resolve($tenantId, $item->service_id, $quotation->customer_id, $quotation->currency, $exchangeRate)['unit_price']
                    : null;
                $unitPrice = $resolved ?? (float) $item->unit_price;
                // Se conserva el mismo porcentaje de descuento sobre el precio nuevo.
                $ratio = $oldGross > 0 ? (float) $item->discount / $oldGross : 0;

                return [
                    'service_id' => $item->service_id,
                    'description' => $item->description,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'discount' => round($quantity * $unitPrice * $ratio, 2),
                    'tax_rate' => (float) $item->tax_rate,
                ];
            })->all();

            [$itemsData, $totals] = $this->buildItems($items, $tenantId, $quotation->customer_id, $quotation->currency, $exchangeRate);

            $version = Quotation::create([
                'tenant_id' => $tenantId,
                'customer_id' => $quotation->customer_id,
                'quotation_number' => $number,
                'status' => 'DRAFT',
                'version' => $quotation->version + 1,
                'previous_id' => $quotation->id,
                'currency' => $quotation->currency,
                'exchange_rate' => $exchangeRate,
                'valid_until' => \App\Services\LocalTime::today()->addDays(self::VALIDITY_DAYS)->toDateString(),
                ...$totals,
                'notes' => $quotation->notes,
                'created_by' => $request->user()->id,
                'branch_id' => $quotation->branch_id,
            ]);

            foreach ($itemsData as $itemData) {
                $itemData['quotation_id'] = $version->id;
                QuotationItem::create($itemData);
            }

            if ($quotation->status === 'SUBMITTED') {
                $quotation->update(['status' => 'CANCELLED']);
                $this->audit($request, $quotation, 'quotation.cancel', [
                    'from' => 'SUBMITTED', 'to' => 'CANCELLED', 'note' => "Reemplazada por {$number}",
                ]);
            }

            $this->audit($request, $version, 'quotation.version', [
                'quotation_number' => $number,
                'note' => "Nueva versión de {$quotation->quotation_number}",
            ]);

            return $version;
        });

        return response()->json($version->load('items.service'), 201);
    }

    /**
     * Segregación de funciones: quien creó la cotización no la aprueba. Es un ajuste
     * de la empresa (tenants.configuration.segregation), activo si no se indica.
     */
    private function ownApprovalBlocked(Quotation $quotation, Request $request): bool
    {
        if ($quotation->created_by !== $request->user()?->id) {
            return false;
        }

        return TenantSettingsController::settings($quotation->tenant_id)['segregation'];
    }

    /** Tipo de cambio (venta) con el que se emite una cotización; en soles no aplica. */
    /** La solicitud del portal que se cotiza: del mismo cliente y aún sin cotizar ni rechazar. */
    private function portalRequestToQuote(StoreQuotationRequest $request): ?PortalRequest
    {
        if (! $request->filled('portal_request_id')) {
            return null;
        }

        $portalRequest = PortalRequest::find($request->portal_request_id);
        if (! $portalRequest || $portalRequest->customer_id !== $request->customer_id) {
            throw ValidationException::withMessages([
                'portal_request_id' => ['La solicitud del portal no existe o es de otro cliente.'],
            ]);
        }
        if (! in_array($portalRequest->status, ['SUBMITTED', 'IN_REVIEW'], true)) {
            throw ValidationException::withMessages([
                'portal_request_id' => ['La solicitud del portal ya fue cotizada o rechazada.'],
            ]);
        }
        if ($portalRequest->route === 'CRM') {
            throw ValidationException::withMessages([
                'portal_request_id' => ['Esta solicitud se atiende en el CRM: cotízala desde su oportunidad.'],
            ]);
        }

        return $portalRequest;
    }

    /**
     * Oportunidad del CRM desde la que se cotiza: la persona tiene que alcanzarla, no puede
     * estar perdida y la cotización va a su cliente.
     */
    private function opportunityToQuote(StoreQuotationRequest $request): ?CrmOpportunity
    {
        if (! $request->filled('opportunity_id')) {
            return null;
        }

        $opportunity = CheckPermission::granted($request, 'opportunities.view')
            ? CrmOpportunity::find($request->opportunity_id)
            : null;
        if (! $opportunity || ! $opportunity->customer_id || $opportunity->customer_id !== $request->customer_id) {
            throw ValidationException::withMessages([
                'opportunity_id' => ['La oportunidad no existe o es de otro cliente.'],
            ]);
        }
        if ($opportunity->status === 'LOST') {
            throw ValidationException::withMessages([
                'opportunity_id' => ['No se cotiza desde una oportunidad perdida.'],
            ]);
        }

        return $opportunity;
    }

    private function exchangeRateFor(string $currency): ?float
    {
        if ($currency === 'PEN') {
            return null;
        }

        $rate = ExchangeRate::current($currency);
        if (! $rate) {
            throw ValidationException::withMessages([
                'currency' => ['Registra el tipo de cambio del dólar en Finanzas → Monedas y tipo de cambio para cotizar en dólares.'],
            ]);
        }

        return (float) $rate->sell;
    }

    /** Cliente activo y servicios activos: no se cotiza lo que no se puede vender. */
    private function assertSellable(StoreQuotationRequest $request): void
    {
        $customer = Customer::find($request->customer_id);
        if (!$customer) {
            throw ValidationException::withMessages(['customer_id' => ['Selecciona un cliente.']]);
        }
        if ($customer->status !== 'ACTIVE') {
            throw ValidationException::withMessages(['customer_id' => ['El cliente está inactivo.']]);
        }

        $serviceIds = collect($request->items)->pluck('service_id')->filter()->unique();
        $services = Service::whereIn('id', $serviceIds)->get()->keyBy('id');

        foreach ($serviceIds as $serviceId) {
            $service = $services->get($serviceId);
            if (!$service || $service->status !== 'ACTIVE') {
                $name = $service?->name ?? '?';
                throw ValidationException::withMessages([
                    'items' => ["El servicio \"{$name}\" no está activo."],
                ]);
            }
        }
    }

    /**
     * Calcula cada línea y los totales de la cotización.
     *
     * @return array{0: \Illuminate\Support\Collection, 1: array<string, float>}
     */
    private function buildItems(array $items, string $tenantId, ?string $customerId = null, string $currency = 'PEN', ?float $rate = null): array
    {
        $subtotal = 0;
        $taxTotal = 0;
        $discountTotal = 0;

        $itemsData = collect($items)->map(function ($item) use (&$subtotal, &$taxTotal, &$discountTotal, $tenantId, $customerId, $currency, $rate) {
            $quantity = (float) $item['quantity'];
            $unitPrice = (float) $item['unit_price'];
            $discount = (float) ($item['discount'] ?? 0);
            $taxRate = (float) ($item['tax_rate'] ?? 0);

            $lineBase = ($quantity * $unitPrice) - $discount;
            $taxAmount = round($lineBase * ($taxRate / 100), 4);
            $lineTotal = round($lineBase + $taxAmount, 4);

            $subtotal += $lineBase;
            $taxTotal += $taxAmount;
            $discountTotal += $discount;

            $serviceSnapshot = null;
            if (!empty($item['service_id'])) {
                $service = Service::with('recurrence')->find($item['service_id']);
                if ($service) {
                    $serviceSnapshot = [
                        'code' => $service->code,
                        'name' => $service->name,
                        'unit' => $service->unit,
                        'billing_mode' => $service->billing_mode,
                        'frequency' => $service->recurrence?->frequency,
                    ];
                }
            }

            // De dónde salió el precio: si coincide con el que corresponde (tarifario o catálogo), ese
            // origen; si no, se editó a mano (RN-COM-16, HU-COM-RATES).
            $priceSource = null;
            $rateCardId = null;
            if (! empty($item['service_id'])) {
                $resolved = \App\Modules\Services\Support\PriceResolver::resolve($tenantId, $item['service_id'], $customerId, $currency, $rate);
                $matches = $resolved['unit_price'] !== null && abs($resolved['unit_price'] - $unitPrice) < 0.005;
                $priceSource = $matches ? $resolved['source'] : 'MANUAL';
                $rateCardId = $matches ? $resolved['rate_card_id'] : null;
            }

            return [
                'tenant_id' => $tenantId,
                'service_id' => $item['service_id'] ?? null,
                'price_source' => $priceSource,
                'rate_card_id' => $rateCardId,
                'description' => $item['description'],
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'discount' => $discount,
                'tax_rate' => $taxRate,
                'tax_amount' => $taxAmount,
                'line_total' => $lineTotal,
                'service_snapshot' => $serviceSnapshot,
            ];
        });

        return [$itemsData, [
            'subtotal' => round($subtotal, 4),
            'tax_total' => round($taxTotal, 4),
            'discount_total' => round($discountTotal, 4),
            'total' => round($subtotal + $taxTotal, 4),
        ]];
    }

    private function detail(Quotation $quotation): array
    {
        $data = $quotation->load(self::DETAIL_RELATIONS)->toArray();

        // Versión del precio del catálogo que estaba vigente cuando se guardó cada línea
        // (la más antigua es la 1), para mostrar "precio v2" como el prototipo.
        foreach ($quotation->items as $index => $item) {
            $data['items'][$index]['price_version'] = $item->service_id
                ? max(1, ServicePrice::where('service_id', $item->service_id)->where('created_at', '<=', $item->created_at)->count())
                : null;
        }

        // Dirección y correo del cliente (sus contactos), para el PDF de la cotización.
        $contacts = $quotation->customer
            ? DB::table('contacts')
                ->where('party_id', $quotation->customer->party_id)
                ->whereIn('contact_type', ['ADDRESS', 'EMAIL'])
                ->orderByDesc('is_primary')
                ->orderBy('created_at')
                ->get(['contact_type', 'value'])
            : collect();

        return [
            ...$data,
            'customer_contact' => [
                'address' => $contacts->firstWhere('contact_type', 'ADDRESS')?->value,
                'email' => $contacts->firstWhere('contact_type', 'EMAIL')?->value,
            ],
            // La empresa permite convertir la cotización en orden sin pasar por contrato.
            'direct_order_enabled' => TenantSettingsController::settings($quotation->tenant_id)['direct_order'],
            // Para que la ficha avise antes de intentar aprobar.
            'own_approval_blocked' => $this->ownApprovalBlocked($quotation, request()),
            // Límite de crédito: aviso mientras la cotización espera decisión (al aprobar se controla).
            'credit' => in_array($quotation->status, ['DRAFT', 'SUBMITTED'], true)
                ? CreditLimit::warning(request(), $quotation->customer, (float) $quotation->total, $quotation->currency)
                : null,
            // Oportunidad de origen, si la persona puede verla y la alcanza.
            'source_opportunity' => $quotation->source_type === 'OPPORTUNITY' && CheckPermission::granted(request(), 'opportunities.view')
                ? CrmOpportunity::query()->whereKey($quotation->source_id)->first(['id', 'opportunity_number', 'name'])
                : null,
            'history' => AuditHistory::for('Quotation', $quotation->id),
            // Autorización interna por niveles (Reglas de aprobación).
            'authorization' => QuotationAuthorization::summary($quotation, request()->user()?->id),
        ];
    }

    /** Aprobación o rechazo: además del cambio de estado queda la decisión con su comentario. */
    private function decide(Request $request, Quotation $quotation, string $decision, string $action, ?string $comment)
    {
        DB::transaction(function () use ($request, $quotation, $decision, $comment) {
            QuotationApproval::create([
                'tenant_id' => $quotation->tenant_id,
                'quotation_id' => $quotation->id,
                'approver_user_id' => $request->user()->id,
                'decision' => $decision,
                'comments' => $comment,
                'decided_at' => now(),
            ]);

            $quotation->update($decision === 'APPROVED'
                ? ['status' => 'APPROVED', 'approved_at' => now()]
                : ['status' => 'REJECTED']);
            self::notifyDecision($quotation, $decision, $comment);
        });

        $this->audit($request, $quotation, $action, array_filter([
            'from' => 'SUBMITTED', 'to' => $decision, 'note' => $comment,
        ]));

        return response()->json($quotation);
    }

    /** La decisión (de la empresa o del cliente en el portal) le llega a quien hizo la cotización. */
    public static function notifyDecision(Quotation $quotation, string $decision, ?string $comment = null, bool $portal = false): void
    {
        $approved = $decision === 'APPROVED';
        $who = $portal ? ' por el cliente' : '';
        Notifier::send($approved ? 'quotation.approved' : 'quotation.rejected',
            $approved ? "Tu cotización fue aprobada{$who}" : "Tu cotización fue rechazada{$who}",
            $quotation->quotation_number.($approved ? ' · ya puedes generar el contrato' : ($comment ? " · {$comment}" : '')),
            "/quotations/{$quotation->id}", [$quotation->created_by]);
    }

    private function transition(Request $request, Quotation $quotation, string $to, string $action)
    {
        $from = $quotation->status;
        $quotation->update(['status' => $to]);
        $this->audit($request, $quotation, $action, ['from' => $from, 'to' => $to]);

        return response()->json($quotation);
    }

    private function audit(Request $request, Quotation $quotation, string $action, array $metadata = []): void
    {
        AuditLogger::log(
            tenantId: $request->attributes->get('tenant_id'),
            userId: $request->user()->id,
            action: $action,
            entityType: 'Quotation',
            entityId: $quotation->id,
            metadata: $metadata,
        );
    }

    private function assertStatus(Quotation $quotation, array $expected, string $action): void
    {
        if (!in_array($quotation->status, $expected, true)) {
            throw ValidationException::withMessages([
                'status' => ["No se puede {$action} una cotización en estado {$quotation->status}."],
            ]);
        }
    }
}
