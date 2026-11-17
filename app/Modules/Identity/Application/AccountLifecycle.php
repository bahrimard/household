<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Models\UserProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Ekspor data dan penghapusan akun (PRD §16.3). Penghapusan = anonimisasi setelah masa tenggang:
 * data keuangan/riwayat tetap utuh demi integritas pembukuan, tetapi identitas pribadi dihapus.
 */
final class AccountLifecycle
{
    public const GRACE_DAYS = 30;

    public function __construct(private readonly Auditor $auditor) {}

    /** @return array<string, mixed> */
    public function export(User $user): array
    {
        $data = [
            'exported_at' => now()->toIso8601String(),
            'account' => [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'locale' => $user->locale,
                'timezone' => $user->timezone, 'phone' => $user->phone, 'created_at' => $user->created_at?->toIso8601String(),
            ],
            'profile' => UserProfile::query()->find($user->id)?->toArray(),
            'devices' => $user->devices()->get(['id', 'name', 'platform', 'last_seen_at', 'revoked_at'])->toArray(),
        ];

        /** @var iterable<PersonalDataExporter> $exporters */
        $exporters = app()->tagged(PersonalDataExporter::TAG);
        foreach ($exporters as $exporter) {
            $data[$exporter->key()] = $exporter->export($user->id);
        }

        $this->auditor->record('account.exported', null, 'user', $user->id, [], $user->id);

        return $data;
    }

    public function requestDeletion(User $user, string $password): void
    {
        if ($user->password === null || ! Hash::check($password, $user->password)) {
            throw ValidationException::withMessages(['password' => 'Kata sandi salah.']);
        }

        $user->forceFill([
            'deletion_requested_at' => now(),
            'deletion_scheduled_at' => now()->addDays(self::GRACE_DAYS),
        ])->save();
        $this->auditor->record('account.deletion_requested', null, 'user', $user->id, ['scheduled_at' => $user->deletion_scheduled_at?->toIso8601String()], $user->id);
    }

    public function cancelDeletion(User $user): void
    {
        $user->forceFill(['deletion_requested_at' => null, 'deletion_scheduled_at' => null])->save();
        $this->auditor->record('account.deletion_cancelled', null, 'user', $user->id, [], $user->id);
    }

    /** @return int jumlah akun yang dianonimkan */
    public function purgeDue(): int
    {
        $count = 0;
        User::query()
            ->where('status', 'active')
            ->whereNotNull('deletion_scheduled_at')
            ->where('deletion_scheduled_at', '<=', now())
            ->each(function (User $user) use (&$count) {
                $this->anonymize($user);
                $count++;
            });

        return $count;
    }

    public function anonymize(User $user): void
    {
        $formerEmail = $user->email;

        DB::transaction(function () use ($user, $formerEmail) {
            $user->tokens()->delete();
            $user->devices()->delete();
            DB::table('oauth_identities')->where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->where('email', $formerEmail)->delete();
            UserProfile::query()->whereKey($user->id)->update([
                'display_name' => null, 'avatar_path' => null, 'birth_date' => null, 'gender' => null, 'privacy' => null,
            ]);
            $user->forceFill([
                'name' => 'Pengguna Dihapus',
                'email' => 'deleted-'.$user->id.'@deleted.invalid',
                'password' => null,
                'phone' => null, 'phone_verified_at' => null,
                'two_factor_secret' => null, 'two_factor_confirmed_at' => null, 'two_factor_recovery_codes' => null,
                'remember_token' => Str::random(60),
                'status' => 'deleted',
            ])->save();

            $this->auditor->record('account.anonymized', null, 'user', $user->id, [], $user->id);
            event(new UserAnonymized($user->id, $formerEmail));
        });
    }
}
