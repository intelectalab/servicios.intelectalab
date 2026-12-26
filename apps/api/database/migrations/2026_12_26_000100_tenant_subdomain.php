<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Subdominio de cada empresa: `tenants.subdomain_ready` guarda el nombre corto que ya abre con su
 * certificado (lo anota infrastructure/deploy/subdominios.sh). Solo añade; corre con erp_user.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE tenants ADD COLUMN IF NOT EXISTS subdomain_ready citext;
            CREATE UNIQUE INDEX IF NOT EXISTS tenants_subdomain_ready_unique ON tenants (subdomain_ready);
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS tenants_subdomain_ready_unique;
            ALTER TABLE tenants DROP COLUMN IF EXISTS subdomain_ready;
        SQL);
    }
};
