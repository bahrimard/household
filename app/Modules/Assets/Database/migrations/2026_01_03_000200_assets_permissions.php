<?php

use App\Modules\Access\Contracts\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Izin modul Aset (PRD §2.2). Anak hanya melihat; eksternal tidak mendapat izin aset.
        PermissionSeeder::grant('assets.view', 'Melihat daftar dan detail aset rumah tangga', ['owner', 'admin', 'member', 'child']);
        PermissionSeeder::grant('assets.manage', 'Menambah dan mengubah aset, pemilik, pemeliharaan, dan kategori', ['owner', 'admin', 'member']);
        PermissionSeeder::grant('assets.dispose', 'Menjual atau melepas aset (membentuk jurnal pelepasan)', ['owner', 'admin']);
        PermissionSeeder::grant('assets.valuate', 'Mencatat valuasi nilai aset', ['owner', 'admin', 'member']);
    }

    public function down(): void
    {
        DB::table('permissions')->where('key', 'like', 'assets.%')->delete();
    }
};
