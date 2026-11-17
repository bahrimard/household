<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const METHODS = "'straight_line','declining_balance','double_declining'";

    public function up(): void
    {
        // Tabel referensi metode penyusutan. Strateginya sendiri hidup di Domain (kode); tabel ini untuk integritas & label.
        Schema::create('depreciation_methods', function (Blueprint $table) {
            $table->string('code', 30)->primary();
            $table->string('label', 80);
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(100);
        });
        DB::table('depreciation_methods')->insert([
            ['code' => 'straight_line', 'label' => 'Garis lurus', 'description' => '(Biaya - residu) dibagi rata sepanjang umur manfaat.', 'sort_order' => 10],
            ['code' => 'declining_balance', 'label' => 'Saldo menurun', 'description' => 'Tarif = faktor / umur manfaat dikalikan nilai buku awal periode, beralih ke garis lurus agar mencapai residu.', 'sort_order' => 20],
            ['code' => 'double_declining', 'label' => 'Saldo menurun ganda', 'description' => 'Seperti saldo menurun dengan faktor 2 kali tarif garis lurus.', 'sort_order' => 30],
        ]);

        // Kategori aset: baris dengan household_id NULL adalah bawaan global; rumah tangga dapat menambah kategori sendiri.
        Schema::create('asset_categories', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->nullable()->constrained('households')->cascadeOnDelete();
            $table->string('key', 40);
            $table->string('name', 100);
            $table->unsignedSmallInteger('default_useful_life_months')->default(0);
            $table->string('default_method', 30)->default('straight_line');
            $table->decimal('salvage_percent', 7, 4)->default(0);       // persen dari biaya perolehan
            $table->boolean('is_depreciable')->default(true);           // tanah, perhiasan, dsb. tidak disusutkan
            $table->string('default_asset_account_code', 20)->default('1900'); // dipetakan ke akun rumah tangga saat dipakai
            $table->decimal('market_decay_percent', 7, 4)->default(0);  // peluruhan nilai pasar per tahun (nominal)
            $table->unsignedSmallInteger('sort_order')->default(100);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();

            $table->index('household_id');
        });
        DB::statement("CREATE UNIQUE INDEX asset_categories_key_unique ON asset_categories (key, COALESCE(household_id, '00000000-0000-0000-0000-000000000000'::uuid))");
        DB::statement('ALTER TABLE asset_categories ADD CONSTRAINT asset_categories_method_chk CHECK (default_method IN ('.self::METHODS.'))');
        DB::statement('ALTER TABLE asset_categories ADD CONSTRAINT asset_categories_values_chk CHECK (salvage_percent BETWEEN 0 AND 100 AND market_decay_percent BETWEEN 0 AND 100 AND default_useful_life_months BETWEEN 0 AND 1200)');

        $now = now();
        $seed = [
            // key, nama, umur (bulan), metode, residu %, disusutkan, akun, peluruhan pasar %/tahun, urutan
            ['electronics', 'Elektronik', 48, 'straight_line', '10', true, '1510', '25', 10],
            ['vehicle', 'Kendaraan', 96, 'declining_balance', '15', true, '1500', '12', 20],
            ['furniture', 'Furnitur', 96, 'straight_line', '10', true, '1520', '10', 30],
            ['property', 'Properti (bangunan)', 240, 'straight_line', '20', true, '1530', '0', 40],
            ['land', 'Tanah (tidak disusutkan)', 0, 'straight_line', '0', false, '1530', '0', 50],
            ['jewelry', 'Perhiasan', 0, 'straight_line', '0', false, '1900', '0', 60],
            ['other', 'Lain-lain', 60, 'straight_line', '10', true, '1900', '15', 70],
        ];
        foreach ($seed as [$key, $name, $life, $method, $salvage, $depreciable, $account, $decay, $order]) {
            DB::table('asset_categories')->insert([
                'id' => (string) Str::uuid7(), 'household_id' => null, 'key' => $key, 'name' => $name,
                'default_useful_life_months' => $life, 'default_method' => $method, 'salvage_percent' => $salvage,
                'is_depreciable' => $depreciable, 'default_asset_account_code' => $account, 'market_decay_percent' => $decay,
                'sort_order' => $order, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        Schema::create('assets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->string('name', 150);
            $table->foreignUuid('category_id')->constrained('asset_categories')->restrictOnDelete();
            $table->text('description')->nullable();
            $table->string('serial_number', 100)->nullable();
            $table->string('location', 150)->nullable();
            $table->string('condition', 12)->default('good');          // new | excellent | good | fair | poor
            $table->date('warranty_until')->nullable();
            $table->date('acquisition_date');
            $table->decimal('acquisition_cost', 20, 4);
            $table->char('currency', 3);
            $table->decimal('salvage_value', 20, 4)->default(0);
            $table->boolean('is_depreciable')->default(true);
            $table->unsignedSmallInteger('useful_life_months')->default(0);
            $table->string('depreciation_method', 30)->default('straight_line');
            $table->decimal('declining_factor', 6, 3)->nullable();     // hanya untuk declining_balance (mis. 1.5)
            $table->date('depreciation_start');
            $table->string('status', 12)->default('active');           // active | sold | disposed | written_off
            $table->string('classification', 10)->default('shared');   // shared | private (private: hanya pemilik)
            $table->foreignUuid('asset_account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignUuid('accumulated_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignUuid('expense_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->uuid('acquisition_transaction_id')->nullable();    // modul Accounting (tanpa FK)
            $table->uuid('acquisition_journal_entry_id')->nullable();
            $table->string('idempotency_key', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->index(['household_id', 'status']);
            $table->index(['household_id', 'category_id']);
            $table->index(['household_id', 'name']);
        });
        DB::statement('CREATE UNIQUE INDEX assets_idempotency_unique ON assets (household_id, idempotency_key) WHERE idempotency_key IS NOT NULL');
        DB::statement('CREATE UNIQUE INDEX assets_acquisition_tx_unique ON assets (acquisition_transaction_id) WHERE acquisition_transaction_id IS NOT NULL');
        DB::statement("ALTER TABLE assets ADD CONSTRAINT assets_status_chk CHECK (status IN ('active','sold','disposed','written_off'))");
        DB::statement("ALTER TABLE assets ADD CONSTRAINT assets_classification_chk CHECK (classification IN ('shared','private'))");
        DB::statement("ALTER TABLE assets ADD CONSTRAINT assets_condition_chk CHECK (condition IN ('new','excellent','good','fair','poor'))");
        DB::statement('ALTER TABLE assets ADD CONSTRAINT assets_method_chk CHECK (depreciation_method IN ('.self::METHODS.'))');
        DB::statement('ALTER TABLE assets ADD CONSTRAINT assets_amounts_chk CHECK (acquisition_cost >= 0 AND salvage_value >= 0 AND salvage_value <= acquisition_cost)');
        DB::statement('ALTER TABLE assets ADD CONSTRAINT assets_life_chk CHECK (useful_life_months BETWEEN 0 AND 1200 AND (is_depreciable = false OR useful_life_months >= 1))');
        DB::statement('ALTER TABLE assets ADD CONSTRAINT assets_factor_chk CHECK (declining_factor IS NULL OR (declining_factor > 0 AND declining_factor <= 5))');
        DB::statement('ALTER TABLE assets ADD CONSTRAINT assets_method_fk FOREIGN KEY (depreciation_method) REFERENCES depreciation_methods (code)');

        // Kepemilikan terpisah dari keanggotaan rumah tangga (PRD §14.4, §15.4 poin 9). Tanpa baris = milik bersama rumah tangga.
        Schema::create('asset_owners', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->foreignUuid('person_id')->constrained('persons')->restrictOnDelete();
            $table->decimal('ownership_percent', 7, 4);
            $table->timestampsTz();

            $table->unique(['asset_id', 'person_id']);
            $table->index('person_id');
        });
        DB::statement('ALTER TABLE asset_owners ADD CONSTRAINT asset_owners_percent_chk CHECK (ownership_percent > 0 AND ownership_percent <= 100)');
        // Jumlah persen per aset harus tepat 100 (diperiksa saat COMMIT; di dalam transaksi tes gunakan SET CONSTRAINTS ALL IMMEDIATE).
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION check_asset_owners_total() RETURNS trigger AS $$
            DECLARE
                target uuid;
                total numeric;
                cnt integer;
            BEGIN
                target := COALESCE(NEW.asset_id, OLD.asset_id);
                SELECT COALESCE(SUM(ownership_percent), 0), COUNT(*) INTO total, cnt FROM asset_owners WHERE asset_id = target;
                IF cnt > 0 AND total <> 100 THEN
                    RAISE EXCEPTION 'Total kepemilikan aset % harus 100 persen (saat ini %)', target, total
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                RETURN NULL;
            END;
            $$ LANGUAGE plpgsql;
        SQL);
        DB::unprepared('CREATE CONSTRAINT TRIGGER asset_owners_total_chk AFTER INSERT OR UPDATE OR DELETE ON asset_owners DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_asset_owners_total()');

        Schema::create('depreciation_schedules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->unsignedSmallInteger('period_no');
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('amount', 20, 4);
            $table->decimal('accumulated', 20, 4);
            $table->decimal('book_value_after', 20, 4);
            $table->string('status', 10)->default('scheduled');        // scheduled | posted | skipped
            $table->uuid('journal_entry_id')->nullable();
            $table->timestampTz('posted_at')->nullable();
            $table->string('skip_reason', 255)->nullable();            // mis. periode terkunci (status tetap scheduled) atau aset dilepas
            $table->timestampTz('last_attempt_at')->nullable();
            $table->timestampsTz();

            $table->unique(['asset_id', 'period_no']);
            $table->index(['household_id', 'status', 'period_end']);
        });
        DB::statement("ALTER TABLE depreciation_schedules ADD CONSTRAINT depreciation_schedules_status_chk CHECK (status IN ('scheduled','posted','skipped'))");
        DB::statement('ALTER TABLE depreciation_schedules ADD CONSTRAINT depreciation_schedules_amounts_chk CHECK (amount >= 0 AND accumulated >= 0 AND book_value_after >= 0 AND period_end >= period_start)');
        DB::statement("ALTER TABLE depreciation_schedules ADD CONSTRAINT depreciation_schedules_posted_chk CHECK (status <> 'posted' OR (journal_entry_id IS NOT NULL AND posted_at IS NOT NULL))");

        Schema::create('asset_valuations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->date('valued_on');
            $table->string('type', 10);                                 // book | market | appraisal
            $table->decimal('amount', 20, 4);
            $table->string('source', 150)->nullable();                  // mis. "Harga jual unit sejenis di marketplace"
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->index(['asset_id', 'valued_on']);
        });
        DB::statement("ALTER TABLE asset_valuations ADD CONSTRAINT asset_valuations_type_chk CHECK (type IN ('book','market','appraisal'))");
        DB::statement('ALTER TABLE asset_valuations ADD CONSTRAINT asset_valuations_amount_chk CHECK (amount >= 0)');

        Schema::create('asset_maintenance_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('asset_id')->constrained('assets')->cascadeOnDelete();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->date('performed_on');
            $table->string('description', 500);
            $table->decimal('cost', 20, 4)->default(0);
            $table->string('vendor', 150)->nullable();
            $table->date('next_due_on')->nullable();
            $table->uuid('transaction_id')->nullable();                 // transaksi biaya di Accounting (tanpa FK)
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->index(['asset_id', 'performed_on']);
        });
        DB::statement('ALTER TABLE asset_maintenance_records ADD CONSTRAINT asset_maintenance_cost_chk CHECK (cost >= 0)');

        Schema::create('asset_disposals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('asset_id')->constrained('assets')->restrictOnDelete();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->date('disposed_on');
            $table->string('disposal_type', 12);                        // sold | disposed | written_off
            $table->decimal('proceeds', 20, 4)->default(0);             // harga jual bruto
            $table->decimal('selling_costs', 20, 4)->default(0);        // biaya penjualan (komisi, ongkos, dsb.)
            $table->decimal('accumulated_at_disposal', 20, 4)->default(0);
            $table->decimal('book_value_at_disposal', 20, 4);
            $table->decimal('gain_loss', 20, 4);                        // + laba, - rugi: (proceeds - selling_costs) - book value
            $table->foreignUuid('proceeds_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->string('counterparty', 150)->nullable();
            $table->uuid('transaction_id')->nullable();
            $table->foreignUuid('journal_entry_id')->nullable()->constrained('journal_entries')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by')->constrained('users')->restrictOnDelete();
            $table->timestampsTz();

            $table->unique('asset_id');                                 // satu aset hanya dapat dilepas sekali
            $table->index(['household_id', 'disposed_on']);
        });
        DB::statement("ALTER TABLE asset_disposals ADD CONSTRAINT asset_disposals_type_chk CHECK (disposal_type IN ('sold','disposed','written_off'))");
        DB::statement('ALTER TABLE asset_disposals ADD CONSTRAINT asset_disposals_amounts_chk CHECK (proceeds >= 0 AND selling_costs >= 0 AND book_value_at_disposal >= 0 AND accumulated_at_disposal >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_disposals');
        Schema::dropIfExists('asset_maintenance_records');
        Schema::dropIfExists('asset_valuations');
        Schema::dropIfExists('depreciation_schedules');
        DB::unprepared('DROP TRIGGER IF EXISTS asset_owners_total_chk ON asset_owners');
        Schema::dropIfExists('asset_owners');
        DB::unprepared('DROP FUNCTION IF EXISTS check_asset_owners_total()');
        Schema::dropIfExists('assets');
        Schema::dropIfExists('asset_categories');
        Schema::dropIfExists('depreciation_methods');
    }
};
