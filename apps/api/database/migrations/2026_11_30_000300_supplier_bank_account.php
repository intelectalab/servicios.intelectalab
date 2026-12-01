<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Cuenta bancaria del proveedor (banco, cuenta y CCI), adonde se le transfiere al pagarle por lote.
 * Va junto a su cuenta de detracciones, en el rol Proveedor. El CCI tiene 20 dígitos.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS bank_name varchar(40);
            ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS bank_account varchar(30);
            ALTER TABLE suppliers ADD COLUMN IF NOT EXISTS bank_cci varchar(20);
            ALTER TABLE suppliers DROP CONSTRAINT IF EXISTS suppliers_bank_cci_check;
            ALTER TABLE suppliers ADD CONSTRAINT suppliers_bank_cci_check CHECK (bank_cci IS NULL OR bank_cci ~ '^\d{20}$');
            ALTER TABLE suppliers DROP CONSTRAINT IF EXISTS suppliers_bank_account_check;
            ALTER TABLE suppliers ADD CONSTRAINT suppliers_bank_account_check CHECK (bank_account IS NULL OR bank_account ~ '^[0-9][0-9-]{5,28}[0-9]$');
            -- Con cuenta o CCI, el banco es obligatorio.
            ALTER TABLE suppliers DROP CONSTRAINT IF EXISTS suppliers_bank_name_check;
            ALTER TABLE suppliers ADD CONSTRAINT suppliers_bank_name_check CHECK ((bank_account IS NULL AND bank_cci IS NULL) OR bank_name IS NOT NULL);
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE suppliers DROP CONSTRAINT IF EXISTS suppliers_bank_name_check;
            ALTER TABLE suppliers DROP CONSTRAINT IF EXISTS suppliers_bank_account_check;
            ALTER TABLE suppliers DROP CONSTRAINT IF EXISTS suppliers_bank_cci_check;
            ALTER TABLE suppliers DROP COLUMN IF EXISTS bank_cci;
            ALTER TABLE suppliers DROP COLUMN IF EXISTS bank_account;
            ALTER TABLE suppliers DROP COLUMN IF EXISTS bank_name;
        SQL);
    }
};
