<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Bagan akun (COA) hierarkis per rumah tangga (PRD §6.2). Saldo TIDAK disimpan: selalu dihitung dari jurnal (ADR-0003).
        Schema::create('accounts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->uuid('parent_id')->nullable();
            $table->string('code', 20);
            $table->string('name', 150);
            $table->string('type', 20);                       // asset | liability | equity | income | expense
            $table->boolean('is_contra')->default(false);     // mis. akumulasi penyusutan (saldo normal berlawanan)
            $table->boolean('is_cash')->default(false);       // kas/bank/e-wallet: dasar laporan arus kas
            $table->boolean('is_postable')->default(true);    // false = akun grup (hanya agregasi)
            $table->boolean('is_system')->default(false);     // akun bawaan: tidak boleh dihapus / diubah tipenya
            $table->boolean('is_active')->default(true);
            $table->char('currency', 3);                      // ISO 4217 (satu mata uang dasar per rumah tangga)
            $table->text('description')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();

            $table->unique(['household_id', 'code']);
            $table->index(['household_id', 'type']);
            $table->index('parent_id');
        });
        Schema::table('accounts', function (Blueprint $table) {
            $table->foreign('parent_id')->references('id')->on('accounts')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE accounts ADD CONSTRAINT accounts_type_chk CHECK (type IN ('asset','liability','equity','income','expense'))");
        DB::statement('ALTER TABLE accounts ADD CONSTRAINT accounts_not_self_parent_chk CHECK (parent_id IS NULL OR parent_id <> id)');

        // COA versionable: setiap perubahan metadata menyimpan snapshot versi sebelumnya.
        Schema::create('account_revisions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('account_id')->constrained('accounts')->cascadeOnDelete();
            $table->unsignedInteger('version');
            $table->jsonb('snapshot');
            $table->foreignUuid('changed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['account_id', 'version']);
        });

        Schema::create('counterparties', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('type', 20)->default('other');     // vendor | customer | person | institution | other
            $table->string('phone', 40)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->index(['household_id', 'name']);
        });
        DB::statement("ALTER TABLE counterparties ADD CONSTRAINT counterparties_type_chk CHECK (type IN ('vendor','customer','person','institution','other'))");

        // Periode akuntansi: open → closed (dapat dibuka lagi) → locked (permanen).
        Schema::create('accounting_periods', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->string('name', 60);
            $table->date('start_date');
            $table->date('end_date');
            $table->string('status', 10)->default('open');
            $table->timestampTz('closed_at')->nullable();
            $table->uuid('closed_by')->nullable();
            $table->timestampTz('locked_at')->nullable();
            $table->uuid('locked_by')->nullable();
            $table->timestampsTz();

            $table->unique(['household_id', 'start_date', 'end_date']);
            $table->index(['household_id', 'status']);
        });
        DB::statement("ALTER TABLE accounting_periods ADD CONSTRAINT accounting_periods_status_chk CHECK (status IN ('open','closed','locked'))");
        DB::statement('ALTER TABLE accounting_periods ADD CONSTRAINT accounting_periods_dates_chk CHECK (end_date >= start_date)');
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_periods');
        Schema::dropIfExists('counterparties');
        Schema::dropIfExists('account_revisions');
        Schema::dropIfExists('accounts');
    }
};
