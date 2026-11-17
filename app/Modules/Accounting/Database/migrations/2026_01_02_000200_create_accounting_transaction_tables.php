<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TYPES = "'income','expense','transfer','purchase','sale','loan','debt_repayment','receivable','payable','asset_acquisition','asset_disposal','adjustment'";

    public function up(): void
    {
        // Riwayat impor XLSX/CSV (PRD §6.7). Baris mentah disimpan agar pemetaan dapat diubah sebelum commit.
        Schema::create('import_batches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users');
            $table->string('filename', 255);
            $table->string('format', 10);                       // xlsx | csv
            $table->string('status', 20)->default('uploaded');  // uploaded | previewed | committed | rolled_back
            $table->jsonb('headers')->nullable();
            $table->jsonb('mapping')->nullable();
            $table->jsonb('options')->nullable();               // akun bawaan, tipe bawaan, dll.
            $table->unsignedInteger('total_rows')->default(0);
            $table->unsignedInteger('valid_rows')->default(0);
            $table->unsignedInteger('duplicate_rows')->default(0);
            $table->unsignedInteger('error_rows')->default(0);
            $table->unsignedInteger('committed_rows')->default(0);
            $table->timestampTz('committed_at')->nullable();
            $table->timestampTz('rolled_back_at')->nullable();
            $table->timestampsTz();

            $table->index(['household_id', 'created_at']);
        });
        DB::statement("ALTER TABLE import_batches ADD CONSTRAINT import_batches_status_chk CHECK (status IN ('uploaded','previewed','committed','rolled_back'))");

        Schema::create('recurring_transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->string('name', 150);
            $table->string('type', 20);                       // income | expense | transfer
            $table->decimal('amount', 20, 4);
            $table->char('currency', 3);
            $table->foreignUuid('from_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignUuid('to_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignUuid('category_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignUuid('person_id')->nullable()->constrained('persons')->nullOnDelete();
            $table->foreignUuid('counterparty_id')->nullable()->constrained('counterparties')->nullOnDelete();
            $table->string('description', 500);
            $table->string('frequency', 10);                  // daily | weekly | monthly | yearly
            $table->unsignedSmallInteger('interval_n')->default(1);
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->date('next_run_on')->nullable();
            $table->date('last_run_on')->nullable();
            $table->unsignedInteger('runs_count')->default(0);
            $table->boolean('auto_post')->default(false);     // false = dibuat sebagai draf untuk ditinjau
            $table->boolean('is_active')->default(true);
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestampsTz();

            $table->index(['is_active', 'next_run_on']);
            $table->index('household_id');
        });
        DB::statement("ALTER TABLE recurring_transactions ADD CONSTRAINT recurring_type_chk CHECK (type IN ('income','expense','transfer'))");
        DB::statement("ALTER TABLE recurring_transactions ADD CONSTRAINT recurring_frequency_chk CHECK (frequency IN ('daily','weekly','monthly','yearly'))");
        DB::statement('ALTER TABLE recurring_transactions ADD CONSTRAINT recurring_amount_chk CHECK (amount > 0 AND interval_n >= 1)');

        Schema::create('transactions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('status', 10)->default('draft');   // draft | pending | posted | voided
            $table->date('occurred_on');
            $table->string('description', 500);
            $table->decimal('amount', 20, 4);
            $table->char('currency', 3);
            $table->foreignUuid('from_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignUuid('to_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignUuid('category_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignUuid('person_id')->nullable()->constrained('persons')->restrictOnDelete();
            $table->foreignUuid('counterparty_id')->nullable()->constrained('counterparties')->nullOnDelete();
            $table->string('payment_method', 30)->nullable();
            $table->string('reference_no', 100)->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_advanced')->default(false);   // true = baris jurnal eksplisit (transaction_lines)
            $table->foreignUuid('created_by')->constrained('users');
            $table->timestampTz('submitted_at')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at')->nullable();
            $table->timestampTz('posted_at')->nullable();
            $table->uuid('posted_by')->nullable();
            $table->timestampTz('voided_at')->nullable();
            $table->uuid('voided_by')->nullable();
            $table->text('void_reason')->nullable();
            $table->uuid('reversal_journal_entry_id')->nullable();   // FK ditambahkan setelah journal_entries ada
            $table->string('idempotency_key', 100)->nullable();
            $table->foreignUuid('import_batch_id')->nullable()->constrained('import_batches')->nullOnDelete();
            $table->char('import_hash', 64)->nullable();
            $table->foreignUuid('recurring_id')->nullable()->constrained('recurring_transactions')->nullOnDelete();
            $table->uuid('activity_id')->nullable();          // modul Media (tanpa FK: rentang migrasi lebih akhir)
            $table->uuid('asset_id')->nullable();             // modul Assets (tanpa FK)
            $table->string('source_type', 40)->nullable();
            $table->uuid('source_id')->nullable();
            $table->timestampsTz();

            $table->index(['household_id', 'occurred_on']);
            $table->index(['household_id', 'status']);
            $table->index(['household_id', 'type']);
            $table->index('import_batch_id');
            $table->index(['household_id', 'import_hash']);
            $table->index('activity_id');
            $table->index('asset_id');
        });
        DB::statement('CREATE UNIQUE INDEX transactions_idempotency_unique ON transactions (household_id, idempotency_key) WHERE idempotency_key IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX transactions_recurring_once ON transactions (recurring_id, occurred_on) WHERE recurring_id IS NOT NULL');
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_type_chk CHECK (type IN ('.self::TYPES.'))');
        DB::statement("ALTER TABLE transactions ADD CONSTRAINT transactions_status_chk CHECK (status IN ('draft','pending','posted','voided'))");
        DB::statement('ALTER TABLE transactions ADD CONSTRAINT transactions_amount_chk CHECK (amount > 0)');

        Schema::create('import_rows', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('import_batch_id')->constrained('import_batches')->cascadeOnDelete();
            $table->unsignedInteger('row_no');
            $table->jsonb('raw');
            $table->jsonb('parsed')->nullable();
            $table->string('status', 12)->default('pending'); // pending | valid | duplicate | error | imported
            $table->jsonb('errors')->nullable();
            $table->char('hash', 64)->nullable();
            $table->foreignUuid('transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['import_batch_id', 'row_no']);
            $table->index(['import_batch_id', 'status']);
        });
        DB::statement("ALTER TABLE import_rows ADD CONSTRAINT import_rows_status_chk CHECK (status IN ('pending','valid','duplicate','error','imported'))");

        // Baris draf untuk formulir lanjutan (jurnal eksplisit). Setelah posting, jurnal sesungguhnya ada di journal_lines.
        Schema::create('transaction_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('transaction_id')->constrained('transactions')->cascadeOnDelete();
            $table->foreignUuid('account_id')->constrained('accounts')->restrictOnDelete();
            $table->decimal('debit', 20, 4)->default(0);
            $table->decimal('credit', 20, 4)->default(0);
            $table->string('memo', 255)->nullable();
            $table->foreignUuid('person_id')->nullable()->constrained('persons')->restrictOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestampsTz();

            $table->index('transaction_id');
        });
        DB::statement('ALTER TABLE transaction_lines ADD CONSTRAINT transaction_lines_amounts_chk CHECK (debit >= 0 AND credit >= 0 AND ((debit > 0)::int + (credit > 0)::int) = 1)');

        Schema::create('transaction_attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('transaction_id')->constrained('transactions')->cascadeOnDelete();
            $table->string('disk', 30);
            $table->string('path', 500);                      // nama acak; tidak pernah dilayani dari URL publik
            $table->string('original_name', 255);
            $table->string('mime_type', 100);
            $table->unsignedBigInteger('size_bytes');
            $table->char('sha256', 64);
            $table->uuid('uploaded_by');
            $table->timestampsTz();

            $table->index('transaction_id');
        });

        // Jurnal: header + baris. IMMUTABLE (trigger di migrasi trigger). Koreksi = jurnal pembalik.
        Schema::create('journal_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->restrictOnDelete();
            $table->foreignUuid('transaction_id')->constrained('transactions')->restrictOnDelete();
            $table->date('entry_date');
            $table->string('description', 500);
            $table->string('reference', 100)->nullable();
            $table->char('currency', 3);
            $table->uuid('reversal_of_id')->nullable();       // entri yang dibalik oleh entri ini
            $table->uuid('posted_by');
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['household_id', 'entry_date']);
            $table->index('transaction_id');
            $table->unique('reversal_of_id');                 // satu entri hanya dapat dibalik sekali
        });
        Schema::table('journal_entries', function (Blueprint $table) {
            $table->foreign('reversal_of_id')->references('id')->on('journal_entries')->restrictOnDelete();
        });
        Schema::table('transactions', function (Blueprint $table) {
            $table->foreign('reversal_journal_entry_id')->references('id')->on('journal_entries')->restrictOnDelete();
        });

        Schema::create('journal_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->foreignUuid('household_id')->constrained('households')->restrictOnDelete(); // denormalisasi (immutable) untuk agregasi cepat
            $table->foreignUuid('account_id')->constrained('accounts')->restrictOnDelete();
            $table->date('entry_date');                                                          // denormalisasi dari header
            $table->decimal('debit', 20, 4)->default(0);
            $table->decimal('credit', 20, 4)->default(0);
            $table->string('memo', 255)->nullable();
            $table->foreignUuid('person_id')->nullable()->constrained('persons')->restrictOnDelete(); // alokasi anggota
            $table->unsignedSmallInteger('line_no')->default(0);
            $table->timestampTz('created_at')->useCurrent();

            $table->index('journal_entry_id');
            $table->index(['account_id', 'entry_date']);
            $table->index(['household_id', 'entry_date']);
            $table->index('person_id');
        });
        DB::statement('ALTER TABLE journal_lines ADD CONSTRAINT journal_lines_amounts_chk CHECK (debit >= 0 AND credit >= 0 AND ((debit > 0)::int + (credit > 0)::int) = 1)');
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropForeign(['reversal_journal_entry_id']);
        });
        Schema::dropIfExists('journal_lines');
        Schema::dropIfExists('journal_entries');
        Schema::dropIfExists('transaction_attachments');
        Schema::dropIfExists('transaction_lines');
        Schema::dropIfExists('import_rows');
        Schema::dropIfExists('transactions');
        Schema::dropIfExists('recurring_transactions');
        Schema::dropIfExists('import_batches');
    }
};
