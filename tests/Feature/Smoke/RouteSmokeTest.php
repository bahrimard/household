<?php

declare(strict_types=1);

namespace Tests\Feature\Smoke;

use Illuminate\Support\Facades\Route;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * Asap (smoke test): setiap halaman GET tanpa parameter harus dapat dirender tanpa error 500
 * untuk tiap peran, termasuk saat rumah tangga masih kosong. Menangkap galat view/Blade yang tidak
 * terjangkau tes fitur.
 */
final class RouteSmokeTest extends FeatureTestCase
{
    /** @return list<string> */
    private function getUris(): array
    {
        $uris = [];
        foreach (Route::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)) {
                continue;
            }
            $uri = '/'.ltrim($route->uri(), '/');
            if (str_contains($uri, '{') || str_starts_with($uri, '/api') || in_array($uri, ['/storage', '/up', '/sanctum/csrf-cookie'], true)
                || str_starts_with($uri, '/storage') || str_contains($uri, 'export') || str_contains($uri, '.pdf') || str_contains($uri, 'download')
                || str_starts_with($uri, '/auth/google')) {
                continue;
            }
            $uris[] = $uri;
        }
        sort($uris);

        return array_values(array_unique($uris));
    }

    public function test_semua_halaman_get_tanpa_parameter_tidak_error_untuk_tiap_peran(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $roles = ['owner' => $owner];
        foreach (['admin', 'member', 'child', 'external'] as $role) {
            $roles[$role] = World::member($household, $owner, $role);
        }

        $failures = [];
        $uris = $this->getUris();
        $this->assertGreaterThan(50, count($uris), 'seharusnya banyak rute GET yang diuji');

        foreach ($roles as $role => $user) {
            foreach ($uris as $uri) {
                // Rute tamu (login/daftar) mengalihkan pengguna yang sudah login; itu wajar.
                $response = $this->actingAs($user)->get($uri);
                if ($response->getStatusCode() >= 500) {
                    $failures[] = "[{$role}] GET {$uri} → ".$response->getStatusCode().' '.($response->exception ? class_basename($response->exception).': '.mb_substr($response->exception->getMessage(), 0, 140) : '');
                }
            }
        }

        $this->assertSame([], $failures, "Halaman yang error:\n".implode("\n", $failures));
    }

    public function test_halaman_tanpa_rumah_tangga_tidak_error(): void
    {
        $loner = World::user('Belum Punya Rumah');
        $failures = [];

        foreach ($this->getUris() as $uri) {
            $response = $this->actingAs($loner)->get($uri);
            if ($response->getStatusCode() >= 500) {
                $failures[] = "GET {$uri} → ".$response->getStatusCode().' '.($response->exception ? class_basename($response->exception).': '.mb_substr($response->exception->getMessage(), 0, 140) : '');
            }
        }

        $this->assertSame([], $failures, "Halaman yang error tanpa rumah tangga:\n".implode("\n", $failures));
    }

    public function test_halaman_tamu_publik_dapat_dirender(): void
    {
        foreach (['/login', '/register', '/forgot-password', '/health'] as $uri) {
            $this->get($uri)->assertSuccessful();
        }
        $this->get('/')->assertRedirect('/login');
        $this->get('/finance')->assertRedirect('/login');
    }
}
