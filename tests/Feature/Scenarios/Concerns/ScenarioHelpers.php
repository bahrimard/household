<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios\Concerns;

use App\Modules\Family\Mail\HouseholdInvitationMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/** Pembantu skenario end-to-end lintas modul. */
trait ScenarioHelpers
{
    protected function acc(string $householdId, string $code): string
    {
        return (string) DB::table('accounts')->where('household_id', $householdId)->where('code', $code)->value('id');
    }

    /** Saldo (debit − kredit) sebuah akun langsung dari jurnal. */
    protected function net(string $accountId): string
    {
        return bcadd((string) DB::table('journal_lines')->where('account_id', $accountId)->selectRaw('COALESCE(SUM(debit),0) - COALESCE(SUM(credit),0) as n')->value('n'), '0', 4);
    }

    /** Token undangan dari email terkirim (Mail::fake() harus aktif). */
    protected function invitationTokenSentTo(string $email): string
    {
        $sent = Mail::sent(HouseholdInvitationMail::class, fn ($m) => $m->hasTo($email));
        $this->assertGreaterThan(0, $sent->count(), "tidak ada email undangan ke {$email}");
        $url = $sent->last()->acceptUrl;

        return basename(parse_url($url, PHP_URL_PATH));
    }

    protected function spouseTypeId(): string
    {
        return (string) DB::table('relationship_types')->whereNull('household_id')->where('key', 'spouse')->value('id');
    }

    protected function forgetAuth(): void
    {
        app('auth')->forgetGuards();
    }
}
