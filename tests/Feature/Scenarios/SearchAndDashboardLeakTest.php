<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Modules\Planning\Contracts\Notifier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Legacy\Fakes\FakeNotifier;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * Pencarian global, dasbor, pusat laporan, dan notifikasi lintas modul tidak membocorkan data yang tidak boleh dilihat
 * pengguna: data privat milik orang lain (aset, dokumen, media, acara pribadi), keuangan untuk anak, dan isi percakapan.
 */
final class SearchAndDashboardLeakTest extends FeatureTestCase
{
    use ScenarioHelpers;

    private User $owner;

    private User $member;

    private User $admin;

    private User $child;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('media_test');
        config(['filesystems.media_disk' => 'media_test']);
        $this->app->instance(Notifier::class, new FakeNotifier);

        $this->owner = World::user('Pemilik Cari');
        $this->household = World::household($this->owner);
        $this->member = World::member($this->household, $this->owner, 'member', 'Anggota Cari');
        $this->admin = World::member($this->household, $this->owner, 'admin', 'Admin Cari');
        $this->child = World::member($this->household, $this->owner, 'child', 'Anak Cari');
        $h = $this->household->id;
        $ownerPerson = World::personId($this->owner);
        $jpeg = (function () {
            $im = imagecreatetruecolor(20, 20);
            ob_start();
            imagejpeg($im);

            return (string) ob_get_clean();
        })();

        $this->actingAs($this->owner);
        $this->post('/finance/accounts', ['code' => '1210', 'name' => 'Bank BCA', 'type' => 'asset', 'parent_id' => $this->acc($h, '1200'), 'is_cash' => '1', 'is_postable' => '1'])->assertSessionHasNoErrors();
        $bank = $this->acc($h, '1210');
        $this->post('/finance/opening-balance', ['date' => '2026-03-01', 'balances' => [$bank => '90000000']])->assertSessionHasNoErrors();
        $this->post('/finance/transactions', ['type' => 'expense', 'occurred_on' => '2026-03-02', 'description' => 'BELANJA-LANGKA-KEUANGAN', 'amount' => '1000', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h, '5100'), 'post' => '1'])->assertSessionHasNoErrors();
        $this->post('/assets', [
            'name' => 'LANGKA-ASET-PRIBADI', 'category_id' => (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id'),
            'acquisition_date' => '2026-03-04', 'acquisition_cost' => '3000000', 'useful_life_months' => 36, 'payment_account_id' => $bank, 'classification' => 'private', 'owner_percent' => [$ownerPerson => '100'],
        ])->assertSessionHasNoErrors();
        $this->post('/assets', [
            'name' => 'LANGKA-ASET-BERSAMA', 'category_id' => (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id'),
            'acquisition_date' => '2026-03-04', 'acquisition_cost' => '1000000', 'useful_life_months' => 36, 'payment_account_id' => $bank,
        ])->assertSessionHasNoErrors();
        $this->post('/documents', ['title' => 'LANGKA-DOKUMEN-PRIBADI', 'category' => 'legal', 'classification' => 'highly_sensitive', 'file' => UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n%%EOF\n")])->assertSessionHasNoErrors();
        $this->post('/documents', ['title' => 'LANGKA-DOKUMEN-BERSAMA', 'category' => 'legal', 'classification' => 'shared', 'file' => UploadedFile::fake()->createWithContent('b.pdf', "%PDF-1.4\n%%EOF\n")])->assertSessionHasNoErrors();
        $this->postJson('/gallery', ['file' => UploadedFile::fake()->createWithContent('LANGKA-FOTO-PRIBADI.jpg', $jpeg), 'classification' => 'private'])->assertOk();
        $this->postJson('/gallery', ['file' => UploadedFile::fake()->createWithContent('LANGKA-FOTO-BERSAMA.jpg', $jpeg.'x'), 'classification' => 'shared'])->assertOk();
        $this->post('/calendar/calendars', ['name' => 'Kalender Pribadi', 'color' => '#112233', 'scope' => 'personal', 'visibility' => 'private'])->assertSessionHasNoErrors();
        $personalCal = (string) DB::table('calendars')->where('name', 'Kalender Pribadi')->value('id');
        $this->post('/calendar/events', ['calendar_id' => $personalCal, 'kind' => 'event', 'title' => 'LANGKA-ACARA-PRIBADI', 'starts_at' => '2026-12-01T10:00', 'ends_at' => '2026-12-01T11:00', 'timezone' => 'Asia/Jakarta'])->assertSessionHasNoErrors();
        $this->post('/calendar/events', ['kind' => 'event', 'title' => 'LANGKA-ACARA-BERSAMA', 'starts_at' => '2026-12-02T10:00', 'ends_at' => '2026-12-02T11:00', 'timezone' => 'Asia/Jakarta', 'participants' => [World::personId($this->member)], 'visible_to_children' => '1'])->assertSessionHasNoErrors();
        $this->post('/notes', ['title' => 'LANGKA-CATATAN-PRIBADI', 'body' => 'x', 'personal' => '1'])->assertSessionHasNoErrors();
        $this->post('/activities', ['title' => 'LANGKA-AKTIVITAS-ORANG-DEWASA', 'kind' => 'event', 'starts_on' => '2026-03-10', 'status' => 'planned'])->assertSessionHasNoErrors();
        $this->forgetAuth();
    }

    private function search(User $user, string $term = 'LANGKA'): string
    {
        $this->forgetAuth();

        return (string) $this->actingAs($user)->get('/search?q='.$term)->assertOk()->getContent();
    }

    public function test_pencarian_tidak_menampilkan_data_privat_orang_lain(): void
    {
        foreach ([['member', $this->member], ['admin', $this->admin], ['child', $this->child]] as [$label, $user]) {
            $html = $this->search($user);
            foreach (['LANGKA-ASET-PRIBADI', 'LANGKA-DOKUMEN-PRIBADI', 'LANGKA-FOTO-PRIBADI', 'LANGKA-ACARA-PRIBADI', 'LANGKA-CATATAN-PRIBADI'] as $secret) {
                $this->assertStringNotContainsString($secret, $html, "[{$label}] pencarian membocorkan {$secret}");
            }
        }

        // Pemilik data melihat miliknya; anggota melihat yang dibagikan.
        $ownerHtml = $this->search($this->owner);
        foreach (['LANGKA-ASET-PRIBADI', 'LANGKA-ASET-BERSAMA', 'LANGKA-ACARA-PRIBADI', 'LANGKA-FOTO-PRIBADI'] as $mine) {
            $this->assertStringContainsString($mine, $ownerHtml, "pemilik tidak menemukan {$mine}");
        }
        $memberHtml = $this->search($this->member);
        $this->assertStringContainsString('LANGKA-ASET-BERSAMA', $memberHtml);
        $this->assertStringContainsString('LANGKA-ACARA-BERSAMA', $memberHtml);
        $this->assertStringContainsString('LANGKA-FOTO-BERSAMA', $memberHtml);
        $this->assertStringContainsString('LANGKA-DOKUMEN-BERSAMA', $memberHtml);
    }

    public function test_anak_tidak_menemukan_atau_melihat_keuangan_dan_aktivitas_orang_dewasa(): void
    {
        $html = $this->search($this->child, 'LANGKA');
        $this->assertStringNotContainsString('BELANJA-LANGKA-KEUANGAN', $html);
        $this->assertStringNotContainsString('LANGKA-AKTIVITAS-ORANG-DEWASA', $html);
        $this->assertStringNotContainsString('BELANJA-LANGKA-KEUANGAN', $this->search($this->child, 'BELANJA'));

        $this->forgetAuth();
        $this->actingAs($this->child);
        // Dasbor anak: tanpa angka keuangan maupun kekayaan bersih.
        $dash = $this->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('Keuangan bulan ini', $dash);
        $this->assertStringNotContainsString('Kekayaan bersih', $dash);
        $this->assertStringNotContainsString('90.000.000', $dash);
        $this->get('/reports')->assertForbidden();
        $this->get('/activities')->assertOk()->assertDontSee('LANGKA-AKTIVITAS-ORANG-DEWASA');
        $this->get('/assets')->assertOk()->assertDontSee('LANGKA-ASET-PRIBADI');
        // Anggota biasa melihat keuangan tetapi tidak aset privat pemilik pada dasbor.
        $this->forgetAuth();
        $memberDash = $this->actingAs($this->member)->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('LANGKA-ASET-PRIBADI', $memberDash);
    }

    public function test_ringkasan_aset_pada_dasbor_tidak_menghitung_aset_privat_orang_lain(): void
    {
        $this->forgetAuth();
        $ownerAssets = $this->actingAs($this->owner)->get('/assets')->assertOk()->getContent();
        $this->assertStringContainsString('Rp 4.000.000', $ownerAssets, 'pemilik: 3jt privat + 1jt bersama');
        $this->forgetAuth();
        $memberAssets = $this->actingAs($this->member)->get('/assets')->assertOk()->getContent();
        $this->assertStringNotContainsString('Rp 4.000.000', $memberAssets);
        $this->assertStringContainsString('Rp 1.000.000', $memberAssets);
        $this->get('/')->assertOk()->assertDontSee('Rp 4.000.000');
    }

    public function test_buku_besar_dan_jurnal_tidak_membocorkan_nama_aset_privat(): void
    {
        $this->forgetAuth();
        $html = (string) $this->actingAs($this->member)->get('/finance/transactions')->assertOk()->getContent();
        $this->assertStringNotContainsString('LANGKA-ASET-PRIBADI', $html);
        $html = (string) $this->get('/finance/reports/journal?view=custom&from=2026-01-01&to=2026-12-31')->assertOk()->getContent();
        $this->assertStringNotContainsString('LANGKA-ASET-PRIBADI', $html);
    }
}
