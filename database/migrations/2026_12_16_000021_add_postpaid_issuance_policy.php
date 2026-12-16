<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('billing_policies', 'postpaid_issuance')) {
            Schema::table('billing_policies', function (Blueprint $table): void {
                $table->string('postpaid_issuance', 16)->default('earned');
            });
        }
        if (! $this->constraintExists('billing_policy_postpaid_issuance_valid')) {
            DB::statement("ALTER TABLE billing_policies ADD CONSTRAINT billing_policy_postpaid_issuance_valid CHECK (postpaid_issuance IN ('earned','lead'))");
        }

        if (! Schema::hasColumn('billing_accounts', 'postpaid_issuance')) {
            Schema::table('billing_accounts', function (Blueprint $table): void {
                $table->string('postpaid_issuance', 16)->default('earned');
            });
        }
        if (! $this->constraintExists('billing_account_postpaid_issuance_valid')) {
            DB::statement("ALTER TABLE billing_accounts ADD CONSTRAINT billing_account_postpaid_issuance_valid CHECK (postpaid_issuance IN ('earned','lead'))");
        }

        if (! Schema::hasColumn('invoices', 'issuance_basis')) {
            Schema::table('invoices', function (Blueprint $table): void {
                $table->string('issuance_basis', 24)->default('standard');
            });
        }
        if (! $this->constraintExists('invoice_issuance_basis_valid')) {
            DB::statement("ALTER TABLE invoices ADD CONSTRAINT invoice_issuance_basis_valid CHECK (issuance_basis IN ('standard','postpaid_lead') AND (issuance_basis = 'standard' OR kind = 'recurring'))");
        }
    }

    private function constraintExists(string $name): bool
    {
        return DB::selectOne('SELECT 1 FROM pg_constraint WHERE conname = ?', [$name]) !== null;
    }

    public function down(): void
    {
        if (DB::table('billing_accounts')->exists()
            || DB::table('invoices')->where('issuance_basis', 'postpaid_lead')->exists()
            || DB::table('billing_policies')->where('postpaid_issuance', 'lead')->exists()) {
            throw new RuntimeException('Billing schedules, postpaid lead policies or lead invoices exist. Use a forward migration or verified restore.');
        }
        DB::statement('ALTER TABLE invoices DROP CONSTRAINT invoice_issuance_basis_valid');
        Schema::table('invoices', function (Blueprint $table): void {
            $table->dropColumn('issuance_basis');
        });
        DB::statement('ALTER TABLE billing_accounts DROP CONSTRAINT billing_account_postpaid_issuance_valid');
        Schema::table('billing_accounts', function (Blueprint $table): void {
            $table->dropColumn('postpaid_issuance');
        });
        DB::statement('ALTER TABLE billing_policies DROP CONSTRAINT billing_policy_postpaid_issuance_valid');
        Schema::table('billing_policies', function (Blueprint $table): void {
            $table->dropColumn('postpaid_issuance');
        });
    }
};
