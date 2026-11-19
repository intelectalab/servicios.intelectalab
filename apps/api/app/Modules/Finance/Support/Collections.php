<?php

namespace App\Modules\Finance\Support;

use App\Modules\Finance\Models\Receivable;
use App\Services\AuditLogger;
use App\Services\LocalTime;
use App\Services\MessageCenter;
use App\Services\Notifier;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cobranza automática (P-FIN-08, RN-FIN-16/17): aplica la escalera de reglas de la empresa a sus
 * cuentas por cobrar con saldo.
 *
 * - Una regla con días negativos avisa antes del vencimiento (solo mientras la cuenta no vence);
 *   con cero o más, desde ese día de atraso.
 * - Cada regla se aplica una sola vez por cuenta (lo garantiza la base). Si a una cuenta le tocan
 *   varias reglas de la misma acción a la vez (la tarea no corrió unos días), sale la más avanzada
 *   y las demás quedan omitidas como superadas.
 * - Una cuenta con promesa de pago no recibe cobranza hasta el día siguiente a la fecha prometida.
 * - El monto mínimo de una regla se compara con el saldo en la moneda del comprobante.
 */
class Collections
{
    public const ACTIONS = [
        'EMAIL' => 'Correo al cliente',
        'PORTAL_NOTICE' => 'Aviso en su portal',
        'INTERNAL' => 'Aviso interno',
        'WHATSAPP' => 'WhatsApp al cliente',
    ];

    public const STATUSES = ['SENT' => 'Enviado', 'SKIPPED' => 'Omitido', 'FAILED' => 'Fallido'];

    /** Escalera sugerida para empezar: días respecto del vencimiento => [nombre, acción]. */
    public const SUGGESTED = [
        [-3, 'Recordatorio antes del vencimiento', 'EMAIL'],
        [1, 'Comprobante vencido', 'EMAIL'],
        [1, 'Aviso de comprobante vencido en el portal', 'PORTAL_NOTICE'],
        [15, 'Segundo recordatorio', 'EMAIL'],
        [15, 'Seguimiento de cobranza (15 días)', 'INTERNAL'],
        [30, 'Cobranza a 30 días', 'INTERNAL'],
    ];

    /** Días que se ve en el portal el aviso de cobranza. */
    private const NOTICE_DAYS = 7;

    /**
     * Corre la cobranza de una empresa. Debe llamarse con su contexto (`app.tenant_id`) ya fijado.
     *
     * @return array{receivables: int, sent: int, skipped: int, failed: int}
     */
    public static function run(string $tenantId, ?string $userId, string $origin = 'SCHEDULE'): array
    {
        $counts = ['receivables' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0];
        $rules = DB::table('collection_rules')->where('tenant_id', $tenantId)->where('active', true)->orderBy('days_offset')->get();
        if ($rules->isEmpty()) {
            return $counts;
        }
        $today = LocalTime::today()->toDateString();

        $receivables = Receivable::ignoringAccessScope()
            ->where('receivables.tenant_id', $tenantId)
            ->whereIn('receivables.status', Receivable::OPEN)
            ->where('receivables.balance_amount', '>', 0)
            ->whereNotNull('receivables.due_date')
            ->where(fn ($q) => $q->whereNull('receivables.promise_date')->orWhere('receivables.promise_date', '<', $today))
            ->select('receivables.*')
            ->selectRaw(Receivable::DAYS_OVERDUE.' AS days_overdue')
            ->selectRaw('(SELECT i.invoice_number FROM invoices i WHERE i.id = receivables.invoice_id) AS invoice_number')
            ->get();
        $done = DB::table('collection_runs')->where('tenant_id', $tenantId)->whereIn('receivable_id', $receivables->pluck('id'))
            ->get(['rule_id', 'receivable_id'])->map(fn ($r) => "{$r->rule_id}:{$r->receivable_id}")->flip();

        foreach ($receivables as $receivable) {
            $days = (int) $receivable->days_overdue;
            $due = $rules->filter(fn ($rule) => ! isset($done["{$rule->id}:{$receivable->id}"])
                && self::applies((int) $rule->days_offset, $days)
                && (float) $receivable->balance_amount >= (float) $rule->min_amount);
            if ($due->isEmpty()) {
                continue;
            }
            $counts['receivables']++;
            foreach ($due->groupBy('action') as $sameAction) {
                $latest = $sameAction->sortByDesc('days_offset')->first();
                foreach ($sameAction as $rule) {
                    $result = $rule->id === $latest->id
                        ? self::apply($tenantId, $rule, $receivable, $days, $userId, $origin)
                        : self::record($tenantId, $rule, $receivable, 'SKIPPED', "Superada por «{$latest->name}».", $userId, $origin);
                    if ($result) {
                        $counts[$result === 'SENT' ? 'sent' : ($result === 'SKIPPED' ? 'skipped' : 'failed')]++;
                    }
                }
            }
        }

        if ($counts['receivables'] > 0 || $origin === 'MANUAL') {
            AuditLogger::log(tenantId: $tenantId, userId: $userId, action: 'collection.run', entityType: 'CollectionRule',
                entityId: null, metadata: [...$counts, 'origin' => $origin]);
        }

        return $counts;
    }

    /** ¿Le toca la regla a una cuenta con estos días de atraso? Las de antes del vencimiento, solo si aún no vence. */
    public static function applies(int $offset, int $daysOverdue): bool
    {
        return $offset < 0 ? $daysOverdue >= $offset && $daysOverdue <= 0 : $daysOverdue >= $offset;
    }

    /** Aplica la acción de la regla y deja su envío; devuelve el estado o null si ya se había aplicado. */
    private static function apply(string $tenantId, object $rule, Receivable $receivable, int $days, ?string $userId, string $origin): ?string
    {
        if ($rule->action === 'WHATSAPP') {
            return self::record($tenantId, $rule, $receivable, 'SKIPPED', 'Sin proveedor de WhatsApp conectado.', $userId, $origin);
        }

        try {
            return DB::transaction(function () use ($tenantId, $rule, $receivable, $days, $userId, $origin) {
                // Primero se marca: si otra corrida ya la aplicó, no se repite.
                $id = (string) Str::uuid();
                $claimed = DB::table('collection_runs')->insertOrIgnore([
                    'id' => $id, 'tenant_id' => $tenantId, 'rule_id' => $rule->id, 'receivable_id' => $receivable->id,
                    'run_date' => LocalTime::today()->toDateString(), 'action' => $rule->action, 'status' => 'SENT',
                    'detail' => self::detail($rule->action), 'origin' => $origin, 'created_by' => $userId,
                ]);
                if (! $claimed) {
                    return null;
                }
                self::deliver($tenantId, $rule, $receivable, $days);

                return 'SENT';
            });
        } catch (Throwable $e) {
            // No queda marcada: se intenta de nuevo en la próxima corrida.
            report($e);

            return 'FAILED';
        }
    }

    private static function deliver(string $tenantId, object $rule, Receivable $receivable, int $days): void
    {
        $number = $receivable->invoice_number ?: 'sin número';
        $amount = Notifier::money((float) $receivable->balance_amount, $receivable->currency);
        $dueDate = $receivable->due_date?->format('d/m/Y');

        match ($rule->action) {
            'EMAIL' => MessageCenter::customer($tenantId, $days > 0 ? 'customer.receivable_overdue' : 'customer.receivable_due', $receivable->customer_id, [
                'numero' => $number, 'saldo' => $amount, 'vencimiento' => $dueDate, 'dias' => max($days, 0),
            ], '/portal/invoices'),
            'PORTAL_NOTICE' => DB::table('portal_notices')->insert([
                'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'customer_id' => $receivable->customer_id,
                'body' => $days > 0
                    ? "El comprobante {$number} venció el {$dueDate} y tiene un saldo de {$amount}."
                    : "El comprobante {$number} vence el {$dueDate} (saldo {$amount}).",
                'link' => '/portal/invoices', 'expires_at' => now()->addDays(self::NOTICE_DAYS), 'created_at' => now(),
            ]),
            'INTERNAL' => Notifier::send('receivable.collection', $days > 0 ? "Cobranza: {$days} días de atraso" : 'Cobranza: comprobante por vencer',
                "{$number} · ".self::customerName($receivable->customer_id)." · saldo {$amount} · vence {$dueDate}",
                '/receivables', [$receivable->owner_user_id, ...Notifier::withPermission('receivables.manage', $receivable)]),
        };
    }

    private static function record(string $tenantId, object $rule, Receivable $receivable, string $status, string $detail, ?string $userId, string $origin): ?string
    {
        $claimed = DB::table('collection_runs')->insertOrIgnore([
            'id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'rule_id' => $rule->id, 'receivable_id' => $receivable->id,
            'run_date' => LocalTime::today()->toDateString(), 'action' => $rule->action, 'status' => $status,
            'detail' => Str::limit($detail, 500, ''), 'origin' => $origin, 'created_by' => $userId,
        ]);

        return $claimed ? $status : null;
    }

    private static function detail(string $action): string
    {
        return match ($action) {
            'EMAIL' => 'Correo en cola de envío (ver Administración → Notificaciones).',
            'PORTAL_NOTICE' => 'Aviso publicado en el portal por '.self::NOTICE_DAYS.' días.',
            'INTERNAL' => 'Aviso a quien vendió y a quienes gestionan la cobranza.',
            default => '',
        };
    }

    public static function customerName(string $customerId): ?string
    {
        return DB::table('customers')->leftJoin('organizations as o', 'o.party_id', '=', 'customers.party_id')
            ->leftJoin('persons as p', 'p.party_id', '=', 'customers.party_id')->where('customers.id', $customerId)
            ->value(DB::raw("COALESCE(o.trade_name, o.legal_name, concat_ws(' ', p.given_names, p.family_name))"));
    }
}
