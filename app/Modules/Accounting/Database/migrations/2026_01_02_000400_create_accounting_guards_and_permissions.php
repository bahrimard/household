<?php

use App\Modules\Access\Contracts\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Jurnal immutable (ADR-0003 poin 1): fungsi forbid_mutation() berasal dari modul Audit.
        foreach (['journal_entries', 'journal_lines'] as $table) {
            DB::unprepared("CREATE TRIGGER {$table}_immutable BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION forbid_mutation()");
        }

        // 2. Jurnal harus seimbang di level database (ADR-0003 poin 2). Constraint trigger DEFERRED: diperiksa saat COMMIT,
        //    setelah header dan semua barisnya masuk. Di dalam transaksi tes gunakan SET CONSTRAINTS ALL IMMEDIATE.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION check_journal_balanced() RETURNS trigger AS $$
            DECLARE
                entry_id uuid;
                total_debit numeric;
                total_credit numeric;
                line_count integer;
                foreign_accounts integer;
            BEGIN
                IF TG_TABLE_NAME = 'journal_entries' THEN
                    entry_id := NEW.id;
                ELSE
                    entry_id := NEW.journal_entry_id;
                END IF;

                SELECT COALESCE(SUM(debit), 0), COALESCE(SUM(credit), 0), COUNT(*)
                  INTO total_debit, total_credit, line_count
                  FROM journal_lines WHERE journal_entry_id = entry_id;

                IF line_count < 2 THEN
                    RAISE EXCEPTION 'Jurnal % harus memiliki minimal dua baris', entry_id
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF total_debit <> total_credit THEN
                    RAISE EXCEPTION 'Jurnal % tidak seimbang: debit % <> kredit %', entry_id, total_debit, total_credit
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                SELECT COUNT(*) INTO foreign_accounts
                  FROM journal_lines l
                  JOIN accounts a ON a.id = l.account_id
                  JOIN journal_entries e ON e.id = l.journal_entry_id
                 WHERE l.journal_entry_id = entry_id AND (a.household_id <> e.household_id OR l.household_id <> e.household_id);

                IF foreign_accounts > 0 THEN
                    RAISE EXCEPTION 'Jurnal % memuat akun milik rumah tangga lain', entry_id
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NULL;
            END;
            $$ LANGUAGE plpgsql;
        SQL);
        DB::unprepared('CREATE CONSTRAINT TRIGGER journal_entries_balanced AFTER INSERT ON journal_entries DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_journal_balanced()');
        DB::unprepared('CREATE CONSTRAINT TRIGGER journal_lines_balanced AFTER INSERT ON journal_lines DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION check_journal_balanced()');

        // 3. Transaksi posted tidak boleh diubah, kecuali menjadi voided (kolom void) atau penautan asset_id (PRD §6.3, §14.1).
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION guard_posted_transaction() RETURNS trigger AS $$
            BEGIN
                IF TG_OP = 'DELETE' THEN
                    IF OLD.status IN ('posted', 'voided') THEN
                        RAISE EXCEPTION 'Transaksi % berstatus % tidak boleh dihapus', OLD.id, OLD.status
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;
                    RETURN OLD;
                END IF;

                IF OLD.status = 'voided' THEN
                    RAISE EXCEPTION 'Transaksi % sudah di-void dan tidak dapat diubah', OLD.id
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                IF OLD.status = 'posted' THEN
                    IF NEW.status = 'voided'
                       AND (to_jsonb(NEW) - ARRAY['status', 'voided_at', 'voided_by', 'void_reason', 'reversal_journal_entry_id', 'updated_at'])
                         = (to_jsonb(OLD) - ARRAY['status', 'voided_at', 'voided_by', 'void_reason', 'reversal_journal_entry_id', 'updated_at']) THEN
                        RETURN NEW;
                    END IF;
                    IF NEW.status = 'posted'
                       AND (to_jsonb(NEW) - ARRAY['asset_id', 'updated_at']) = (to_jsonb(OLD) - ARRAY['asset_id', 'updated_at']) THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION 'Transaksi % sudah diposting dan tidak boleh diubah (gunakan void/jurnal pembalik)', OLD.id
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);
        DB::unprepared('CREATE TRIGGER transactions_guard_posted BEFORE UPDATE OR DELETE ON transactions FOR EACH ROW EXECUTE FUNCTION guard_posted_transaction()');

        // 4. Baris draf milik transaksi posted/void juga dikunci.
        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION guard_posted_transaction_lines() RETURNS trigger AS $$
            DECLARE
                parent_status text;
            BEGIN
                SELECT status INTO parent_status FROM transactions WHERE id = OLD.transaction_id;
                IF parent_status IN ('posted', 'voided') THEN
                    RAISE EXCEPTION 'Baris transaksi % tidak boleh diubah karena transaksi sudah %', OLD.transaction_id, parent_status
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;
                IF TG_OP = 'DELETE' THEN
                    RETURN OLD;
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;
        SQL);
        DB::unprepared('CREATE TRIGGER transaction_lines_guard_posted BEFORE UPDATE OR DELETE ON transaction_lines FOR EACH ROW EXECUTE FUNCTION guard_posted_transaction_lines()');

        // 5. Izin modul (PRD §2.2). Anak & eksternal sengaja tidak mendapat izin keuangan.
        PermissionSeeder::grant('finance.view', 'Melihat data keuangan rumah tangga', ['owner', 'admin', 'member']);
        PermissionSeeder::grant('finance.record', 'Mencatat dan mengubah draf transaksi', ['owner', 'admin', 'member']);
        PermissionSeeder::grant('finance.post', 'Memposting dan membatalkan (void) transaksi', ['owner', 'admin', 'member']);
        PermissionSeeder::grant('finance.approve', 'Menyetujui transaksi yang menunggu persetujuan', ['owner', 'admin']);
        PermissionSeeder::grant('finance.manage_accounts', 'Mengelola bagan akun dan lawan transaksi', ['owner', 'admin']);
        PermissionSeeder::grant('finance.import', 'Mengimpor transaksi dari XLSX/CSV', ['owner', 'admin', 'member']);
        PermissionSeeder::grant('finance.export', 'Mengekspor data dan laporan keuangan', ['owner', 'admin', 'member']);
        PermissionSeeder::grant('finance.close_period', 'Menutup dan mengunci periode akuntansi', ['owner', 'admin']);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS transaction_lines_guard_posted ON transaction_lines');
        DB::unprepared('DROP TRIGGER IF EXISTS transactions_guard_posted ON transactions');
        DB::unprepared('DROP TRIGGER IF EXISTS journal_lines_balanced ON journal_lines');
        DB::unprepared('DROP TRIGGER IF EXISTS journal_entries_balanced ON journal_entries');
        DB::unprepared('DROP TRIGGER IF EXISTS journal_lines_immutable ON journal_lines');
        DB::unprepared('DROP TRIGGER IF EXISTS journal_entries_immutable ON journal_entries');
        DB::unprepared('DROP FUNCTION IF EXISTS guard_posted_transaction_lines()');
        DB::unprepared('DROP FUNCTION IF EXISTS guard_posted_transaction()');
        DB::unprepared('DROP FUNCTION IF EXISTS check_journal_balanced()');
        DB::table('permissions')->where('key', 'like', 'finance.%')->delete();
    }
};
