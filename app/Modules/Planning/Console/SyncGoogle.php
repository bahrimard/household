<?php

declare(strict_types=1);

namespace App\Modules\Planning\Console;

use App\Modules\Planning\Application\GoogleCalendarSync;
use App\Modules\Planning\Models\PlanningUserSetting;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

/** Sinkron Google Calendar untuk pengguna yang mengaktifkannya (atau satu pengguna lewat --user). */
final class SyncGoogle extends Command
{
    protected $signature = 'planning:sync-google {--user= : id pengguna tertentu} {--household= : id rumah tangga tujuan (dengan --user)} {--days=60 : rentang hari ke depan}';

    protected $description = 'Tarik acara Google Calendar ke kalender pribadi pengguna yang mengaktifkan sinkron.';

    public function handle(GoogleCalendarSync $sync): int
    {
        if (! $sync->available()) {
            $this->warn('Integrasi Google Calendar belum aktif; tidak ada yang disinkronkan.');

            return self::SUCCESS;
        }

        $settings = PlanningUserSetting::query()->whereNotNull('google_household_id')->get();
        if ($this->option('user')) {
            $userId = (string) $this->option('user');
            $settings = collect([PlanningUserSetting::query()->find($userId) ?? new PlanningUserSetting(['user_id' => $userId])]);
        }

        $from = CarbonImmutable::now('UTC')->subDays(7);
        $to = CarbonImmutable::now('UTC')->addDays(max(1, (int) $this->option('days')));
        $ok = 0;
        $failed = 0;

        foreach ($settings as $setting) {
            $household = $this->option('household') ?: $setting->google_household_id;
            if ($household === null) {
                continue;
            }
            try {
                $result = $sync->pull($setting->user_id, (string) $household, $from, $to);
                if ($setting->exists) {
                    $setting->update(['google_last_synced_at' => now()]);
                }
                $this->line("{$setting->user_id}: +{$result['imported']} ~{$result['updated']}");
                $ok++;
            } catch (DomainRuleViolation $e) {
                $this->warn("{$setting->user_id}: {$e->getMessage()}");
                $failed++;
            }
        }

        $this->info("Selesai. Berhasil: {$ok}, gagal: {$failed}");

        return self::SUCCESS;
    }
}
