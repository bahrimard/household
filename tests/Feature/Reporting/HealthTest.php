<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Modules\Reporting\Application\HealthProbe;
use App\Modules\Reporting\Application\HealthService;
use App\Modules\Reporting\Infrastructure\Health\DatabaseProbe;
use App\Modules\Reporting\Infrastructure\Health\QueueProbe;
use App\Modules\Reporting\Infrastructure\Health\RedisProbe;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

final class HealthTest extends ReportingTestCase
{
    private function probe(string $name, string|\Closure $result): HealthProbe
    {
        return new class($name, $result) implements HealthProbe
        {
            public function __construct(private readonly string $name, private readonly string|\Closure $result) {}

            public function name(): string
            {
                return $this->name;
            }

            public function check(): string
            {
                return $this->result instanceof \Closure ? ($this->result)() : $this->result;
            }
        };
    }

    public function test_health_ok_tanpa_login_dengan_json_ringkas(): void
    {
        $response = $this->getJson('/health')->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database', 'ok')
            ->assertJsonPath('checks.redis', 'skipped')
            ->assertJsonPath('checks.queue', 'ok');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(['status', 'checks', 'time'], array_keys($response->json()));
    }

    public function test_health_tidak_membocorkan_detail_sensitif(): void
    {
        $body = (string) $this->get('/health')->getContent();

        foreach (['postgres', 'household', 'password', 'DB_', 'APP_KEY', 'pgsql', '127.0.0.1', 'host'] as $needle) {
            $this->assertStringNotContainsStringIgnoringCase($needle, $body);
        }
    }

    public function test_health_503_bila_komponen_gagal_tanpa_membuka_pesan_galat(): void
    {
        $this->app->instance(HealthService::class, new HealthService([
            $this->probe('database', 'ok'),
            $this->probe('redis', fn () => throw new RuntimeException('connection refused 10.0.0.5:6379 password=rahasia')),
            $this->probe('queue', 'ok'),
        ]));

        $response = $this->getJson('/health')->assertStatus(503)
            ->assertJsonPath('status', 'degraded')->assertJsonPath('checks.redis', 'fail')->assertJsonPath('checks.database', 'ok');
        $this->assertStringNotContainsString('rahasia', (string) $response->getContent());
        $this->assertStringNotContainsString('10.0.0.5', (string) $response->getContent());
    }

    public function test_hasil_probe_tidak_dikenal_dianggap_gagal(): void
    {
        $result = (new HealthService([$this->probe('aneh', 'mungkin'), $this->probe('baik', 'skipped')]))->run();

        $this->assertSame('degraded', $result['status']);
        $this->assertSame(['aneh' => 'fail', 'baik' => 'skipped'], $result['checks']);
    }

    public function test_probe_database_mengembalikan_ok(): void
    {
        $this->assertSame('ok', (new DatabaseProbe)->check());
    }

    public function test_probe_redis_dilewati_bila_tidak_dipakai_dan_diperiksa_bila_dipakai(): void
    {
        $this->assertSame('skipped', (new RedisProbe)->check());

        config(['queue.default' => 'redis', 'queue.connections.redis.driver' => 'redis']);
        Redis::shouldReceive('connection->ping')->once()->andReturn(true);
        $this->assertSame('ok', (new RedisProbe)->check());
    }

    public function test_probe_redis_yang_putus_menjadikan_status_degraded(): void
    {
        config(['cache.default' => 'redis', 'cache.stores.redis.driver' => 'redis']);
        Redis::shouldReceive('connection->ping')->andThrow(new RuntimeException('Connection refused'));

        $result = (new HealthService([new RedisProbe]))->run();

        $this->assertSame('degraded', $result['status']);
        $this->assertSame('fail', $result['checks']['redis']);
    }

    public function test_probe_antrean_driver_sync_sehat(): void
    {
        $this->assertSame('ok', (new QueueProbe)->check());
    }

    public function test_probe_antrean_gagal_bila_koneksi_tidak_tersedia(): void
    {
        config(['queue.default' => 'broken', 'queue.connections.broken' => ['driver' => 'redis', 'connection' => 'tidak-ada']]);

        $result = (new HealthService([new QueueProbe]))->run();

        $this->assertSame('fail', $result['checks']['queue']);
    }

    public function test_health_dibatasi_laju(): void
    {
        $last = null;
        for ($i = 0; $i < 61; $i++) {
            $last = $this->get('/health');
        }
        $last->assertStatus(429);
    }
}
