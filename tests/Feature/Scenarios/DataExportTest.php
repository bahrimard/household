<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use App\Modules\Planning\Contracts\Notifier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Legacy\Fakes\FakeNotifier;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * Lintas-cutting (2): ekspor data pengguna (/settings/account/export) memuat bagian dari semua modul pemilik data
 * pribadi, berisi data MILIK pengguna, dan tidak membocorkan rahasia orang lain maupun rahasia sistem.
 */
final class DataExportTest extends FeatureTestCase
{
    use ScenarioHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('media_test');
        config(['filesystems.media_disk' => 'media_test']);
        $this->app->instance(Notifier::class, new FakeNotifier);
    }

    public function test_ekspor_memuat_semua_modul_dan_hanya_data_pengguna(): void
    {
        $budi = World::user('Budi Pemilik Ekspor');
        $household = World::household($budi);
        $h = $household->id;
        $siti = World::member($household, $budi, 'admin', 'Siti Pengekspor');
        $sitiPerson = World::personId($siti);
        $budiPerson = World::personId($budi);

        // Rahasia Budi (tidak boleh muncul di ekspor Siti).
        $this->actingAs($budi);
        $this->post('/notes', ['title' => 'Judul Rahasia Budi', 'body' => 'ISI-RAHASIA-BUDI-NOTE', 'personal' => '1'])->assertSessionHasNoErrors();
        $conversation = (string) DB::table('conversations')->where('household_id', $h)->value('id');
        $this->postJson('/chat/'.$conversation.'/messages', ['body' => 'PESAN-RAHASIA-BUDI'])->assertCreated();
        $this->post('/documents', ['title' => 'Dokumen Rahasia Budi', 'category' => 'legal', 'personal' => '1', 'file' => UploadedFile::fake()->createWithContent('rahasia-budi.pdf', "%PDF-1.4\n% ISI-DOKUMEN-BUDI\n%%EOF\n")])->assertSessionHasNoErrors();
        $this->post('/will', ['title' => 'Wasiat Rahasia Budi', 'content' => 'ISI-WASIAT-BUDI', 'personal' => '1'])->assertSessionHasNoErrors();
        $this->post('/location/consents', ['viewer_user_id' => $siti->id, 'scopes' => ['live'], 'duration' => '7', 'consent' => '1'])->assertSessionHasNoErrors();
        $this->post('/location/share', ['precision' => 'exact', 'duration' => '240'])->assertSessionHasNoErrors();
        $this->postJson('/location/ping', ['records' => [['latitude' => -7.7777, 'longitude' => 110.4444, 'accuracy' => 5, 'recorded_at' => now()->toIso8601String()]]])->assertOk();
        $this->post('/calendar/calendars', ['name' => 'Kalender Pribadi Budi', 'color' => '#112233', 'scope' => 'personal', 'visibility' => 'private'])->assertSessionHasNoErrors();
        $this->post('/finance/accounts', ['code' => '1210', 'name' => 'Bank Budi', 'type' => 'asset', 'parent_id' => $this->acc($h, '1200'), 'is_cash' => '1', 'is_postable' => '1']);
        $bank = $this->acc($h, '1210');
        $this->post('/finance/opening-balance', ['date' => '2026-03-01', 'balances' => [$bank => '9000000']]);
        $this->post('/finance/transactions', ['type' => 'expense', 'occurred_on' => '2026-03-02', 'description' => 'Belanja Budi', 'amount' => '1000', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h, '5100'), 'notes' => 'CATATAN-TRANSAKSI-BUDI', 'post' => '1'])->assertSessionHasNoErrors();
        $this->post('/assets', [
            'name' => 'Aset Pribadi Budi', 'category_id' => (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id'),
            'acquisition_date' => '2026-03-04', 'acquisition_cost' => '3000000', 'useful_life_months' => 36, 'payment_account_id' => $bank, 'serial_number' => 'SERI-BUDI-RAHASIA',
            'classification' => 'private', 'owner_percent' => [$budiPerson => '100'],
        ])->assertSessionHasNoErrors();

        // Data Siti sendiri di tiap modul.
        $this->forgetAuth();
        $this->actingAs($siti);
        $this->post('/notes', ['title' => 'Judul Milik Siti', 'body' => 'ISI-CATATAN-SITI', 'personal' => '1'])->assertSessionHasNoErrors();
        $this->postJson('/chat/'.$conversation.'/messages', ['body' => 'PESAN-SITI'])->assertCreated();
        $this->post('/calendar/calendars', ['name' => 'Kalender Siti', 'color' => '#445566', 'scope' => 'personal', 'visibility' => 'private'])->assertSessionHasNoErrors();
        $this->post('/calendar/events', ['kind' => 'event', 'title' => 'Acara Siti', 'starts_at' => '2026-12-01T10:00', 'ends_at' => '2026-12-01T11:00', 'timezone' => 'Asia/Jakarta'])->assertSessionHasNoErrors();
        $this->post('/location/consents', ['viewer_user_id' => $budi->id, 'scopes' => ['live'], 'duration' => '7', 'consent' => '1'])->assertSessionHasNoErrors();
        $this->post('/location/share', ['precision' => 'exact', 'duration' => '240'])->assertSessionHasNoErrors();
        $this->postJson('/location/ping', ['records' => [['latitude' => -6.1111, 'longitude' => 106.2222, 'accuracy' => 5, 'recorded_at' => now()->toIso8601String()]]])->assertOk();
        $this->post('/finance/transactions', ['type' => 'expense', 'occurred_on' => '2026-03-03', 'description' => 'Belanja Siti', 'amount' => '2000', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h, '5100'), 'notes' => 'CATATAN-TRANSAKSI-SITI', 'post' => '1'])->assertSessionHasNoErrors();
        $this->post('/assets', [
            'name' => 'Aset Milik Siti', 'category_id' => (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id'),
            'acquisition_date' => '2026-03-05', 'acquisition_cost' => '1000000', 'useful_life_months' => 12, 'payment_account_id' => $bank, 'serial_number' => 'SERI-SITI',
            'owner_percent' => [$sitiPerson => '100'],
        ])->assertSessionHasNoErrors();
        $jpeg = (function () {
            $im = imagecreatetruecolor(20, 20);
            ob_start();
            imagejpeg($im);

            return (string) ob_get_clean();
        })();
        $this->postJson('/gallery', ['file' => UploadedFile::fake()->createWithContent('foto-siti.jpg', $jpeg)])->assertOk();
        $this->post('/activities', ['title' => 'Aktivitas Siti', 'kind' => 'event', 'starts_on' => '2026-03-10', 'status' => 'planned'])->assertSessionHasNoErrors();
        $this->post('/documents', ['title' => 'Dokumen Siti', 'category' => 'identity', 'personal' => '1', 'file' => UploadedFile::fake()->createWithContent('ktp-siti.pdf', "%PDF-1.4\n% ISI-DOKUMEN-SITI\n%%EOF\n")])->assertSessionHasNoErrors();
        $this->post('/legacy/contacts', ['email' => $budi->email, 'role' => 'emergency', 'activation_policy' => 'manual_approval', 'waiting_period_days' => 3, 'access_days' => 7, 'scope' => 'all'])->assertSessionHasNoErrors();
        $this->post('/reports/saved', ['name' => 'Laporan Siti', 'report_key' => 'finance.balance-sheet', 'parameters' => '', 'visibility' => 'personal'])->assertSessionHasNoErrors();

        // Ekspor.
        $response = $this->get('/settings/account/export')->assertOk();
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $json = $response->getContent();
        $data = json_decode((string) $json, true, flags: JSON_THROW_ON_ERROR);

        foreach (['account', 'profile', 'devices', 'family', 'communication', 'planning', 'media', 'assets', 'accounting', 'legacy', 'location', 'reporting'] as $section) {
            $this->assertArrayHasKey($section, $data, "bagian {$section} tidak ada di ekspor");
        }
        $this->assertSame($siti->email, $data['account']['email']);
        $this->assertSame($sitiPerson, $data['family']['person']['id']);
        $this->assertContains('ISI-CATATAN-SITI', array_column($data['communication']['notes'], 'body'));
        $this->assertContains('PESAN-SITI', array_column($data['communication']['messages'], 'body'));
        $this->assertContains('Acara Siti', array_column($data['planning']['events_created'], 'title'));
        $this->assertContains('Kalender Siti', array_column($data['planning']['calendars'], 'name'));
        $this->assertContains('foto-siti.jpg', array_column($data['media']['media_assets'], 'original_name'));
        $this->assertContains('Aktivitas Siti', array_column($data['media']['activities_created'], 'title'));
        $this->assertContains('Aset Milik Siti', array_column($data['assets']['owned_assets'], 'name'));
        $this->assertContains('Belanja Siti', array_column($data['accounting']['transactions_created'], 'description'));
        $this->assertContains('Dokumen Siti', array_column($data['legacy']['documents'], 'title'));
        $this->assertCount(1, $data['location']['records']);
        $this->assertEquals(-6.1111, $data['location']['records'][0]['latitude']);
        $this->assertContains('Laporan Siti', array_column($data['reporting']['saved_reports'], 'name'));

        // Tidak ada rahasia orang lain dan tidak ada rahasia sistem.
        foreach (['ISI-RAHASIA-BUDI-NOTE', 'Judul Rahasia Budi', 'PESAN-RAHASIA-BUDI', 'Dokumen Rahasia Budi', 'ISI-DOKUMEN-BUDI', 'Wasiat Rahasia Budi', 'ISI-WASIAT-BUDI',
            '-7.7777', '110.4444', 'Kalender Pribadi Budi', 'CATATAN-TRANSAKSI-BUDI', 'SERI-BUDI-RAHASIA', 'Aset Pribadi Budi', 'ISI-DOKUMEN-SITI',
            $budi->email, $budi->password, 'password', 'two_factor_secret', 'remember_token', 'token_hash', 'access_token', 'refresh_token'] as $secret) {
            $this->assertStringNotContainsString((string) $secret, (string) $json, "ekspor memuat {$secret}");
        }

        // Ekspor tercatat di audit tanpa memuat isinya, dan tamu tidak dapat mengekspor.
        $this->assertDatabaseHas('audit_logs', ['action' => 'account.exported']);
        $this->assertStringNotContainsString('ISI-CATATAN-SITI', json_encode(DB::table('audit_logs')->get()->all(), JSON_THROW_ON_ERROR));
        $this->forgetAuth();
        $this->get('/settings/account/export')->assertRedirect('/login');
    }
}
