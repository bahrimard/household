<?php

declare(strict_types=1);

namespace App\Modules\Family\Application;

use App\Modules\Family\Models\Person;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Identity\Events\UserRegistered;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Menghubungkan siklus hidup akun (Identity) dengan identitas person. */
final class PersonLifecycleListeners
{
    /** Akun baru → person baru + tautan. (Memisahkan identitas person dari autentikasi, PRD §15.4 poin 7.) */
    public function onUserRegistered(UserRegistered $event): void
    {
        $person = Person::query()->create([
            'full_name' => $event->name,
            'created_by_user_id' => $event->userId,
        ]);

        DB::table('person_user_links')->insert([
            'id' => (string) Str::uuid7(),
            'person_id' => $person->id,
            'user_id' => $event->userId,
            'linked_at' => now(),
        ]);
    }

    /** Akun dianonimkan → lepas tautan & hapus data pribadi person; struktur relasi dan riwayat tetap. */
    public function onUserAnonymized(UserAnonymized $event): void
    {
        $personId = DB::table('person_user_links')->where('user_id', $event->userId)->value('person_id');
        if ($personId === null) {
            return;
        }

        DB::table('person_user_links')->where('user_id', $event->userId)->delete();
        DB::table('persons')->where('id', $personId)->update([
            'full_name' => 'Anggota (akun dihapus)', 'nickname' => null, 'birth_date' => null, 'gender' => null, 'notes' => null,
            'updated_at' => now(),
        ]);
    }
}
