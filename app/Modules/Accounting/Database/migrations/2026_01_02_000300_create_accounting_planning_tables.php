<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Anggaran per akun beban/pendapatan (termasuk akun grup, realisasi dijumlahkan dari turunannya).
        Schema::create('budgets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('account_id')->constrained('accounts')->cascadeOnDelete();
            $table->string('period_type', 10);                // monthly | yearly
            $table->date('period_start');
            $table->decimal('amount', 20, 4);
            $table->text('notes')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestampsTz();

            $table->unique(['household_id', 'account_id', 'period_type', 'period_start']);
        });
        DB::statement("ALTER TABLE budgets ADD CONSTRAINT budgets_period_chk CHECK (period_type IN ('monthly','yearly'))");
        DB::statement('ALTER TABLE budgets ADD CONSTRAINT budgets_amount_chk CHECK (amount >= 0)');

        // Rekonsiliasi kas/bank. Jurnal immutable, jadi penandaan "cleared" disimpan terpisah (bukan di baris jurnal).
        Schema::create('reconciliations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('account_id')->constrained('accounts')->restrictOnDelete();
            $table->date('statement_date');
            $table->decimal('statement_balance', 20, 4);
            $table->string('status', 10)->default('open');    // open | completed
            $table->text('notes')->nullable();
            $table->decimal('cleared_balance', 20, 4)->nullable(); // dibekukan saat selesai
            $table->timestampTz('completed_at')->nullable();
            $table->uuid('completed_by')->nullable();
            $table->uuid('created_by');
            $table->timestampsTz();

            $table->index(['household_id', 'account_id', 'status']);
        });
        DB::statement("ALTER TABLE reconciliations ADD CONSTRAINT reconciliations_status_chk CHECK (status IN ('open','completed'))");

        Schema::create('reconciliation_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('reconciliation_id')->constrained('reconciliations')->cascadeOnDelete();
            $table->foreignUuid('journal_line_id')->constrained('journal_lines')->restrictOnDelete();
            $table->timestampTz('cleared_at')->useCurrent();

            $table->unique('journal_line_id');                // satu baris jurnal hanya dapat di-clear sekali
            $table->index('reconciliation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reconciliation_items');
        Schema::dropIfExists('reconciliations');
        Schema::dropIfExists('budgets');
    }
};
