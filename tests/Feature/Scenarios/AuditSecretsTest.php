<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Modules\Planning\Contracts\Notifier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Legacy\Fakes\FakeNotifier;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * Lintas-cutting (6): log audit, log akses berkas, dan jejak akses darurat TIDAK memuat rahasia: kata sandi, passcode,
 * token (undangan/API), isi catatan/pesan/dokumen/wasiat, alasan permintaan darurat, koordinat, dan isi transaksi bebas.
 */
final class AuditSecretsTest extends FeatureTestCase
{
    use ScenarioHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('media_test');
        config(['filesystems.media_disk' => 'media_test']);
        $this->app->instance(Notifier::class, new FakeNotifier);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_tidak_ada_rahasia_di_log_audit_setelah_alur_sensitif_di_semua_modul(): void
    {
        Carbon::setTestNow('2026-03-01 08:00:00');
        $password = 'KataSandi-Rahasia-9981';
        $newPassword = 'KataSandiBaru-Rahasia-7742';

        // Identitas: daftar lewat HTTP, ganti kata sandi, token API.
        $this->post('/register', ['name' => 'Pengguna Rahasia', 'email' => 'rahasia@example.test', 'password' => $password, 'password_confirmation' => $password])->assertSessionHasNoErrors();
        $owner = User::query()->where('email', 'rahasia@example.test')->firstOrFail();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $this->put('/settings/account/password', ['current_password' => $password, 'password' => $newPassword, 'password_confirmation' => $newPassword])->assertSessionHasNoErrors();
        $this->forgetAuth();
        $this->postJson('/api/v1/auth/token', ['email' => 'rahasia@example.test', 'password' => $newPassword, 'device_name' => 'hp-rahasia'])->assertCreated();
        $this->postJson('/api/v1/auth/token', ['email' => 'rahasia@example.test', 'password' => 'salah-SALAH-123', 'device_name' => 'hp'])->assertStatus(422);
        $this->post('/login', ['email' => 'rahasia@example.test', 'password' => 'login-gagal-RAHASIA-55']);

        $this->actingAs($owner)->post('/households', ['name' => 'Rumah Rahasia', 'country_code' => 'ID', 'base_currency' => 'IDR', 'timezone' => 'Asia/Jakarta'])->assertRedirect();
        $h = (string) DB::table('households')->value('id');
        $household = Household::query()->findOrFail($h);
        $kakak = World::user('Kakak Darurat', 'kakak.darurat@example.test');
        World::household($kakak, ['name' => 'Rumah Kakak']);

        // Keluarga: undangan (token tidak boleh tersimpan polos), person dengan catatan.
        $this->post('/household/invitations', ['email' => 'undangan@example.test', 'role_key' => 'member'])->assertSessionHasNoErrors();
        $token = $this->invitationTokenSentTo('undangan@example.test');
        $this->post('/family/persons', ['full_name' => 'Kerabat', 'notes' => 'CATATAN-PERSON-RAHASIA'])->assertSessionHasNoErrors();

        // Keuangan: transaksi dengan catatan dan keterangan, lampiran.
        $this->post('/finance/accounts', ['code' => '1210', 'name' => 'Bank BCA', 'type' => 'asset', 'parent_id' => $this->acc($h, '1200'), 'is_cash' => '1', 'is_postable' => '1'])->assertSessionHasNoErrors();
        $bank = $this->acc($h, '1210');
        $this->post('/finance/opening-balance', ['date' => '2026-03-01', 'balances' => [$bank => '9000000']])->assertSessionHasNoErrors();
        $this->post('/finance/transactions', ['type' => 'expense', 'occurred_on' => '2026-03-02', 'description' => 'KETERANGAN-TRANSAKSI-RAHASIA', 'amount' => '777777', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h, '5100'), 'notes' => 'CATATAN-TRANSAKSI-RAHASIA', 'post' => '1'])->assertSessionHasNoErrors();
        $txId = (string) DB::table('transactions')->where('description', 'KETERANGAN-TRANSAKSI-RAHASIA')->value('id');
        $this->post('/finance/transactions/'.$txId.'/void', ['reason' => 'ALASAN-VOID-RAHASIA-DETAIL'])->assertSessionHasNoErrors();
        $this->post('/assets', ['name' => 'ASET-RAHASIA', 'category_id' => (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id'), 'acquisition_date' => '2026-03-04', 'acquisition_cost' => '3000000', 'useful_life_months' => 36, 'payment_account_id' => $bank, 'serial_number' => 'SERI-RAHASIA-123', 'notes' => 'CATATAN-ASET-RAHASIA'])->assertSessionHasNoErrors();

        // Komunikasi: pesan, catatan dengan passcode (buat, buka, bagikan).
        $conversation = (string) DB::table('conversations')->where('household_id', $h)->value('id');
        $this->postJson('/chat/'.$conversation.'/messages', ['body' => 'ISI-PESAN-RAHASIA'])->assertCreated();
        $this->post('/notes', ['title' => 'JUDUL-CATATAN-RAHASIA', 'body' => 'ISI-CATATAN-RAHASIA', 'passcode' => 'PASSCODE-RAHASIA-0451', 'personal' => '1'])->assertSessionHasNoErrors();
        $noteId = (string) DB::table('private_notes')->value('id');
        $this->post('/notes/'.$noteId.'/unlock', ['passcode' => 'PASSCODE-RAHASIA-0451']);
        $this->post('/notes/'.$noteId.'/unlock', ['passcode' => 'PASSCODE-SALAH-RAHASIA']);

        // Legacy: dokumen, wasiat, kontak, permintaan darurat dengan alasan, persetujuan otomatis.
        $this->post('/documents', ['title' => 'JUDUL-DOKUMEN-RAHASIA', 'category' => 'legal', 'personal' => '1', 'legacy_shareable' => '1', 'change_note' => 'CATATAN-VERSI-RAHASIA', 'file' => UploadedFile::fake()->createWithContent('nama-berkas-rahasia.pdf', "%PDF-1.4\n% ISI-BERKAS-RAHASIA\n%%EOF\n")])->assertSessionHasNoErrors();
        $this->post('/will', ['title' => 'JUDUL-WASIAT-RAHASIA', 'content' => 'ISI-WASIAT-RAHASIA', 'personal' => '1', 'legacy_shareable' => '1', 'beneficiaries' => [['name' => 'PENERIMA-RAHASIA', 'share_percent' => '100']]])->assertSessionHasNoErrors();
        $willId = (string) DB::table('wills')->value('id');
        $this->post('/will/'.$willId.'/activate')->assertSessionHasNoErrors();
        $this->post('/legacy/contacts', ['email' => 'kakak.darurat@example.test', 'role' => 'emergency', 'activation_policy' => 'auto_after_wait', 'waiting_period_days' => 1, 'access_days' => 5, 'scope' => 'all'])->assertSessionHasNoErrors();
        $contactId = (string) DB::table('legacy_contacts')->value('id');
        $this->forgetAuth();
        $this->actingAs($kakak)->post('/legacy/requests', ['contact_id' => $contactId, 'reason' => 'ALASAN-DARURAT-RAHASIA-PANJANG'])->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-03-03 09:00:00');
        Artisan::call('legacy:process-emergency-requests');
        $docId = (string) DB::table('documents')->value('id');
        $this->get('/documents/'.$docId)->assertOk();
        $this->get('/will/'.$willId)->assertOk();
        $versionId = (string) DB::table('document_versions')->value('id');
        $this->get('/documents/'.$docId.'/versions/'.$versionId.'/download')->assertOk();

        // Lokasi: koordinat dan pesan SOS.
        $this->forgetAuth();
        $this->actingAs($owner)->post('/location/share', ['precision' => 'exact', 'duration' => '240', 'save_history' => '1'])->assertSessionHasNoErrors();
        $this->postJson('/location/ping', ['records' => [['latitude' => -6.987654, 'longitude' => 107.123456, 'accuracy' => 5, 'recorded_at' => now()->toIso8601String()]]])->assertOk();
        $this->post('/location/sos', ['latitude' => -6.987654, 'longitude' => 107.123456, 'message' => 'PESAN-SOS-RAHASIA'])->assertSessionHasNoErrors();

        // Media: unggah dengan nama berkas dan keterangan.
        $jpeg = (function () {
            $im = imagecreatetruecolor(20, 20);
            ob_start();
            imagejpeg($im);

            return (string) ob_get_clean();
        })();
        $this->postJson('/gallery', ['file' => UploadedFile::fake()->createWithContent('NAMA-FOTO-RAHASIA.jpg', $jpeg)])->assertOk();
        $mediaId = (string) DB::table('media_assets')->value('id');
        $this->put('/gallery/'.$mediaId, ['caption' => 'KETERANGAN-FOTO-RAHASIA', 'classification' => 'private'])->assertSessionHasNoErrors();
        $this->get('/gallery/'.$mediaId.'/file')->assertOk();
        $this->post('/activities', ['title' => 'JUDUL-AKTIVITAS-RAHASIA', 'kind' => 'event', 'description' => 'DESKRIPSI-AKTIVITAS-RAHASIA', 'starts_on' => '2026-03-10', 'status' => 'planned'])->assertSessionHasNoErrors();
        $this->post('/calendar/events', ['kind' => 'event', 'title' => 'JUDUL-ACARA-RAHASIA', 'description' => 'DESKRIPSI-ACARA-RAHASIA', 'location' => 'LOKASI-ACARA-RAHASIA', 'starts_at' => '2026-12-01T10:00', 'ends_at' => '2026-12-01T11:00', 'timezone' => 'Asia/Jakarta'])->assertSessionHasNoErrors();

        // Pindai seluruh log audit dan jejak: tidak boleh memuat rahasia.
        $dump = json_encode([
            DB::table('audit_logs')->get()->all(), DB::table('file_access_logs')->get()->all(),
            DB::table('emergency_access_events')->get()->all(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->assertGreaterThan(30, DB::table('audit_logs')->count(), 'alur harus menghasilkan banyak catatan audit');
        $forbidden = [
            $password, $newPassword, 'KataSandi', 'salah-SALAH', 'login-gagal', 'PASSCODE-RAHASIA', 'PASSCODE-SALAH', $token,
            'ISI-PESAN-RAHASIA', 'JUDUL-CATATAN-RAHASIA', 'ISI-CATATAN-RAHASIA', 'JUDUL-DOKUMEN-RAHASIA', 'nama-berkas-rahasia', 'ISI-BERKAS-RAHASIA', 'CATATAN-VERSI-RAHASIA',
            'JUDUL-WASIAT-RAHASIA', 'ISI-WASIAT-RAHASIA', 'PENERIMA-RAHASIA', 'ALASAN-DARURAT-RAHASIA', 'PESAN-SOS-RAHASIA', '-6.987654', '107.123456', '6.987654',
            'KETERANGAN-TRANSAKSI-RAHASIA', 'CATATAN-TRANSAKSI-RAHASIA', 'ALASAN-VOID-RAHASIA', 'SERI-RAHASIA-123', 'CATATAN-ASET-RAHASIA', 'CATATAN-PERSON-RAHASIA',
            'NAMA-FOTO-RAHASIA', 'KETERANGAN-FOTO-RAHASIA', 'JUDUL-AKTIVITAS-RAHASIA', 'DESKRIPSI-AKTIVITAS-RAHASIA', 'JUDUL-ACARA-RAHASIA', 'DESKRIPSI-ACARA-RAHASIA', 'LOKASI-ACARA-RAHASIA',
            'undangan@example.test', 'rahasia@example.test', 'kakak.darurat@example.test', 'Pengguna Rahasia', 'Kakak Darurat',
        ];
        $leaks = [];
        foreach ($forbidden as $needle) {
            if (str_contains($dump, $needle)) {
                $leaks[] = $needle;
            }
        }
        $this->assertSame([], $leaks, 'Rahasia/isi pribadi bocor ke log audit: '.implode(', ', $leaks));

        // Tetapi aksi pentingnya benar-benar tercatat (log tidak kosong secara palsu).
        $actions = DB::table('audit_logs')->pluck('action')->all();
        foreach (['auth.password_changed', 'invitation.sent', 'legacy.emergency_requested', 'legacy.emergency_auto_approved', 'finance.transaction.voided', 'assets.asset.acquired'] as $expected) {
            $this->assertContains($expected, $actions, "audit {$expected} tidak tercatat");
        }
        $this->assertNotNull($household);
    }
}
