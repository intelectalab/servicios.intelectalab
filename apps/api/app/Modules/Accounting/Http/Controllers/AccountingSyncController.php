<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Accounting\Sync\AccountingGateway;
use App\Modules\Accounting\Sync\AccountingSync;
use App\Modules\Accounting\Support\Chart;
use App\Modules\Credentials\Models\CredentialAccessLog;
use App\Modules\Credentials\Models\CredentialRecord;
use App\Services\AuditLogger;
use App\Services\UnsafeWebhookTarget;
use App\Services\VaultCrypto;
use App\Services\Webhooks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Integración contable (kit v1.5, D-43 y P-ACC-07): el ERP publica cada asiento como *hecho
 * contable* al SaaS contable de la empresa. **No sustituye a la contabilidad interna**: las dos
 * conviven y la empresa decide con qué se queda.
 *
 * Aquí se configura la conexión, se ve qué se envió y se reenvía lo que falló. El armado del
 * hecho y su entrega pasan siempre por `AccountingGateway` y `AccountingSync`.
 */
class AccountingSyncController extends Controller
{
    /** Estado de la conexión y conteos de la bandeja. */
    public function status(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $connection = DB::table('accounting_connections')->where('tenant_id', $tenantId)->first();

        return response()->json([
            ...AccountingGateway::summary($tenantId),
            'status' => $connection?->status ?? 'NONE',
            'base_url' => $connection?->base_url,
            'token_set' => ! empty($connection?->token_credential_id),
            'activated_at' => $connection?->activated_at,
            'last_event_at' => $connection?->last_event_at,
            'counts' => [
                'sent' => DB::table('accounting_facts')->where('tenant_id', $tenantId)->where('status', 'SENT')->count(),
                'queued' => DB::table('accounting_facts')->where('tenant_id', $tenantId)->whereIn('status', ['PENDING', 'RETRY'])->count(),
                'dead' => DB::table('accounting_facts')->where('tenant_id', $tenantId)->where('status', 'DEAD')->count(),
            ],
            'max_attempts' => AccountingSync::MAX_ATTEMPTS,
            // Mientras la contabilidad interna siga encendida, las dos conviven: se avisa en pantalla.
            'internal_accounting' => DB::table('tenant_modules')
                ->where('tenant_id', $tenantId)->where('module_code', 'CONTABILIDAD')->where('enabled', true)->exists(),
        ]);
    }

    /** Alta o cambio de la conexión. Queda inactiva hasta que se active a propósito. */
    public function saveConnection(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $current = DB::table('accounting_connections')->where('tenant_id', $tenantId)->first();
        $data = $request->validate([
            'base_url' => ['required', 'string', 'max:300', 'starts_with:https://'],
            'token' => [$current?->token_credential_id ? 'nullable' : 'required', 'string', 'min:16', 'max:500'],
        ], [
            'base_url.required' => 'Escribe la dirección del SaaS contable.',
            'base_url.starts_with' => 'La dirección debe empezar con https://',
            'token.required' => 'Pega el token de servicio que te dio el SaaS contable.',
            'token.min' => 'El token parece incompleto.',
        ]);

        $baseUrl = rtrim(trim($data['base_url']), '/');
        if (config('services.accounting_saas.driver') !== 'fake') {
            try {
                Webhooks::safeTarget($baseUrl.'/api/v1/erp-sync/accounting-facts');
            } catch (UnsafeWebhookTarget $e) {
                throw ValidationException::withMessages(['base_url' => [$e->getMessage()]]);
            }
        }
        if ($current?->status === 'ACTIVE' && $current->base_url !== $baseUrl) {
            throw ValidationException::withMessages(['base_url' => ['Desactiva la conexión antes de cambiar la dirección.']]);
        }

        $secret = null;
        DB::transaction(function () use ($request, $tenantId, $current, $data, $baseUrl, &$secret) {
            $userId = $request->user()->id;
            $tokenId = $current?->token_credential_id;
            if (! empty($data['token'])) {
                $tokenId = $this->storeSecret($tenantId, $userId, $tokenId, 'Token del SaaS contable', 'API_KEY', trim($data['token']), $current ? 'Cambio del token' : 'Alta de la conexión contable');
            }
            $secretId = $current?->secret_credential_id;
            if (! $secretId) {
                // La clave de firma la genera el ERP y se muestra una sola vez: el SaaS contable la necesita
                // para comprobar el HMAC de cada hecho.
                $secret = 'acsec_'.bin2hex(random_bytes(24));
                $secretId = $this->storeSecret($tenantId, $userId, null, 'Clave de firma del SaaS contable', 'WEBHOOK', $secret, 'Alta de la conexión contable');
            }

            if ($current) {
                DB::table('accounting_connections')->where('id', $current->id)->update([
                    'base_url' => $baseUrl, 'token_credential_id' => $tokenId, 'secret_credential_id' => $secretId, 'updated_at' => now(),
                ]);
            } else {
                DB::table('accounting_connections')->insert([
                    'tenant_id' => $tenantId, 'base_url' => $baseUrl, 'status' => 'INACTIVE',
                    'token_credential_id' => $tokenId, 'secret_credential_id' => $secretId,
                    'created_by' => $userId, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            AuditLogger::log(
                tenantId: $tenantId, userId: $userId,
                action: $current ? 'accounting_connection.update' : 'accounting_connection.create',
                entityType: 'AccountingConnection',
                afterData: ['base_url' => $baseUrl, 'token' => ! empty($data['token']) ? 'actualizado' : 'sin cambios'],
            );
        });

        return response()->json(['status' => $this->status($request)->getData(true), 'secret' => $secret], $current ? 200 : 201);
    }

    /** Activar: desde aquí, cada asiento nuevo sale también como hecho contable. */
    public function activate(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $connection = DB::table('accounting_connections')->where('tenant_id', $tenantId)->first();
        if (! $connection) {
            throw ValidationException::withMessages(['base_url' => ['Primero configura la conexión con el SaaS contable.']]);
        }
        if (! $connection->token_credential_id) {
            throw ValidationException::withMessages(['token' => ['La conexión no tiene token de servicio.']]);
        }

        DB::transaction(function () use ($tenantId, $connection, $request) {
            DB::table('accounting_connections')->where('id', $connection->id)->update([
                'status' => 'ACTIVE', 'activated_at' => now(), 'deactivated_at' => null, 'updated_at' => now(),
            ]);
            AuditLogger::log(
                tenantId: $tenantId, userId: $request->user()->id, action: 'accounting_connection.activate',
                entityType: 'AccountingConnection', entityId: $connection->id,
                metadata: ['from' => $connection->status, 'to' => 'ACTIVE'],
            );
        });

        return $this->status($request);
    }

    /** Desactivar: deja de publicar. Lo que ya estaba en la bandeja espera, no se borra (RN-HRM-08 equivalente). */
    public function deactivate(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $connection = DB::table('accounting_connections')->where('tenant_id', $tenantId)->firstOrFail();

        DB::transaction(function () use ($tenantId, $connection, $request) {
            DB::table('accounting_connections')->where('id', $connection->id)->update([
                'status' => 'INACTIVE', 'deactivated_at' => now(), 'updated_at' => now(),
            ]);
            AuditLogger::log(
                tenantId: $tenantId, userId: $request->user()->id, action: 'accounting_connection.deactivate',
                entityType: 'AccountingConnection', entityId: $connection->id,
                metadata: ['from' => 'ACTIVE', 'to' => 'INACTIVE'],
            );
        });

        return $this->status($request);
    }

    /** Hechos contables enviados, en cola y fallidos. */
    public function events(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $status = $request->query('status');

        $rows = DB::table('accounting_facts')
            ->where('tenant_id', $tenantId)
            ->when(in_array($status, ['SENT', 'PENDING', 'RETRY', 'DEAD'], true), fn ($q) => $q->where('status', $status))
            ->orderByDesc('created_at')
            ->paginate(min(100, max(10, (int) $request->query('per_page', 25))));

        $rows->getCollection()->transform(fn ($row) => [
            'id' => $row->id,
            'event_id' => $row->event_id,
            'entry_id' => $row->entry_id,
            'source_type' => $row->source_type,
            'source_number' => $row->source_number,
            'status' => $row->status,
            'attempts' => (int) $row->attempts,
            'response_code' => $row->response_code,
            'last_error' => $row->last_error,
            'sent_at' => $row->sent_at,
            'next_attempt_at' => $row->next_attempt_at,
            'created_at' => $row->created_at,
        ]);

        return response()->json($rows);
    }

    /** Reenviar un hecho que falló. */
    public function resend(Request $request, string $fact)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        if (! AccountingSync::requeue($tenantId, $fact)) {
            throw ValidationException::withMessages(['fact' => ['Ese hecho contable no está en estado de reenvío.']]);
        }

        AuditLogger::log(
            tenantId: $tenantId, userId: $request->user()->id, action: 'accounting_fact.resend',
            entityType: 'AccountingFact', entityId: $fact,
        );

        // Se intenta ahora mismo; si falla, la tarea lo reintenta.
        $status = AccountingSync::deliver($tenantId, $fact);

        return response()->json(['status' => $status]);
    }

    /**
     * Mapeo de cuentas: qué código espera el SaaS contable en lugar del del plan del ERP. Vacío,
     * se envía el código tal cual.
     */
    public function mapping(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $stored = json_decode((string) DB::table('accounting_connections')->where('tenant_id', $tenantId)->value('account_mapping') ?: '{}', true) ?: [];

        return response()->json([
            'mapping' => collect($stored)->map(fn ($to, $from) => ['erp_account' => (string) $from, 'account' => (string) $to])->values(),
            // Cuentas imputables del plan de la empresa: son las que pueden aparecer en un asiento.
            'accounts' => Chart::options($tenantId),
        ]);
    }

    public function updateMapping(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $data = $request->validate([
            'mapping' => ['present', 'array'],
            'mapping.*.erp_account' => ['required', 'string', 'max:20'],
            'mapping.*.account' => ['required', 'string', 'max:40'],
        ]);

        $mapping = [];
        foreach ($data['mapping'] as $row) {
            $from = trim($row['erp_account']);
            if (! Chart::postable($tenantId, $from)) {
                throw ValidationException::withMessages(['mapping' => ["La cuenta {$from} no es imputable en el plan de cuentas."]]);
            }
            $mapping[$from] = trim($row['account']);
        }

        DB::transaction(function () use ($tenantId, $mapping, $request) {
            DB::table('accounting_connections')->where('tenant_id', $tenantId)
                ->update(['account_mapping' => json_encode($mapping), 'updated_at' => now()]);
            AuditLogger::log(
                tenantId: $tenantId, userId: $request->user()->id, action: 'accounting_connection.mapping',
                entityType: 'AccountingConnection',
                metadata: ['note' => count($mapping).' cuentas mapeadas'],
            );
        });

        return $this->mapping($request);
    }

    /** Guarda un secreto en el Credential Vault (alta o rotación), como la conexión con RRHH. */
    private function storeSecret(string $tenantId, string $userId, ?string $credentialId, string $name, string $type, string $value, string $reason): string
    {
        if ($credentialId && ($record = CredentialRecord::find($credentialId))) {
            $version = (int) DB::table('credential_versions')->where('credential_id', $credentialId)->max('version') + 1;
            VaultCrypto::storeVersion($tenantId, $credentialId, $value, $userId, $version, $reason);
            CredentialAccessLog::create(['tenant_id' => $tenantId, 'credential_id' => $credentialId, 'user_id' => $userId, 'action' => 'rotate', 'success' => true, 'reason' => $reason]);

            return $record->id;
        }

        $record = CredentialRecord::create([
            'tenant_id' => $tenantId, 'name' => $name, 'credential_type' => $type, 'owner_label' => 'Contabilidad', 'status' => 'ACTIVE', 'created_by' => $userId,
        ]);
        VaultCrypto::storeVersion($tenantId, $record->id, $value, $userId, 1, $reason);
        CredentialAccessLog::create(['tenant_id' => $tenantId, 'credential_id' => $record->id, 'user_id' => $userId, 'action' => 'create', 'success' => true, 'reason' => $reason]);

        return $record->id;
    }
}
