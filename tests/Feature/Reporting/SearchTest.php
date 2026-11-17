<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Modules\Reporting\Application\GlobalSearch;
use App\Modules\Reporting\Contracts\SearchProvider;
use App\Modules\Reporting\Data\SearchResult;
use Tests\Support\World;

final class SearchTest extends ReportingTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        StaticSearchProvider::reset();
        SecondSearchProvider::$results = [];
    }

    private function tagProviders(string ...$classes): void
    {
        $this->app->tag($classes, SearchProvider::TAG);
    }

    public function test_hasil_dari_banyak_provider_dikelompokkan_per_tipe(): void
    {
        $user = World::user('Pencari');
        World::household($user);
        StaticSearchProvider::$results = [new SearchResult('Transaksi', 'Gaji zzqx', 'Rp 1.000.000', '/transactions/1'), new SearchResult('Aset', 'Laptop zzqx', null, '/assets/9')];
        SecondSearchProvider::$results = [new SearchResult('Transaksi', 'Belanja zzqx', null, '/transactions/2')];
        $this->tagProviders(StaticSearchProvider::class, SecondSearchProvider::class);

        $response = $this->web($user)->get('/search?q=zzqx')->assertOk();
        $response->assertSeeInOrder(['Aset', 'Laptop zzqx', 'Transaksi', 'Gaji zzqx', 'Belanja zzqx']);
        $response->assertSee('href="/transactions/1"', false);
    }

    public function test_provider_yang_error_tidak_menggagalkan_pencarian(): void
    {
        $user = World::user('Pencari');
        World::household($user);
        StaticSearchProvider::$results = [new SearchResult('Aset', 'Mobil zzqx', null, '/assets/1')];
        $this->tagProviders(ExplodingSearchProvider::class, StaticSearchProvider::class);

        $this->web($user)->get('/search?q=zzqx')->assertOk()
            ->assertSee('Mobil zzqx')
            ->assertSee('Sebagian sumber pencarian sedang bermasalah')
            ->assertDontSee('rahasia-internal');
    }

    public function test_provider_menerima_pengguna_dan_rumah_tangga_aktif(): void
    {
        $user = World::user('Pencari');
        $first = World::household($user, ['name' => 'Rumah A']);
        $second = World::household($user, ['name' => 'Rumah B']);
        $this->tagProviders(StaticSearchProvider::class);

        $this->web($user, $second->id)->get('/search?q=zzqx')->assertOk();

        $this->assertSame([[$user->id, $second->id, 'zzqx', 5]], StaticSearchProvider::$calls);
        $this->assertNotSame($first->id, StaticSearchProvider::$calls[0][1]);
    }

    public function test_pencarian_tanpa_rumah_tangga_atau_login_ditolak(): void
    {
        $this->get('/search?q=zzqx')->assertRedirect('/login');

        $loner = World::user('Tanpa Rumah');
        $this->web($loner)->get('/search?q=zzqx')->assertRedirect(route('households.create'));
    }

    public function test_kata_kunci_terlalu_pendek_tidak_memanggil_provider(): void
    {
        $user = World::user('Pencari');
        World::household($user);
        $this->tagProviders(StaticSearchProvider::class);

        $this->web($user)->get('/search?q=a')->assertOk()->assertSee('minimal 2 karakter');
        $this->web($user)->get('/search?q=%20%20')->assertOk();
        $this->assertSame([], StaticSearchProvider::$calls);
    }

    public function test_jumlah_hasil_per_provider_dan_total_dibatasi(): void
    {
        $user = World::user('Pencari');
        World::household($user);
        config(['reporting.search.per_provider' => 3, 'reporting.search.max_total' => 5]);
        StaticSearchProvider::$results = array_map(fn ($i) => new SearchResult('Aset', "Aset zzqx {$i}", null, "/assets/{$i}"), range(1, 20));
        SecondSearchProvider::$results = array_map(fn ($i) => new SearchResult('Acara', "Acara zzqx {$i}", null, "/events/{$i}"), range(1, 20));
        $this->tagProviders(StaticSearchProvider::class, SecondSearchProvider::class);

        $outcome = app(GlobalSearch::class)->search($user->id, World::household($user)->id, 'zzqx');

        $this->assertCount(3, $outcome['groups']['Aset']);
        $this->assertCount(2, $outcome['groups']['Acara']);
    }

    public function test_anggaran_waktu_menghentikan_provider_berikutnya(): void
    {
        $user = World::user('Pencari');
        $household = World::household($user);
        config(['reporting.search.time_budget_ms' => 300]);
        StaticSearchProvider::$sleepMicros = 400_000;
        StaticSearchProvider::$results = [new SearchResult('Aset', 'Lambat zzqx', null, '/assets/1')];
        SecondSearchProvider::$results = [new SearchResult('Acara', 'Terlewat zzqx', null, '/events/1')];
        $this->tagProviders(StaticSearchProvider::class, SecondSearchProvider::class);

        $outcome = app(GlobalSearch::class)->search($user->id, $household->id, 'zzqx');

        $this->assertTrue($outcome['truncated']);
        $this->assertArrayHasKey('Aset', $outcome['groups']);
        $this->assertArrayNotHasKey('Acara', $outcome['groups']);
    }

    public function test_url_berbahaya_atau_eksternal_dari_provider_dibuang(): void
    {
        $user = World::user('Pencari');
        $household = World::household($user);
        StaticSearchProvider::$results = [
            new SearchResult('Aset', 'Js zzqx', null, 'javascript:alert(1)'),
            new SearchResult('Aset', 'Eksternal zzqx', null, 'https://evil.test/phish'),
            new SearchResult('Aset', 'Protokol relatif zzqx', null, '//evil.test/x'),
            new SearchResult('Aset', 'Aman zzqx', null, '/assets/1'),
        ];
        $this->tagProviders(StaticSearchProvider::class);

        $outcome = app(GlobalSearch::class)->search($user->id, $household->id, 'zzqx');

        $this->assertSame(['Aman zzqx'], array_map(fn (SearchResult $r) => $r->title, $outcome['groups']['Aset']));
    }

    public function test_judul_hasil_di_escape_dari_xss(): void
    {
        $user = World::user('Pencari');
        World::household($user);
        StaticSearchProvider::$results = [new SearchResult('Catatan', '<script>alert(1)</script> zzqx', '<img src=x onerror=1>', '/notes/1')];
        $this->tagProviders(StaticSearchProvider::class);

        $this->web($user)->get('/search?q=zzqx')->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; zzqx', false);
    }

    public function test_provider_yang_mengembalikan_objek_salah_diabaikan(): void
    {
        $user = World::user('Pencari');
        $household = World::household($user);
        StaticSearchProvider::$results = ['bukan hasil', new SearchResult('Aset', 'Valid zzqx', null, '/assets/1')]; // @phpstan-ignore-line
        $this->tagProviders(StaticSearchProvider::class);

        $outcome = app(GlobalSearch::class)->search($user->id, $household->id, 'zzqx');

        $this->assertCount(1, $outcome['groups']['Aset']);
    }

    public function test_kata_kunci_dirapikan_dan_dipotong(): void
    {
        $user = World::user('Pencari');
        $household = World::household($user);
        $this->tagProviders(StaticSearchProvider::class);

        $outcome = app(GlobalSearch::class)->search($user->id, $household->id, "  kata \n   kunci  ".str_repeat('x', 300));

        $this->assertSame(GlobalSearch::MAX_LENGTH, mb_strlen($outcome['query']));
        $this->assertStringStartsWith('kata kunci', $outcome['query']);
    }

    public function test_tanpa_hasil_menampilkan_pesan_kosong(): void
    {
        $user = World::user('Pencari');
        World::household($user);
        $this->tagProviders(StaticSearchProvider::class);

        $this->web($user)->get('/search?q=tidakadayangcocok')->assertOk()->assertSee('Tidak ada hasil');
    }
}
