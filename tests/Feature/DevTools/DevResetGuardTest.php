<?php

declare(strict_types=1);

namespace Tests\Feature\DevTools;

use App\Modules\DevTools\Application\DevResetGuard;
use App\Modules\DevTools\Http\InjectResetButton;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FeatureTestCase;
use Tests\Support\World;

/** Menjaga alat reset DEV tidak pernah aktif di luar lokal (tes ini ikut dihapus bersama modul DevTools). */
final class DevResetGuardTest extends FeatureTestCase
{
    /** @return array<string, array{string, bool, string, bool}> */
    public static function cases(): array
    {
        return [
            'lokal debug localhost' => ['local', true, 'localhost', true],
            'lokal debug ip loopback' => ['local', true, '127.0.0.1', true],
            'lokal debug subdomain test' => ['local', true, 'household.test', true],
            'lokal debug subdomain localhost' => ['local', true, 'app.localhost', true],
            'produksi' => ['production', true, 'localhost', false],
            'staging' => ['staging', true, 'localhost', false],
            'testing' => ['testing', true, 'localhost', false],
            'lokal tanpa debug' => ['local', false, 'localhost', false],
            'lokal host publik' => ['local', true, 'household.example.com', false],
            'lokal host menyerupai' => ['local', true, 'evil-localhost.com', false],
            'lokal host menyerupai test' => ['local', true, 'x.test.evil.com', false],
        ];
    }

    #[DataProvider('cases')]
    public function test_penjaga_hanya_mengizinkan_lokal_berdebug_di_host_lokal(string $env, bool $debug, string $host, bool $expected): void
    {
        $this->assertSame($expected, DevResetGuard::allowed($env, $debug, $host));
    }

    public function test_di_lingkungan_tes_rute_dan_tombol_tidak_terdaftar(): void
    {
        $this->assertFalse(Route::has('devtools.reset'));

        $this->actingAs(World::user('Pengguna'))->get('/reference')->assertOk()->assertDontSee('data-devtools-reset', false);
        $this->post('/dev/reset')->assertNotFound();
    }

    public function test_penyuntikan_tombol_sekali_sebelum_body_penutup_dan_aman_untuk_html_lain(): void
    {
        $html = '<html><body><p>isi</p></body></html>';
        $out = InjectResetButton::inject($html, 'tok"en', '/dev/reset');

        $this->assertSame(1, substr_count($out, 'data-devtools-reset'));
        $this->assertStringContainsString('value="tok&quot;en"', $out, 'token di-escape');
        $this->assertStringEndsWith('</body></html>', $out);
        $this->assertSame($out, InjectResetButton::inject($out, 'tok', '/dev/reset'), 'tidak menyuntik dua kali');
        $this->assertSame('{"a":1}', InjectResetButton::inject('{"a":1}', 'tok', '/dev/reset'), 'non-HTML dibiarkan');
    }
}
