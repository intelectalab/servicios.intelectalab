<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lotes de pago a proveedores con generación de archivos bancarios (BCP Telecrédito, BBVA, etc.)
 * y segregación de funciones (quien aprueba no es quien arma el lote).
 * Kit v1.5: D-40, D-46, HU-TRE-DOM-PAYMENT-BATCH, HU-P-TRE-03, HU-TRE-BATCH-FILE.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            -- 1. Tablas de lotes de pago
            CREATE TABLE IF NOT EXISTS payment_batches (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                number varchar(50) NOT NULL,
                financial_account_id uuid NOT NULL REFERENCES financial_accounts(id) ON DELETE RESTRICT,
                currency char(3) NOT NULL DEFAULT 'PEN',
                payment_date date NOT NULL,
                file_format varchar(20) NOT NULL DEFAULT 'BCP',
                item_count integer NOT NULL DEFAULT 0,
                total_amount numeric(14,2) NOT NULL DEFAULT 0,
                status varchar(20) NOT NULL DEFAULT 'DRAFT',
                approved_by uuid REFERENCES users(id) ON DELETE SET NULL,
                approved_at timestamptz,
                sent_at timestamptz,
                confirmed_at timestamptz,
                note text,
                rejection_reason text,
                lock_version integer NOT NULL DEFAULT 0,
                created_by uuid REFERENCES users(id) ON DELETE SET NULL,
                updated_by uuid REFERENCES users(id) ON DELETE SET NULL,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT payment_batches_tenant_number_unique UNIQUE (tenant_id, number),
                CONSTRAINT payment_batches_currency_check CHECK (currency IN ('PEN', 'USD')),
                CONSTRAINT payment_batches_file_format_check CHECK (file_format IN ('BCP', 'BBVA', 'INTERBANK', 'SCOTIABANK', 'GENERICO')),
                CONSTRAINT payment_batches_status_check CHECK (status IN ('DRAFT', 'SUBMITTED', 'APPROVED', 'SENT', 'CONFIRMED', 'REJECTED', 'CANCELLED')),
                CONSTRAINT payment_batches_segregation_check CHECK (approved_by IS NULL OR approved_by <> created_by),
                CONSTRAINT payment_batches_totals_check CHECK (item_count >= 0 AND total_amount >= 0)
            );

            CREATE INDEX IF NOT EXISTS ix_payment_batches_tenant_status ON payment_batches (tenant_id, status);
            CREATE INDEX IF NOT EXISTS ix_payment_batches_tenant_date ON payment_batches (tenant_id, payment_date);

            CREATE TABLE IF NOT EXISTS payment_batch_items (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                tenant_id uuid NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                batch_id uuid NOT NULL REFERENCES payment_batches(id) ON DELETE CASCADE,
                payable_id uuid NOT NULL REFERENCES payables(id) ON DELETE RESTRICT,
                supplier_id uuid NOT NULL REFERENCES suppliers(id) ON DELETE RESTRICT,
                amount numeric(14,2) NOT NULL,
                beneficiary_name text NOT NULL,
                beneficiary_bank text NOT NULL DEFAULT 'BCP',
                beneficiary_account text,
                beneficiary_cci text,
                status varchar(20) NOT NULL DEFAULT 'INCLUDED',
                supplier_payment_id uuid REFERENCES supplier_payments(id) ON DELETE SET NULL,
                rejection_reason text,
                created_at timestamptz NOT NULL DEFAULT now(),
                updated_at timestamptz NOT NULL DEFAULT now(),
                CONSTRAINT payment_batch_items_tenant_id_key UNIQUE (tenant_id, id),
                CONSTRAINT payment_batch_items_unique UNIQUE (tenant_id, batch_id, payable_id),
                CONSTRAINT payment_batch_items_status_check CHECK (status IN ('INCLUDED', 'PAID', 'REJECTED')),
                CONSTRAINT payment_batch_items_amount_check CHECK (amount > 0),
                CONSTRAINT payment_batch_items_account_check CHECK (beneficiary_account IS NOT NULL OR beneficiary_cci IS NOT NULL)
            );

            CREATE INDEX IF NOT EXISTS ix_payment_batch_items_batch ON payment_batch_items (tenant_id, batch_id);
            CREATE INDEX IF NOT EXISTS ix_payment_batch_items_payable ON payment_batch_items (tenant_id, payable_id);

            -- 2. Permisos
            INSERT INTO permissions (code, name, description) VALUES
                ('payment_batches.view', 'Ver lotes de pago', 'Consultar lotes de pago masivo a proveedores y su detalle.'),
                ('payment_batches.create', 'Crear lotes de pago', 'Armar y modificar lotes de pago a proveedores con cuentas por pagar pendientes.'),
                ('payment_batches.approve', 'Aprobar lotes de pago', 'Aprobar o rechazar lotes de pago (sujeto a segregación de funciones respecto al creador).'),
                ('payment_batches.confirm', 'Confirmar lotes de pago', 'Confirmar y aplicar el pago masivo liquidando las cuentas por pagar asociadas.')
            ON CONFLICT (code) DO NOTHING;

            -- Asignación a roles con gestión de compras/finanzas
            INSERT INTO role_permissions (role_id, permission_id)
            SELECT r.id, p.id
            FROM roles r
            CROSS JOIN permissions p
            WHERE p.code IN ('payment_batches.view', 'payment_batches.create', 'payment_batches.confirm')
              AND upper(r.code) IN ('ADMIN', 'GERENCIA', 'FINANZAS', 'CONTABILIDAD')
            ON CONFLICT DO NOTHING;

            -- Permiso de aprobación para Gerencia y Finanzas
            INSERT INTO role_permissions (role_id, permission_id)
            SELECT r.id, p.id
            FROM roles r
            CROSS JOIN permissions p
            WHERE p.code = 'payment_batches.approve'
              AND upper(r.code) IN ('ADMIN', 'GERENCIA', 'FINANZAS')
            ON CONFLICT DO NOTHING;
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TABLE IF EXISTS payment_batch_items CASCADE;
            DROP TABLE IF EXISTS payment_batches CASCADE;
            DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE code LIKE 'payment_batches.%');
            DELETE FROM permissions WHERE code LIKE 'payment_batches.%';
        SQL);
    }
};
