<?php

namespace App\Modules\Accounting\Sync;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Publica *hechos contables* al SaaS contable (kit v1.5, D-43 y RN-ACC-08). No sustituye a la
 * contabilidad interna: va en paralelo. La empresa que use un SaaS contable activa su conexión y
 * apaga el módulo CONTABILIDAD; la que no, no se entera de que esto existe.
 *
 * Un hecho contable es un asiento ya cuadrado, con sus líneas y el documento que lo originó. Se
 * publica desde `Ledger::post`, que es el único sitio por el que pasa cualquier asiento del ERP:
 * ventas, cobros, compras, pagos, caja, banco, depreciación, inventario y extornos.
 *
 * No se envía al momento: queda en `accounting_facts` dentro de la misma transacción del asiento
 * (si el documento se deshace, el hecho tampoco existió) y lo entrega `accounting:sync` con
 * reintentos. Un asiento deja un único hecho, por la clave única sobre `entry_id`.
 *
 * Importante: apagar el módulo CONTABILIDAD esconde las pantallas del libro diario, pero `Posting`
 * y `Ledger` no están atados a ese módulo, así que los asientos se siguen escribiendo y los hechos
 * se siguen publicando. Eso es lo que permite vender el ERP con contabilidad propia, con SaaS
 * contable, o con las dos, sin cambiar código.
 */
class AccountingGateway
{
    /** Conexión activa de la empresa, o null si no tiene SaaS contable conectado. */
    public static function connection(string $tenantId): ?object
    {
        return DB::table('accounting_connections')
            ->where('tenant_id', $tenantId)->where('status', 'ACTIVE')
            ->first(['id', 'base_url', 'token_credential_id', 'secret_credential_id', 'account_mapping']);
    }

    /** Para la pantalla: si hay SaaS contable conectado y a dónde apunta. */
    public static function summary(string $tenantId): array
    {
        $connection = self::connection($tenantId);

        return [
            'connected' => $connection !== null,
            'url' => $connection?->base_url,
            'pending' => $connection ? DB::table('accounting_facts')->where('tenant_id', $tenantId)->whereIn('status', ['PENDING', 'RETRY'])->count() : 0,
            'failed' => $connection ? DB::table('accounting_facts')->where('tenant_id', $tenantId)->where('status', 'DEAD')->count() : 0,
        ];
    }

    /**
     * Deja el hecho contable de un asiento en la bandeja de salida. Se llama dentro de la misma
     * transacción que escribió el asiento. Sin conexión activa no hace nada.
     *
     * Devuelve el id del hecho, o null si no había nada que publicar.
     */
    public static function publish(string $tenantId, string $entryId): ?string
    {
        $connection = self::connection($tenantId);
        if (! $connection) {
            return null;
        }

        $entry = DB::table('acc_journal_entries')->where('tenant_id', $tenantId)->where('id', $entryId)
            ->first(['id', 'entry_number', 'entry_date', 'period', 'description', 'source_type', 'source_id', 'source_number', 'reversal_of']);
        if (! $entry) {
            return null;
        }

        $id = (string) Str::uuid();
        // insertOrIgnore: la clave única sobre entry_id hace que un asiento no se publique dos veces.
        DB::table('accounting_facts')->insertOrIgnore([
            'id' => $id,
            'tenant_id' => $tenantId,
            'connection_id' => $connection->id,
            'event_id' => (string) Str::uuid(),
            'entry_id' => $entry->id,
            'source_type' => $entry->source_type,
            'source_id' => $entry->source_id,
            'source_number' => $entry->source_number,
            'payload' => json_encode(self::fact($tenantId, $entry, $connection), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => 'PENDING',
        ]);

        return DB::table('accounting_facts')->where('tenant_id', $tenantId)->where('entry_id', $entry->id)->value('id');
    }

    /**
     * El hecho contable tal como lo recibe el SaaS contable. Lleva el asiento cuadrado y de dónde
     * salió; nada de la configuración del ERP ni secretos.
     */
    private static function fact(string $tenantId, object $entry, object $connection): array
    {
        $mapping = json_decode($connection->account_mapping ?? '{}', true) ?: [];

        $lines = DB::table('acc_journal_lines as l')
            ->leftJoin('cost_centers as c', 'c.id', '=', 'l.cost_center_id')
            ->where('l.tenant_id', $tenantId)->where('l.entry_id', $entry->id)
            ->orderBy('l.position')
            ->get(['l.position', 'l.account_code', 'l.debit', 'l.credit', 'l.note', 'l.party_id', 'c.code as cost_center_code']);

        return [
            'event_type' => 'journal_entry.posted',
            'occurred_at' => now()->toIso8601String(),
            'entry' => [
                'number' => $entry->entry_number,
                'date' => $entry->entry_date,
                'period' => $entry->period,
                'description' => $entry->description,
                // Un extorno dice a qué asiento revierte: el SaaS contable lo necesita para no cuadrarlo dos veces.
                'reverses' => $entry->reversal_of
                    ? DB::table('acc_journal_entries')->where('tenant_id', $tenantId)->where('id', $entry->reversal_of)->value('entry_number')
                    : null,
            ],
            'source' => [
                'type' => $entry->source_type,
                'number' => $entry->source_number,
            ],
            'lines' => $lines->map(fn ($line) => [
                'position' => (int) $line->position,
                // Cuenta del plan del ERP, traducida si la empresa definió un mapeo.
                'account' => (string) ($mapping[$line->account_code] ?? $line->account_code),
                'erp_account' => $line->account_code,
                'debit' => (float) $line->debit,
                'credit' => (float) $line->credit,
                'cost_center' => $line->cost_center_code,
                'party' => $line->party_id ? self::partyName($tenantId, $line->party_id) : null,
                'note' => $line->note,
            ])->values()->all(),
            'totals' => [
                'debit' => round((float) $lines->sum('debit'), 2),
                'credit' => round((float) $lines->sum('credit'), 2),
                'currency' => 'PEN',
            ],
        ];
    }

    /** Nombre y documento de la identidad de una línea: es lo que el SaaS contable necesita para su auxiliar. */
    private static function partyName(string $tenantId, string $partyId): ?array
    {
        $party = DB::table('parties as p')
            ->leftJoin('organizations as o', 'o.party_id', '=', 'p.id')
            ->leftJoin('persons as pe', 'pe.party_id', '=', 'p.id')
            ->where('p.tenant_id', $tenantId)->where('p.id', $partyId)
            ->first(['o.legal_name', 'o.tax_identifier', 'pe.given_names', 'pe.family_name', 'pe.document_number']);
        if (! $party) {
            return null;
        }

        $name = $party->legal_name ?: trim(($party->given_names ?? '').' '.($party->family_name ?? ''));

        return array_filter([
            'name' => $name !== '' ? $name : null,
            'document' => $party->tax_identifier ?: $party->document_number ?: null,
        ], fn ($value) => $value !== null);
    }
}
