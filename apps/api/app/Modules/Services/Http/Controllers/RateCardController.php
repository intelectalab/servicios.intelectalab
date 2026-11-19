<?php

namespace App\Modules\Services\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Services\Support\PriceResolver;
use App\Services\AuditHistory;
use App\Services\AuditLogger;
use App\Services\ColumnFilters;
use App\Services\ListSort;
use App\Services\LocalTime;
use App\Services\SequentialNumberGenerator;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Comercial → Tarifarios (P-COM-09): precios por servicio, generales o de un cliente, con
 * vigencia. Borrador → Vigente → Vencido; las líneas solo cambian en borrador (versión nueva para
 * cambiar un vigente). El simulador muestra el precio que corresponde (PriceResolver).
 */
class RateCardController extends Controller
{
    public const STATES = ['DRAFT' => 'Borrador', 'ACTIVE' => 'Vigente', 'EXPIRED' => 'Vencido'];

    private const CUSTOMER = "(SELECT COALESCE(o.trade_name, o.legal_name, concat_ws(' ', p.given_names, p.family_name)) FROM customers c
        LEFT JOIN organizations o ON o.party_id = c.party_id LEFT JOIN persons p ON p.party_id = c.party_id WHERE c.id = rate_cards.customer_id)";

    private const LINES = '(SELECT count(*) FROM rate_card_lines l WHERE l.rate_card_id = rate_cards.id)';

    public function index(Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $search = trim((string) $request->query('search', ''));
        $today = LocalTime::today()->toDateString();
        $status = (string) $request->query('status', '');
        $query = DB::table('rate_cards')->where('rate_cards.tenant_id', $tenantId)
            ->select('rate_cards.*')->selectRaw(self::CUSTOMER.' AS customer_name')->selectRaw(self::LINES.' AS lines')
            // Vencido también el vigente cuya fecha ya pasó.
            ->when($status === 'ACTIVE', fn ($q) => $q->where('status', 'ACTIVE')->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $today)))
            ->when($status === 'EXPIRED', fn ($q) => $q->where(fn ($w) => $w->where('status', 'EXPIRED')->orWhere(fn ($x) => $x->where('status', 'ACTIVE')->where('valid_to', '<', $today))))
            ->when($status === 'DRAFT', fn ($q) => $q->where('status', 'DRAFT'))
            ->when($request->query('scope') === 'GENERAL', fn ($q) => $q->whereNull('customer_id'))
            ->when($request->query('scope') === 'CUSTOMER', fn ($q) => $q->whereNotNull('customer_id'))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->where('rate_cards.code', 'ILIKE', $like)->orWhere('rate_cards.name', 'ILIKE', $like)->orWhereRaw(self::CUSTOMER.' ILIKE ?', [$like]));
            });

        ColumnFilters::apply($query, $request, [
            'card' => ColumnFilters::text("concat_ws(' ', rate_cards.code, rate_cards.name)"),
            'customer' => ColumnFilters::text("COALESCE(".self::CUSTOMER.", 'General')"),
            'from' => ColumnFilters::date('rate_cards.valid_from'),
        ]);
        ListSort::apply($query, $request, [
            'card' => 'rate_cards.code',
            'customer' => "lower(COALESCE(".self::CUSTOMER.", ''))",
            'from' => 'rate_cards.valid_from',
            'lines' => self::LINES,
            'status' => 'rate_cards.status',
        ], fn ($q) => $q->orderByDesc('rate_cards.created_at')->orderByDesc('rate_cards.id'), 'rate_cards.id');

        $page = $query->paginate(min(max($request->integer('per_page', 20), 1), 200));
        $page->getCollection()->transform(fn ($card) => $this->row($card));

        $all = DB::table('rate_cards')->where('tenant_id', $tenantId);

        return response()->json([
            ...$page->toArray(),
            'kpis' => [
                'active' => (clone $all)->where('status', 'ACTIVE')->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $today))->count(),
                'customers' => (clone $all)->where('status', 'ACTIVE')->whereNotNull('customer_id')->where(fn ($w) => $w->whereNull('valid_to')->orWhere('valid_to', '>=', $today))->distinct()->count('customer_id'),
                'drafts' => (clone $all)->where('status', 'DRAFT')->count(),
                'expiring' => (clone $all)->where('status', 'ACTIVE')->whereBetween('valid_to', [$today, LocalTime::today()->addDays(30)->toDateString()])->count(),
            ],
        ]);
    }

    /** Listas del formulario y del simulador. */
    public function options(Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');

        return response()->json([
            'customers' => DB::table('customers')->join('parties', 'parties.id', '=', 'customers.party_id')
                ->leftJoin('organizations as o', 'o.party_id', '=', 'customers.party_id')->leftJoin('persons as p', 'p.party_id', '=', 'customers.party_id')
                ->where('customers.tenant_id', $tenantId)->where('customers.status', 'ACTIVE')
                ->orderByRaw("COALESCE(o.trade_name, o.legal_name, concat_ws(' ', p.given_names, p.family_name))")->limit(1000)
                ->get(['customers.id', DB::raw("COALESCE(o.trade_name, o.legal_name, concat_ws(' ', p.given_names, p.family_name)) AS name")]),
            'services' => DB::table('services')->where('tenant_id', $tenantId)->whereIn('status', ['ACTIVE', 'DRAFT'])->orderBy('name')
                ->get(['id', 'code', 'name', 'unit', 'status'])
                ->map(fn ($s) => [...(array) $s, 'catalog_price' => self::catalog($s->id)]),
        ]);
    }

    public function show(string $card, Request $request)
    {
        return response()->json($this->detail($this->find($card)));
    }

    public function store(Request $request)
    {
        $tenantId = $request->attributes->get('tenant_id');
        $data = $this->data($request);

        $id = DB::transaction(function () use ($request, $tenantId, $data) {
            $id = (string) Str::uuid();
            $code = SequentialNumberGenerator::next($tenantId, 'rate_cards', 'code', 'TAR');
            DB::table('rate_cards')->insert([...$data, 'id' => $id, 'tenant_id' => $tenantId, 'code' => $code, 'status' => 'DRAFT', 'created_by' => $request->user()->id]);
            $this->audit($request, $id, 'rate_card.create', ['to' => 'DRAFT', 'note' => $code]);

            return $id;
        });

        return response()->json($this->detail($this->find($id)), 201);
    }

    /** Borrador: todo. Vigente: solo nombre, fin de vigencia y notas. */
    public function update(string $card, Request $request)
    {
        $row = $this->find($card);
        if ($row->status === 'EXPIRED') {
            throw ValidationException::withMessages(['status' => ['Un tarifario vencido no se edita.']]);
        }
        $data = $this->data($request);
        if ($row->status === 'ACTIVE') {
            $data = array_intersect_key($data, array_flip(['name', 'valid_to', 'notes']));
            if ($data['valid_to'] && $data['valid_to'] < $row->valid_from) {
                throw ValidationException::withMessages(['valid_to' => ['El fin no puede ser anterior al inicio.']]);
            }
        }

        $this->guardOverlap(fn () => DB::transaction(function () use ($request, $row, $data) {
            DB::table('rate_cards')->where('id', $row->id)->update([...$data, 'lock_version' => DB::raw('lock_version + 1')]);
            $this->audit($request, $row->id, 'rate_card.update', ['note' => $data['name']], before: (array) $row, after: $data);
        }));

        return response()->json($this->detail($this->find($row->id)));
    }

    /** Borrador → Vigente: exige al menos una línea y no cruzarse con otro vigente (también la base). */
    public function activate(string $card, Request $request)
    {
        $row = $this->find($card);
        $this->assertStatus($row, 'DRAFT', 'activar');
        if (! DB::table('rate_card_lines')->where('rate_card_id', $row->id)->exists()) {
            throw ValidationException::withMessages(['lines' => ['Agrega al menos un precio antes de activar el tarifario.']]);
        }

        $this->guardOverlap(fn () => DB::transaction(function () use ($request, $row) {
            // La versión anterior (si la hay) vence el día antes del inicio de esta.
            if ($row->previous_id) {
                $previous = DB::table('rate_cards')->where('id', $row->previous_id)->where('status', 'ACTIVE')->first();
                if ($previous) {
                    $dayBefore = date('Y-m-d', strtotime($row->valid_from.' -1 day'));
                    DB::table('rate_cards')->where('id', $previous->id)->update([
                        'status' => 'EXPIRED', 'valid_to' => max($previous->valid_from, $dayBefore), 'expired_reason' => "Reemplazado por {$row->code}",
                    ]);
                }
            }
            DB::table('rate_cards')->where('id', $row->id)->update(['status' => 'ACTIVE', 'activated_by' => $request->user()->id, 'activated_at' => now()]);
            $this->audit($request, $row->id, 'rate_card.activate', ['from' => 'DRAFT', 'to' => 'ACTIVE']);
        }));

        return response()->json($this->detail($this->find($row->id)));
    }

    /** Vigente → Vencido, con motivo. Deja de aplicarse desde hoy. */
    public function expire(string $card, Request $request)
    {
        $row = $this->find($card);
        $this->assertStatus($row, 'ACTIVE', 'dar de baja');
        $reason = trim($request->validate(['reason' => ['required', 'string', 'max:500']], ['reason.required' => 'Debes indicar un motivo.'])['reason']);
        $today = LocalTime::today()->toDateString();

        DB::transaction(function () use ($request, $row, $reason, $today) {
            DB::table('rate_cards')->where('id', $row->id)->update([
                'status' => 'EXPIRED', 'expired_reason' => $reason,
                'valid_to' => max($row->valid_from, min($row->valid_to ?? $today, $today)),
            ]);
            $this->audit($request, $row->id, 'rate_card.expire', ['from' => 'ACTIVE', 'to' => 'EXPIRED', 'note' => $reason]);
        });

        return response()->json($this->detail($this->find($row->id)));
    }

    /** Versión nueva en borrador con las mismas líneas; al activarla, la vigente vence. */
    public function version(string $card, Request $request)
    {
        $row = $this->find($card);
        $this->assertStatus($row, 'ACTIVE', 'versionar');
        if (DB::table('rate_cards')->where('previous_id', $row->id)->where('status', 'DRAFT')->exists()) {
            throw ValidationException::withMessages(['status' => ['Ya hay una versión en borrador de este tarifario.']]);
        }
        $from = max(LocalTime::today()->addDay()->toDateString(), $row->valid_from);

        $id = DB::transaction(function () use ($request, $row, $from) {
            $id = (string) Str::uuid();
            $code = SequentialNumberGenerator::next($row->tenant_id, 'rate_cards', 'code', 'TAR');
            DB::table('rate_cards')->insert([
                'id' => $id, 'tenant_id' => $row->tenant_id, 'code' => $code, 'name' => $row->name, 'customer_id' => $row->customer_id,
                'currency' => $row->currency, 'valid_from' => $from, 'valid_to' => $row->valid_to && $row->valid_to >= $from ? $row->valid_to : null,
                'status' => 'DRAFT', 'notes' => $row->notes, 'previous_id' => $row->id, 'created_by' => $request->user()->id,
            ]);
            foreach (DB::table('rate_card_lines')->where('rate_card_id', $row->id)->get() as $line) {
                DB::table('rate_card_lines')->insert([
                    'id' => (string) Str::uuid(), 'tenant_id' => $row->tenant_id, 'rate_card_id' => $id, 'service_id' => $line->service_id,
                    'unit_price' => $line->unit_price, 'min_quantity' => $line->min_quantity, 'notes' => $line->notes,
                ]);
            }
            $this->audit($request, $id, 'rate_card.version', ['to' => 'DRAFT', 'note' => "Versión de {$row->code}"]);

            return $id;
        });

        return response()->json($this->detail($this->find($id)), 201);
    }

    public function saveLine(string $card, Request $request)
    {
        $row = $this->find($card);
        $this->assertStatus($row, 'DRAFT', 'cambiar los precios de');
        $data = $request->validate([
            'service_id' => ['required', 'uuid'],
            'unit_price' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'min_quantity' => ['nullable', 'numeric', 'gt:0', 'max:9999999'],
            'notes' => ['nullable', 'string', 'max:500'],
        ], ['service_id.required' => 'Elige el servicio.', 'unit_price.required' => 'Indica el precio.', 'unit_price.gt' => 'El precio debe ser mayor que cero.']);
        $service = DB::table('services')->where('id', $data['service_id'])->first(['id', 'name']);
        if (! $service) {
            throw ValidationException::withMessages(['service_id' => ['El servicio no existe.']]);
        }
        $fields = ['unit_price' => round((float) $data['unit_price'], 2), 'min_quantity' => $data['min_quantity'] ?? null, 'notes' => trim((string) ($data['notes'] ?? '')) ?: null];

        DB::transaction(function () use ($request, $row, $service, $fields) {
            $existing = DB::table('rate_card_lines')->where('rate_card_id', $row->id)->where('service_id', $service->id)->value('id');
            if ($existing) {
                DB::table('rate_card_lines')->where('id', $existing)->update($fields);
            } else {
                DB::table('rate_card_lines')->insert([...$fields, 'id' => (string) Str::uuid(), 'tenant_id' => $row->tenant_id, 'rate_card_id' => $row->id, 'service_id' => $service->id]);
            }
            $this->audit($request, $row->id, $existing ? 'rate_card.line_update' : 'rate_card.line_add', ['note' => "{$service->name}: {$fields['unit_price']}"]);
        });

        return response()->json($this->detail($this->find($row->id)));
    }

    public function removeLine(string $card, string $line, Request $request)
    {
        $row = $this->find($card);
        $this->assertStatus($row, 'DRAFT', 'cambiar los precios de');
        abort_unless(Str::isUuid($line), 404);
        $item = DB::table('rate_card_lines')->join('services', 'services.id', '=', 'rate_card_lines.service_id')
            ->where('rate_card_lines.rate_card_id', $row->id)->where('rate_card_lines.id', $line)->first(['rate_card_lines.id', 'services.name']);
        abort_unless($item, 404);

        DB::transaction(function () use ($request, $row, $item) {
            DB::table('rate_card_lines')->where('id', $item->id)->delete();
            $this->audit($request, $row->id, 'rate_card.line_remove', ['note' => $item->name]);
        });

        return response()->json($this->detail($this->find($row->id)));
    }

    /** Simulador: el precio que corresponde a un servicio para un cliente (el mismo cálculo de la cotización). */
    public function resolve(Request $request)
    {
        $data = $request->validate([
            'service_id' => ['required', 'uuid'],
            'customer_id' => ['nullable', 'uuid'],
            'currency' => ['nullable', 'in:PEN,USD'],
            'at' => ['nullable', 'date'],
        ], ['service_id.required' => 'Elige el servicio.']);

        return response()->json(PriceResolver::resolve(
            $request->attributes->get('tenant_id'), $data['service_id'], $data['customer_id'] ?? null, $data['currency'] ?? 'PEN', null, $data['at'] ?? null,
        ));
    }

    // ------------------------------------------------------------------ Apoyo

    private function row(object $card): array
    {
        $today = LocalTime::today()->toDateString();
        $state = $card->status === 'ACTIVE' && $card->valid_to && $card->valid_to < $today ? 'EXPIRED' : $card->status;

        return [
            'id' => $card->id, 'code' => $card->code, 'name' => $card->name,
            'customer' => $card->customer_id ? ['id' => $card->customer_id, 'name' => $card->customer_name ?? null] : null,
            'currency' => $card->currency, 'valid_from' => $card->valid_from, 'valid_to' => $card->valid_to,
            'status' => $state, 'status_label' => self::STATES[$state], 'lines_count' => (int) ($card->lines ?? 0),
            'notes' => $card->notes, 'expired_reason' => $card->expired_reason, 'previous_id' => $card->previous_id,
            'lock_version' => (int) $card->lock_version, 'created_at' => $card->created_at,
        ];
    }

    private function detail(object $card): array
    {
        $card = DB::table('rate_cards')->where('rate_cards.id', $card->id)->select('rate_cards.*')
            ->selectRaw(self::CUSTOMER.' AS customer_name')->selectRaw(self::LINES.' AS lines')->first();

        return [
            ...$this->row($card),
            'activated_by' => $card->activated_by ? DB::table('users')->where('id', $card->activated_by)->value('name') : null,
            'activated_at' => $card->activated_at,
            'previous' => $card->previous_id ? DB::table('rate_cards')->where('id', $card->previous_id)->first(['id', 'code']) : null,
            'next' => DB::table('rate_cards')->where('previous_id', $card->id)->orderByDesc('created_at')->first(['id', 'code', 'status']),
            'lines' => DB::table('rate_card_lines as l')->join('services as s', 's.id', '=', 'l.service_id')
                ->where('l.rate_card_id', $card->id)->orderBy('s.name')
                ->get(['l.id', 'l.service_id', 's.code as service_code', 's.name as service_name', 's.unit', 'l.unit_price', 'l.min_quantity', 'l.notes'])
                ->map(fn ($l) => [
                    'id' => $l->id, 'service' => ['id' => $l->service_id, 'code' => $l->service_code, 'name' => $l->service_name, 'unit' => $l->unit],
                    'unit_price' => (float) $l->unit_price, 'min_quantity' => $l->min_quantity !== null ? (float) $l->min_quantity : null, 'notes' => $l->notes,
                    'catalog_price' => self::catalog($l->service_id),
                ])->values(),
            'contracts' => DB::table('contracts')->where('rate_card_id', $card->id)->orderByDesc('created_at')
                ->get(['id', 'contract_number', 'status'])->values(),
            'history' => AuditHistory::for('RateCard', $card->id),
        ];
    }

    private static function catalog(string $serviceId): ?float
    {
        $amount = DB::table('service_prices')->where('service_id', $serviceId)->where('active', true)->orderByDesc('created_at')->value('amount');

        return $amount !== null ? (float) $amount : null;
    }

    private function data(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'customer_id' => ['nullable', 'uuid'],
            'currency' => ['required', 'in:PEN,USD'],
            'valid_from' => ['required', 'date'],
            'valid_to' => ['nullable', 'date', 'after_or_equal:valid_from'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ], [
            'name.required' => 'El nombre es obligatorio.', 'valid_from.required' => 'Indica desde cuándo vale.',
            'valid_to.after_or_equal' => 'El fin no puede ser anterior al inicio.',
        ]);
        if (! empty($data['customer_id']) && ! DB::table('customers')->where('id', $data['customer_id'])->exists()) {
            throw ValidationException::withMessages(['customer_id' => ['El cliente no existe.']]);
        }

        return [
            'name' => trim($data['name']), 'customer_id' => $data['customer_id'] ?? null, 'currency' => $data['currency'],
            'valid_from' => $data['valid_from'], 'valid_to' => $data['valid_to'] ?? null, 'notes' => trim((string) ($data['notes'] ?? '')) ?: null,
        ];
    }

    /** El cruce de vigencias lo detecta la base; se responde con un mensaje claro. */
    private function guardOverlap(callable $write): void
    {
        try {
            $write();
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'rate_cards_no_overlap')) {
                throw ValidationException::withMessages(['valid_from' => ['Ya hay un tarifario vigente para ese cliente (o general) y moneda en esas fechas: dale de baja o ajusta las fechas.']]);
            }
            throw $e;
        }
    }

    private function find(string $card): object
    {
        abort_unless(Str::isUuid($card), 404);

        return DB::table('rate_cards')->where('id', $card)->lockForUpdate()->first() ?? abort(404);
    }

    private function assertStatus(object $row, string $status, string $verb): void
    {
        if ($row->status !== $status) {
            throw ValidationException::withMessages(['status' => ["No se puede {$verb} un tarifario ".mb_strtolower(self::STATES[$row->status]).'.']]);
        }
    }

    private function audit(Request $request, string $id, string $action, array $metadata, ?array $before = null, ?array $after = null): void
    {
        AuditLogger::log(tenantId: $request->attributes->get('tenant_id'), userId: $request->user()->id, action: $action,
            entityType: 'RateCard', entityId: $id, beforeData: $before, afterData: $after, metadata: array_filter($metadata, fn ($v) => $v !== null));
    }
}
