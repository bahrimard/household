<?php

declare(strict_types=1);

namespace App\Modules\Access\Contracts;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Dipakai migrasi modul untuk mendaftarkan izinnya dan memberikannya ke peran bawaan.
 * Aman dipanggil berulang (idempotent).
 */
final class PermissionSeeder
{
    public const ROLES = ['owner', 'admin', 'member', 'child', 'external'];

    /**
     * @param  list<string>  $roleKeys  peran bawaan yang menerima izin ini
     */
    public static function grant(string $permissionKey, string $description, array $roleKeys): void
    {
        $permissionId = DB::table('permissions')->where('key', $permissionKey)->value('id');
        if ($permissionId === null) {
            $permissionId = (string) Str::uuid7();
            DB::table('permissions')->insert(['id' => $permissionId, 'key' => $permissionKey, 'description' => $description]);
        }

        foreach ($roleKeys as $roleKey) {
            $roleId = DB::table('roles')->where('key', $roleKey)->value('id');
            if ($roleId === null) {
                continue;
            }
            DB::table('role_permissions')->insertOrIgnore(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }
}
