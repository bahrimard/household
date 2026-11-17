<?php

use App\Modules\Access\Contracts\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Izin modul Reference. Data acuan publik dan tidak sensitif, tetapi tetap deny-by-default:
 * hanya akun aktif (tanpa konteks resource) dan peran yang diberi izin yang boleh membaca.
 * Tidak ada izin tulis: dataset resmi hanya berubah lewat perintah operasi (reference:sync, reference:import-regions).
 * Rentang 0005xx dipilih setelah Access (0002xx) menyiapkan tabel peran dan izin.
 */
return new class extends Migration
{
    public function up(): void
    {
        PermissionSeeder::grant('reference.view', 'Membaca data acuan (wilayah, negara, mata uang, zona waktu, bahasa, daftar nilai)', PermissionSeeder::ROLES);
    }

    public function down(): void
    {
        $id = DB::table('permissions')->where('key', 'reference.view')->value('id');
        if ($id !== null) {
            DB::table('role_permissions')->where('permission_id', $id)->delete();
            DB::table('permissions')->where('id', $id)->delete();
        }
    }
};
