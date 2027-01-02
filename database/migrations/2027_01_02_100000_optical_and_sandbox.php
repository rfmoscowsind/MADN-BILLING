<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
CREATE TABLE IF NOT EXISTS qa_optical_links(acs varchar(64) PRIMARY KEY,gpon varchar(64) UNIQUE,version integer NOT NULL DEFAULT 1,source text NOT NULL,updated_at timestamptz NOT NULL DEFAULT now());
CREATE TABLE IF NOT EXISTS qa_optical_history(acs varchar(64),previous varchar(64),gpon varchar(64),version integer,source text,admin_id bigint,updated_at timestamptz DEFAULT now(),PRIMARY KEY(acs,version));
CREATE TABLE IF NOT EXISTS qa_tripay_sandbox (
    merchant_ref varchar(22) PRIMARY KEY,
    reference varchar(100) UNIQUE,
    method varchar(16) NOT NULL,
    principal integer NOT NULL CHECK (principal BETWEEN 1 AND 1000000),
    fee_customer bigint CHECK (fee_customer >= 0),
    status text NOT NULL CHECK (status IN ('CREATING','UNPAID','PAID','EXPIRED','FAILED','REFUND')),
    created_at timestamptz NOT NULL DEFAULT now(),
    verified_at timestamptz
);
SQL);
    }
    public function down(): void
    {
        throw new RuntimeException('Preserve existing optical mappings and checkout audit. Revert the app only.');
    }
};
