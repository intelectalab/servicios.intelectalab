<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Lotes de pago: lo que faltó en 2026_11_26_000100.
 * - Permisos de la app (erp_app) en las dos tablas: la migración anterior no le daba ninguno.
 * - Aislamiento por empresa (RLS) en payment_batches y payment_batch_items, como toda tabla de empresa.
 * - Los permisos payment_batches.* pertenecen al módulo COMPRAS: sin el módulo no se usan y Roles los muestra.
 * - Documento del beneficiario (RUC o DNI) para el archivo del banco.
 * - Un lote solo pasa a Aprobado con quien aprueba (la segregación ya estaba en el CHECK).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE payment_batch_items ADD COLUMN IF NOT EXISTS beneficiary_document varchar(20);

            -- La migración anterior no le dio nada a la app: solo lo que usa (sin borrar; anular es un estado).
            REVOKE ALL ON payment_batches, payment_batch_items FROM erp_app;
            GRANT SELECT, INSERT, UPDATE ON payment_batches, payment_batch_items TO erp_app;

            DO $$
            DECLARE t text;
            BEGIN
                FOREACH t IN ARRAY ARRAY['payment_batches', 'payment_batch_items'] LOOP
                    EXECUTE format('ALTER TABLE %I ENABLE ROW LEVEL SECURITY', t);
                    EXECUTE format('DROP POLICY IF EXISTS tenant_isolation ON %I', t);
                    EXECUTE format('CREATE POLICY tenant_isolation ON %I USING (tenant_id = app_tenant_id()) WITH CHECK (tenant_id = app_tenant_id())', t);
                END LOOP;
            END $$;

            -- Un detalle solo apunta a un lote de su misma empresa.
            CREATE UNIQUE INDEX IF NOT EXISTS ux_payment_batches_tenant_id ON payment_batches (tenant_id, id);
            ALTER TABLE payment_batch_items DROP CONSTRAINT IF EXISTS payment_batch_items_batch_tenant_fk;
            ALTER TABLE payment_batch_items ADD CONSTRAINT payment_batch_items_batch_tenant_fk
                FOREIGN KEY (tenant_id, batch_id) REFERENCES payment_batches (tenant_id, id) ON DELETE CASCADE;

            ALTER TABLE payment_batches DROP CONSTRAINT IF EXISTS payment_batches_approval_check;
            ALTER TABLE payment_batches ADD CONSTRAINT payment_batches_approval_check
                CHECK (status NOT IN ('APPROVED', 'SENT', 'CONFIRMED') OR approved_by IS NOT NULL);

            UPDATE module_catalog
               SET permission_prefixes = permission_prefixes || '["payment_batches"]'::jsonb
             WHERE code = 'COMPRAS' AND NOT (permission_prefixes ? 'payment_batches');
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            UPDATE module_catalog SET permission_prefixes = permission_prefixes - 'payment_batches' WHERE code = 'COMPRAS';
            ALTER TABLE payment_batches DROP CONSTRAINT IF EXISTS payment_batches_approval_check;
            ALTER TABLE payment_batch_items DROP CONSTRAINT IF EXISTS payment_batch_items_batch_tenant_fk;
            DROP INDEX IF EXISTS ux_payment_batches_tenant_id;
            DROP POLICY IF EXISTS tenant_isolation ON payment_batch_items;
            DROP POLICY IF EXISTS tenant_isolation ON payment_batches;
            ALTER TABLE payment_batch_items DISABLE ROW LEVEL SECURITY;
            ALTER TABLE payment_batches DISABLE ROW LEVEL SECURITY;
            ALTER TABLE payment_batch_items DROP COLUMN IF EXISTS beneficiary_document;
        SQL);
    }
};
