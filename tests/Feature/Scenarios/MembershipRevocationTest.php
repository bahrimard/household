<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Planning\Contracts\Notifier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\Legacy\Fakes\FakeNotifier;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * Lintas-cutting (3): pencabutan keanggotaan memutus akses ke SEMUA modul sekaligus (keuangan, aset, kalender, media,
 * obrolan, aktivitas, lokasi, dokumen) pada request berikutnya, lewat web maupun API, termasuk bila sesi/token lama masih
 * menunjuk rumah tangga itu dan bila pengguna punya rumah tangga lain.
 */
final class MembershipRevocationTest extends FeatureTestCase
{
    use ScenarioHelpers;

    private User $owner;

    private User $rina;

    private Household $household;

    private string $tx;

    private string $asset;

    private string $event;

    private string $media;

    private string $conversation;

    private string $activity;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('media_test');
        config(['filesystems.media_disk' => 'media_test']);
        $this->app->instance(Notifier::class, new FakeNotifier);

        $this->owner = World::user('Pemilik Rumah Rina');
        $this->household = World::household($this->owner, ['name' => 'Rumah Bersama']);
        $this->rina = World::member($this->household, $this->owner, 'member', 'Rina Anggota');
        $h = $this->household->id;

        $this->actingAs($this->owner);
        $this->post('/finance/accounts', ['code' => '1210', 'name' => 'Bank BCA', 'type' => 'asset', 'parent_id' => $this->acc($h, '1200'), 'is_cash' => '1', 'is_postable' => '1'])->assertSessionHasNoErrors();
        $bank = $this->acc($h, '1210');
        $this->post('/finance/opening-balance', ['date' => '2026-03-01', 'balances' => [$bank => '9000000']])->assertSessionHasNoErrors();
        $this->post('/finance/transactions', ['type' => 'expense', 'occurred_on' => '2026-03-02', 'description' => 'TRX-RAHASIA-KELUARGA', 'amount' => '1000', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h, '5100'), 'post' => '1'])->assertSessionHasNoErrors();
        $this->tx = (string) DB::table('transactions')->where('description', 'TRX-RAHASIA-KELUARGA')->value('id');
        $this->post('/assets', [
            'name' => 'ASET-RAHASIA-KELUARGA', 'category_id' => (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id'),
            'acquisition_date' => '2026-03-04', 'acquisition_cost' => '3000000', 'useful_life_months' => 36, 'payment_account_id' => $bank,
        ])->assertSessionHasNoErrors();
        $this->asset = (string) DB::table('assets')->where('name', 'ASET-RAHASIA-KELUARGA')->value('id');
        $this->post('/calendar/events', ['kind' => 'event', 'title' => 'ACARA-RAHASIA-KELUARGA', 'starts_at' => '2026-12-01T10:00', 'ends_at' => '2026-12-01T11:00', 'timezone' => 'Asia/Jakarta'])->assertSessionHasNoErrors();
        $this->event = (string) DB::table('events')->where('title', 'ACARA-RAHASIA-KELUARGA')->value('id');
        $jpeg = (function () {
            $im = imagecreatetruecolor(20, 20);
            ob_start();
            imagejpeg($im);

            return (string) ob_get_clean();
        })();
        $this->postJson('/gallery', ['file' => UploadedFile::fake()->createWithContent('MEDIA-RAHASIA-KELUARGA.jpg', $jpeg)])->assertOk();
        $this->media = (string) MediaAsset::query()->where('household_id', $h)->value('id');
        $this->conversation = (string) DB::table('conversations')->where('household_id', $h)->value('id');
        $this->postJson('/chat/'.$this->conversation.'/messages', ['body' => 'PESAN-RAHASIA-KELUARGA'])->assertCreated();
        $this->post('/activities', ['title' => 'AKTIVITAS-RAHASIA-KELUARGA', 'kind' => 'event', 'starts_on' => '2026-03-10', 'status' => 'planned'])->assertSessionHasNoErrors();
        $this->activity = (string) DB::table('activity_records')->where('title', 'AKTIVITAS-RAHASIA-KELUARGA')->value('id');
        $this->post('/documents', ['title' => 'DOKUMEN-RAHASIA-KELUARGA', 'category' => 'legal', 'classification' => 'shared', 'file' => UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n% x\n%%EOF\n")])->assertSessionHasNoErrors();
        // Pemilik membagikan lokasi kepada Rina dan sebaliknya.
        $this->post('/location/consents', ['viewer_user_id' => $this->rina->id, 'scopes' => ['live'], 'duration' => '7', 'consent' => '1'])->assertSessionHasNoErrors();
        $this->post('/location/share', ['precision' => 'exact', 'duration' => '240'])->assertSessionHasNoErrors();
        $this->postJson('/location/ping', ['records' => [['latitude' => -6.1234, 'longitude' => 106.5678, 'accuracy' => 5, 'recorded_at' => now()->toIso8601String()]]])->assertOk();
        $this->forgetAuth();
    }

    /** @return list<string> */
    private function webUrls(): array
    {
        return [
            '/finance', '/finance/transactions', '/finance/transactions/'.$this->tx, '/finance/reports/balance-sheet', '/finance/accounts',
            '/assets', '/assets/'.$this->asset, '/calendar?view=list&date=2026-12-01', '/calendar/events/'.$this->event,
            '/gallery', '/gallery/'.$this->media, '/gallery/'.$this->media.'/file', '/gallery/'.$this->media.'/download', '/gallery/'.$this->media.'/thumb',
            '/chat', '/chat/'.$this->conversation, '/chat/'.$this->conversation.'/messages', '/activities', '/activities/'.$this->activity, '/activities/'.$this->activity.'/report',
            '/documents', '/location', '/location/family-data', '/household', '/family', '/search?q=RAHASIA', '/reports',
        ];
    }

    private function assertCutOff(User $user, string $label): void
    {
        $secrets = ['TRX-RAHASIA', 'ASET-RAHASIA', 'ACARA-RAHASIA', 'MEDIA-RAHASIA', 'PESAN-RAHASIA', 'AKTIVITAS-RAHASIA', 'DOKUMEN-RAHASIA', 'Rumah Bersama', '-6.1234', 'Pemilik Rumah Rina'];
        $leaks = [];
        foreach ($this->webUrls() as $url) {
            $this->forgetAuth();
            $response = $this->actingAs($user)->withSession(['household_id' => $this->household->id])->get($url);
            $this->assertLessThan(500, $response->getStatusCode(), "{$label}: GET {$url} error server");
            $body = $response instanceof TestResponse && $response->baseResponse instanceof StreamedResponse ? '' : (string) $response->getContent();
            foreach ($secrets as $secret) {
                if (str_contains($body, $secret)) {
                    $leaks[] = "{$label}: GET {$url} [{$response->getStatusCode()}] membocorkan {$secret}";
                }
            }
            if ($response->getStatusCode() === 200 && str_starts_with($url, '/gallery/') && ! str_ends_with($url, $this->media)) {
                $leaks[] = "{$label}: GET {$url} masih melayani berkas";
            }
        }
        $this->assertSame([], $leaks, implode("\n", $leaks));
    }

    public function test_pengguna_tanpa_rumah_tangga_lain_langsung_terputus_dari_semua_modul(): void
    {
        // Sebelum dikeluarkan: akses normal (kontrol).
        $this->forgetAuth();
        $this->actingAs($this->rina)->withSession(['household_id' => $this->household->id])->get('/finance/transactions/'.$this->tx)->assertOk()->assertSee('TRX-RAHASIA-KELUARGA');
        $this->get('/assets/'.$this->asset)->assertOk();
        $this->get('/calendar/events/'.$this->event)->assertOk();
        $this->get('/gallery/'.$this->media.'/file')->assertOk();
        $this->get('/chat/'.$this->conversation.'/messages')->assertOk()->assertSee('PESAN-RAHASIA-KELUARGA');
        $this->get('/location/family-data')->assertOk()->assertJsonCount(1, 'data');
        $apiToken = $this->rina->createToken('hp')->plainTextToken;
        $this->withHeaders(['Authorization' => 'Bearer '.$apiToken, 'X-Household-Id' => $this->household->id])->getJson('/api/v1/finance/transactions')->assertOk();

        // Pemilik mengeluarkan Rina.
        $memberId = (string) DB::table('household_members')->where('household_id', $this->household->id)->where('person_id', World::personId($this->rina))->value('id');
        $this->forgetAuth();
        $this->actingAs($this->owner)->withSession(['household_id' => $this->household->id])->delete('/household/members/'.$memberId)->assertSessionHasNoErrors();

        // Request berikutnya (sesi lama masih menunjuk rumah tangga itu): semua modul tertutup.
        $this->assertCutOff($this->rina, 'web');

        // Penulisan juga ditolak.
        $this->forgetAuth();
        $this->actingAs($this->rina)->withSession(['household_id' => $this->household->id]);
        $this->post('/finance/transactions', ['type' => 'expense', 'occurred_on' => '2026-03-05', 'description' => 'Penyusup', 'amount' => '1', 'from_account_id' => $this->acc($this->household->id, '1210'), 'category_account_id' => $this->acc($this->household->id, '5100'), 'post' => '1']);
        $this->postJson('/chat/'.$this->conversation.'/messages', ['body' => 'Pesan penyusup']);
        $this->post('/calendar/events', ['kind' => 'event', 'title' => 'Acara penyusup', 'starts_at' => '2026-12-01T10:00', 'timezone' => 'Asia/Jakarta']);
        $this->postJson('/gallery', ['file' => UploadedFile::fake()->createWithContent('penyusup.jpg', (function () {
            $im = imagecreatetruecolor(5, 5);
            ob_start();
            imagejpeg($im);

            return (string) ob_get_clean();
        })())]);
        $this->post('/location/share', ['precision' => 'exact', 'duration' => '240']);
        $this->assertSame(0, DB::table('transactions')->where('description', 'Penyusup')->count());
        $this->assertSame(0, DB::table('messages')->where('conversation_id', $this->conversation)->where('sender_user_id', $this->rina->id)->count());
        $this->assertSame(0, DB::table('events')->where('title', 'Acara penyusup')->count());
        $this->assertSame(0, DB::table('media_assets')->where('original_name', 'penyusup.jpg')->count());
        $this->assertSame(0, DB::table('location_shares')->where('user_id', $this->rina->id)->where('household_id', $this->household->id)->count());

        // API dengan token lama + header rumah tangga: ditolak di tiap modul.
        $this->forgetAuth();
        foreach (['/api/v1/finance/transactions', '/api/v1/finance/transactions/'.$this->tx, '/api/v1/finance/accounts', '/api/v1/finance/reports/balance-sheet', '/api/v1/assets', '/api/v1/assets/'.$this->asset, '/api/v1/location/family'] as $url) {
            $this->app['auth']->forgetGuards();
            $response = $this->withHeaders(['Authorization' => 'Bearer '.$apiToken, 'X-Household-Id' => $this->household->id])->getJson($url);
            $this->assertContains($response->getStatusCode(), [403, 404], "API {$url} seharusnya ditolak, dapat ".$response->getStatusCode());
            $this->assertStringNotContainsString('TRX-RAHASIA', (string) $response->getContent());
            $this->assertStringNotContainsString('ASET-RAHASIA', (string) $response->getContent());
        }
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$apiToken, 'X-Household-Id' => $this->household->id])->postJson('/api/v1/location', ['records' => [['latitude' => 1, 'longitude' => 1, 'recorded_at' => now()->toIso8601String()]]])->assertStatus(403);
        $this->assertSame(0, DB::table('location_records')->where('user_id', $this->rina->id)->count());

        // Pemilik tidak lagi melihat lokasi Rina maupun sebaliknya; obrolan rumah tangga tidak lagi memuat Rina sebagai anggota aktif.
        $this->assertSame(0, DB::table('conversation_members')->where('conversation_id', $this->conversation)->where('user_id', $this->rina->id)->whereNull('left_at')->count());
        $this->assertSame('removed', DB::table('household_members')->where('id', $memberId)->value('status'));
        // Identitas person dan riwayat tetap ada.
        $this->assertSame(1, DB::table('persons')->where('id', World::personId($this->rina))->count());
        // Pemilik tetap normal.
        $this->forgetAuth();
        $this->actingAs($this->owner)->withSession(['household_id' => $this->household->id])->get('/finance/transactions/'.$this->tx)->assertOk()->assertSee('TRX-RAHASIA-KELUARGA');
    }

    public function test_pengguna_dengan_rumah_tangga_lain_tidak_terjatuh_ke_data_rumah_tangga_lama(): void
    {
        $rinaHousehold = World::household($this->rina, ['name' => 'Rumah Pribadi Rina']);
        $memberId = (string) DB::table('household_members')->where('household_id', $this->household->id)->where('person_id', World::personId($this->rina))->value('id');
        $this->forgetAuth();
        $this->actingAs($this->owner)->withSession(['household_id' => $this->household->id])->delete('/household/members/'.$memberId)->assertSessionHasNoErrors();

        $this->assertCutOff($this->rina, 'web (punya rumah tangga lain)');
        // Header API ke rumah tangga lama: tetap ditolak; ke rumah tangga sendiri: diizinkan.
        $token = $this->rina->createToken('hp')->plainTextToken;
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'X-Household-Id' => $this->household->id])->getJson('/api/v1/finance/transactions')->assertStatus(403);
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Authorization' => 'Bearer '.$token, 'X-Household-Id' => $rinaHousehold->id])->getJson('/api/v1/finance/transactions')->assertOk()->assertJsonCount(0, 'data');
        // Beralih rumah tangga secara eksplisit ke rumah tangga lama ditolak.
        $this->forgetAuth();
        $this->actingAs($this->rina)->post('/households/switch', ['household_id' => $this->household->id]);
        $this->get('/finance/transactions')->assertDontSee('TRX-RAHASIA');
        $this->get('/household')->assertDontSee('Rumah Bersama');
    }

    public function test_peran_diturunkan_berlaku_pada_request_berikutnya(): void
    {
        // Admin diturunkan menjadi child: akses keuangan hilang seketika.
        $admin = World::member($this->household, $this->owner, 'admin', 'Admin Diturunkan');
        $this->forgetAuth();
        $this->actingAs($admin)->withSession(['household_id' => $this->household->id])->get('/finance/transactions/'.$this->tx)->assertOk();
        $memberId = (string) DB::table('household_members')->where('household_id', $this->household->id)->where('person_id', World::personId($admin))->value('id');
        $this->forgetAuth();
        $this->actingAs($this->owner)->withSession(['household_id' => $this->household->id])->put('/household/members/'.$memberId.'/role', ['role_key' => 'child'])->assertSessionHasNoErrors();
        $this->forgetAuth();
        $this->actingAs($admin)->withSession(['household_id' => $this->household->id]);
        $this->get('/finance/transactions/'.$this->tx)->assertForbidden();
        $this->get('/finance')->assertForbidden();
        $this->getJson('/api/v1/finance/transactions', ['X-Household-Id' => $this->household->id]);
        Sanctum::actingAs($admin, ['*']);
        $this->getJson('/api/v1/finance/transactions', ['X-Household-Id' => $this->household->id])->assertForbidden();
    }

    public function test_pencabutan_keanggotaan_mencabut_persetujuan_lokasi_dan_tidak_hidup_kembali_saat_bergabung_ulang(): void
    {
        $h = $this->household->id;
        // Rina juga memberi persetujuan dan membagikan lokasinya kepada pemilik.
        $this->forgetAuth();
        $this->actingAs($this->rina)->withSession(['household_id' => $h]);
        $this->post('/location/consents', ['viewer_user_id' => $this->owner->id, 'scopes' => ['live'], 'duration' => 'continuous', 'consent' => '1'])->assertSessionHasNoErrors();
        $this->post('/location/share', ['precision' => 'exact', 'duration' => '240'])->assertSessionHasNoErrors();
        $this->postJson('/location/ping', ['records' => [['latitude' => -7.25, 'longitude' => 112.75, 'accuracy' => 5, 'recorded_at' => now()->toIso8601String()]]])->assertOk();
        $this->forgetAuth();
        $this->actingAs($this->owner)->withSession(['household_id' => $h])->get('/location/family-data')->assertOk()->assertJsonCount(1, 'data');
        $this->assertSame(2, DB::table('location_permissions')->where('household_id', $h)->whereNull('revoked_at')->count());

        // Rina dikeluarkan.
        $memberId = (string) DB::table('household_members')->where('household_id', $h)->where('person_id', World::personId($this->rina))->value('id');
        $this->delete('/household/members/'.$memberId)->assertSessionHasNoErrors();

        // Semua persetujuan lokasi yang melibatkan Rina di rumah tangga itu dicabut, kebijakan berbagi ikut dicabut, dan berbagi dihentikan.
        $this->assertSame(0, DB::table('location_permissions')->where('household_id', $h)->whereNull('revoked_at')->count(), 'persetujuan lokasi harus dicabut saat keanggotaan berakhir');
        $this->assertSame(0, DB::table('data_sharing_policies')->whereIn('resource_type', ['location_live', 'location_history', 'location_emergency'])->whereNull('revoked_at')->count());
        $this->assertSame(0, DB::table('location_shares')->where('household_id', $h)->where('user_id', $this->rina->id)->where('status', 'active')->count());

        // Bergabung ulang lewat undangan baru: persetujuan lama tidak hidup kembali (harus memberi persetujuan baru).
        Mail::fake();
        $this->post('/household/invitations', ['email' => $this->rina->email, 'role_key' => 'member'])->assertSessionHasNoErrors();
        $token = $this->invitationTokenSentTo($this->rina->email);
        $this->forgetAuth();
        $this->actingAs($this->rina)->post('/invitations/'.$token.'/accept')->assertSessionHasNoErrors();
        $this->assertSame(1, DB::table('household_members')->where('household_id', $h)->where('person_id', World::personId($this->rina))->where('status', 'active')->count());
        $this->withSession(['household_id' => $h])->get('/location/family-data')->assertOk()->assertJsonCount(0, 'data');
        $this->forgetAuth();
        $this->actingAs($this->owner)->withSession(['household_id' => $h])->get('/location/family-data')->assertOk()->assertJsonCount(0, 'data');
        // Dan akses ke modul lain pulih normal setelah bergabung ulang.
        $this->forgetAuth();
        $this->actingAs($this->rina)->withSession(['household_id' => $h])->get('/finance/transactions/'.$this->tx)->assertOk();
        $this->get('/chat/'.$this->conversation.'/messages')->assertOk();
    }
}
