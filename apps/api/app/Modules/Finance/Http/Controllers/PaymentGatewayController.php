<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Credentials\Models\CredentialAccessLog;
use App\Modules\Credentials\Models\CredentialRecord;
use App\Modules\Finance\Gateways\PaymentIntents;
use App\Modules\Finance\Models\Invoice;
use App\Services\AuditLogger;
use App\Services\UnsafeWebhookTarget;
use App\Services\VaultCrypto;
use App\Services\Webhooks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Pasarelas de pago: configuración en el backoffice y el botón «Pagar en línea» del portal.
 *
 * Los secretos (clave de la API, access token, client secret, clave de los webhooks) viven en el
 * Credential Vault; aquí solo se guardan sus ids y los datos públicos (id de comercio, clave
 * pública). Nunca se devuelve un secreto: solo si está puesto o no.
 */
class PaymentGatewayController extends Controller
{
    /** Secretos que pide cada proveedor, con su nombre visible. */
    private const SECRETS = [
        'izipay' => ['secret' => 'Clave de la API de Izipay', 'webhook' => 'Clave HMAC-SHA256 de Izipay'],
        'mercadopago' => ['secret' => 'Access token de Mercado Pago', 'webhook' => 'Clave de los webhooks de Mercado Pago'],
        'paypal' => ['secret' => 'Client secret de PayPal', 'webhook' => null],
    ];

    // ------------------------------------------------------------------ backoffice

    /** Qué pasarelas ofrece esta instalación y cómo las tiene la empresa. */
    public function index(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $connections = DB::table('payment_gateway_connections')->where('tenant_id', $tenantId)->get()->keyBy('provider');

        $providers = collect(config('payments.providers'))->map(function (string $class, string $provider) use ($connections, $request) {
            $row = $connections->get($provider);

            return [
                'provider' => $provider,
                'name' => app($class)->name(),
                'status' => $row?->status ?? 'NONE',
                'environment' => $row?->environment ?? 'TEST',
                'merchant_id' => $row?->merchant_id,
                'public_key' => $row?->public_key,
                'secret_set' => ! empty($row?->secret_credential_id),
                'webhook_secret_set' => ! empty($row?->webhook_credential_id),
                'needs_webhook_secret' => self::SECRETS[$provider]['webhook'] !== null,
                // PayPal verifica la firma con el id del webhook que se configura en su panel.
                'webhook_id' => $provider === 'paypal' ? (json_decode($row?->configuration ?? '{}', true)['webhook_id'] ?? null) : null,
                'last_event_at' => $row?->last_event_at,
                // La dirección que hay que pegar en el panel del proveedor.
                'webhook_url' => $row ? url("/api/v1/webhooks/payments/{$provider}/{$row->id}") : null,
            ];
        })->values();

        return response()->json([
            'providers' => $providers,
            'intents' => [
                'paid' => DB::table('payment_intents')->where('tenant_id', $tenantId)->where('status', 'PAID')->count(),
                'pending' => DB::table('payment_intents')->where('tenant_id', $tenantId)->whereIn('status', ['CREATED', 'PENDING'])->count(),
                'failed' => DB::table('payment_intents')->where('tenant_id', $tenantId)->whereIn('status', ['FAILED'])->count(),
            ],
        ]);
    }

    /** Alta o cambio de una pasarela. Queda inactiva hasta que se active a propósito. */
    public function save(Request $request, string $provider)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        if (! isset(config('payments.providers')[$provider])) {
            throw ValidationException::withMessages(['provider' => ['Esa pasarela no está disponible en esta instalación.']]);
        }

        $current = DB::table('payment_gateway_connections')->where('tenant_id', $tenantId)->where('provider', $provider)->first();
        $data = $request->validate([
            'environment' => ['required', 'in:TEST,PRODUCTION'],
            'merchant_id' => ['required', 'string', 'max:200'],
            'public_key' => [$provider === 'izipay' ? 'required' : 'nullable', 'string', 'max:300'],
            'secret' => [$current?->secret_credential_id ? 'nullable' : 'required', 'string', 'min:10', 'max:500'],
            'webhook_secret' => [self::SECRETS[$provider]['webhook'] && ! $current?->webhook_credential_id ? 'required' : 'nullable', 'string', 'min:10', 'max:500'],
            'webhook_id' => [$provider === 'paypal' ? 'required' : 'nullable', 'string', 'max:100'],
        ], [
            'merchant_id.required' => 'Indica el identificador de comercio que te dio el proveedor.',
            'public_key.required' => 'Izipay necesita su clave pública para dibujar el formulario.',
            'secret.required' => 'Pega la clave secreta que te dio el proveedor.',
            'webhook_secret.required' => 'Pega la clave con la que el proveedor firma sus avisos.',
            'webhook_id.required' => 'PayPal necesita el id del webhook que configuraste en su panel.',
        ]);

        if ($current?->status === 'ACTIVE' && $current->environment !== $data['environment']) {
            throw ValidationException::withMessages(['environment' => ['Desactiva la pasarela antes de cambiar de entorno.']]);
        }

        $connectionId = DB::transaction(function () use ($request, $tenantId, $provider, $current, $data) {
            $userId = $request->user()->id;
            $secretId = $current?->secret_credential_id;
            if (! empty($data['secret'])) {
                $secretId = $this->storeSecret($tenantId, $userId, $secretId, self::SECRETS[$provider]['secret'], 'API_KEY', $data['secret'], $current ? 'Cambio de la clave' : 'Alta de la pasarela');
            }
            $webhookId = $current?->webhook_credential_id;
            if (! empty($data['webhook_secret']) && self::SECRETS[$provider]['webhook']) {
                $webhookId = $this->storeSecret($tenantId, $userId, $webhookId, self::SECRETS[$provider]['webhook'], 'WEBHOOK', $data['webhook_secret'], $current ? 'Cambio de la clave de firma' : 'Alta de la pasarela');
            }

            $configuration = json_decode($current?->configuration ?? '{}', true) ?: [];
            if ($provider === 'paypal') {
                $configuration['webhook_id'] = trim((string) $data['webhook_id']);
            }

            $values = [
                'environment' => $data['environment'],
                'merchant_id' => trim($data['merchant_id']),
                'public_key' => isset($data['public_key']) ? trim((string) $data['public_key']) : null,
                'secret_credential_id' => $secretId,
                'webhook_credential_id' => $webhookId,
                'configuration' => json_encode($configuration),
                'updated_at' => now(),
            ];

            if ($current) {
                DB::table('payment_gateway_connections')->where('id', $current->id)->update($values);
                $id = $current->id;
            } else {
                $id = (string) \Illuminate\Support\Str::uuid();
                DB::table('payment_gateway_connections')->insert([
                    ...$values, 'id' => $id, 'tenant_id' => $tenantId, 'provider' => $provider,
                    'status' => 'INACTIVE', 'created_by' => $userId, 'created_at' => now(),
                ]);
            }

            AuditLogger::log(
                tenantId: $tenantId, userId: $userId,
                action: $current ? 'payment_gateway.update' : 'payment_gateway.create',
                entityType: 'PaymentGatewayConnection', entityId: $id,
                metadata: ['provider' => $provider, 'environment' => $data['environment']],
            );

            return $id;
        });

        return response()->json($this->index($request)->getData(true), $current ? 200 : 201);
    }

    /** Activar: desde aquí el portal la ofrece. Antes se comprueba que se puede hablar con ella. */
    public function activate(Request $request, string $provider)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $connection = DB::table('payment_gateway_connections')->where('tenant_id', $tenantId)->where('provider', $provider)->first();
        if (! $connection) {
            throw ValidationException::withMessages(['provider' => ['Primero configura esa pasarela.']]);
        }
        if (! $connection->secret_credential_id) {
            throw ValidationException::withMessages(['secret' => ['La pasarela no tiene su clave secreta.']]);
        }
        if (self::SECRETS[$provider]['webhook'] && ! $connection->webhook_credential_id) {
            throw ValidationException::withMessages(['webhook_secret' => ['La pasarela no tiene la clave con la que se firman sus avisos.']]);
        }

        DB::transaction(function () use ($tenantId, $connection, $provider, $request) {
            DB::table('payment_gateway_connections')->where('id', $connection->id)
                ->update(['status' => 'ACTIVE', 'activated_at' => now(), 'deactivated_at' => null, 'updated_at' => now()]);
            AuditLogger::log(
                tenantId: $tenantId, userId: $request->user()->id, action: 'payment_gateway.activate',
                entityType: 'PaymentGatewayConnection', entityId: $connection->id,
                metadata: ['provider' => $provider, 'from' => $connection->status, 'to' => 'ACTIVE'],
            );
        });

        return $this->index($request);
    }

    /** Desactivar: el portal deja de ofrecerla. Lo ya cobrado no se toca. */
    public function deactivate(Request $request, string $provider)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $connection = DB::table('payment_gateway_connections')->where('tenant_id', $tenantId)->where('provider', $provider)->firstOrFail();

        DB::transaction(function () use ($tenantId, $connection, $provider, $request) {
            DB::table('payment_gateway_connections')->where('id', $connection->id)
                ->update(['status' => 'INACTIVE', 'deactivated_at' => now(), 'updated_at' => now()]);
            AuditLogger::log(
                tenantId: $tenantId, userId: $request->user()->id, action: 'payment_gateway.deactivate',
                entityType: 'PaymentGatewayConnection', entityId: $connection->id,
                metadata: ['provider' => $provider, 'from' => 'ACTIVE', 'to' => 'INACTIVE'],
            );
        });

        return $this->index($request);
    }

    /** Intentos de pago del portal, para seguirlos desde el backoffice. */
    public function intents(Request $request)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');

        $rows = DB::table('payment_intents as i')
            ->leftJoin('invoices as inv', 'inv.id', '=', 'i.invoice_id')
            ->leftJoin('payments as p', 'p.id', '=', 'i.payment_id')
            ->where('i.tenant_id', $tenantId)
            ->when($request->query('status'), fn ($q, $status) => $q->where('i.status', $status))
            ->orderByDesc('i.created_at')
            ->paginate(min(100, max(10, (int) $request->query('per_page', 25))), [
                'i.id', 'i.provider', 'i.reference', 'i.amount', 'i.currency', 'i.status',
                'i.provider_reference', 'i.failure_reason', 'i.paid_at', 'i.created_at',
                'inv.invoice_number', 'p.payment_number',
            ]);

        return response()->json($rows);
    }

    // ------------------------------------------------------------------ portal

    /** Pasarelas que el cliente puede usar. */
    public function portalOptions(Request $request)
    {
        return response()->json(['providers' => PaymentIntents::available((string) $request->attributes->get('tenant_id'))]);
    }

    /** El cliente abre el pago de un comprobante suyo. */
    public function portalPay(Request $request, string $invoice)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $customerId = $request->attributes->get('portal_customer_id');
        $data = $request->validate([
            'provider' => ['required', 'string', 'in:'.implode(',', array_keys((array) config('payments.providers')))],
        ]);

        $row = Invoice::query()->where('tenant_id', $tenantId)->where('customer_id', $customerId)
            ->where('status', 'ISSUED')->find($invoice);
        if (! $row) {
            throw ValidationException::withMessages(['invoice' => ['Ese comprobante no existe o no es tuyo.']]);
        }

        // El usuario del portal: su fila es la de `portal_users`; nombre y correo están en `users`.
        $portalUser = DB::table('portal_users as pu')
            ->join('users as u', 'u.id', '=', 'pu.user_id')
            ->where('pu.tenant_id', $tenantId)->where('pu.customer_id', $customerId)
            ->where('pu.user_id', $request->user()->id)
            ->first(['pu.id', 'u.name', 'u.email']);

        // Se vuelve por la misma dirección en la que está la sesión: el subdominio de la empresa o la general.
        $site = \App\Services\TenantSite::slugOf($request) !== null ? \App\Services\TenantSite::base($tenantId) : \App\Services\TenantSite::general();
        $start = PaymentIntents::start($tenantId, $row, $data['provider'], $portalUser?->id, [
            'name' => $portalUser?->name,
            'email' => $portalUser?->email,
            'document' => $row->customer_tax_id,
            'return_url' => $site.config('payments.return_path'),
            'cancel_url' => $site.config('payments.cancel_path'),
        ]);

        return response()->json($start, 201);
    }

    /** En qué quedó un intento. Lo consulta el portal al volver de la pasarela. */
    public function portalIntent(Request $request, string $intent)
    {
        $tenantId = (string) $request->attributes->get('tenant_id');
        $customerId = $request->attributes->get('portal_customer_id');

        $row = DB::table('payment_intents')->where('tenant_id', $tenantId)->where('customer_id', $customerId)
            ->where('id', $intent)->first(['id', 'status', 'provider', 'amount', 'currency', 'failure_reason', 'paid_at']);
        if (! $row) {
            throw ValidationException::withMessages(['intent' => ['Ese pago no existe.']]);
        }

        return response()->json($row);
    }

    // ------------------------------------------------------------------

    /** Guarda un secreto en el Credential Vault (alta o rotación). */
    private function storeSecret(string $tenantId, string $userId, ?string $credentialId, string $name, string $type, string $value, string $reason): string
    {
        if ($credentialId && ($record = CredentialRecord::find($credentialId))) {
            $version = (int) DB::table('credential_versions')->where('credential_id', $credentialId)->max('version') + 1;
            VaultCrypto::storeVersion($tenantId, $credentialId, $value, $userId, $version, $reason);
            CredentialAccessLog::create(['tenant_id' => $tenantId, 'credential_id' => $credentialId, 'user_id' => $userId, 'action' => 'rotate', 'success' => true, 'reason' => $reason]);

            return $record->id;
        }

        $record = CredentialRecord::create([
            'tenant_id' => $tenantId, 'name' => $name, 'credential_type' => $type, 'owner_label' => 'Finanzas', 'status' => 'ACTIVE', 'created_by' => $userId,
        ]);
        VaultCrypto::storeVersion($tenantId, $record->id, $value, $userId, 1, $reason);
        CredentialAccessLog::create(['tenant_id' => $tenantId, 'credential_id' => $record->id, 'user_id' => $userId, 'action' => 'create', 'success' => true, 'reason' => $reason]);

        return $record->id;
    }
}
