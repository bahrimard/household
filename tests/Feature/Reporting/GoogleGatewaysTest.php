<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Modules\Identity\Models\User;
use App\Modules\Reporting\Contracts\GoogleCalendarGateway;
use App\Modules\Reporting\Contracts\LiveStreamGateway;
use App\Modules\Reporting\Contracts\YouTubeGateway;
use App\Modules\Reporting\Data\ExternalEvent;
use App\Modules\Reporting\Infrastructure\Fake\FakeYouTubeGateway;
use App\Modules\Reporting\Infrastructure\Google\GoogleApiException;
use App\Modules\Reporting\Infrastructure\Google\GoogleCredentials;
use App\Modules\Reporting\Infrastructure\Google\HttpGoogleCalendarGateway;
use App\Modules\Reporting\Infrastructure\Google\HttpLiveStreamGateway;
use App\Modules\Reporting\Infrastructure\Google\HttpYouTubeGateway;
use App\Modules\Reporting\Infrastructure\RoutingCalendarGateway;
use App\Modules\Reporting\Infrastructure\RoutingLiveStreamGateway;
use App\Modules\Reporting\Infrastructure\RoutingYouTubeGateway;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Support\World;

/** Adapter nyata diuji HANYA dengan $this->httpFake(): tidak ada panggilan jaringan sungguhan. */
final class GoogleGatewaysTest extends ReportingTestCase
{
    private const EVENTS = 'www.googleapis.com/calendar/v3/calendars/primary/events*';

    private const TOKEN = 'oauth2.googleapis.com/token';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Sleep::fake();
        $this->withGoogleCredentials();
        $this->user = World::user('Budi');
        $this->connection($this->user);
    }

    /** Http::fake() baru setiap kali (stub lama tidak mengalahkan yang baru) dan catatan permintaan dikosongkan. */
    private function httpFake(mixed $stubs = null): void
    {
        Http::swap(new HttpFactory);
        Http::fake($stubs);
    }

    private function calendar(): HttpGoogleCalendarGateway
    {
        return app(HttpGoogleCalendarGateway::class);
    }

    private function event(?string $id = null, bool $allDay = false): ExternalEvent
    {
        return new ExternalEvent($id, 'Liburan Bali', CarbonImmutable::parse('2026-12-20 09:00', 'UTC'), CarbonImmutable::parse('2026-12-22 17:00', 'UTC'), $allDay, 'Catatan', 'Bali');
    }

    // ---- Calendar ----

    public function test_list_events_memetakan_acara_berwaktu_seharian_dan_melewati_yang_dibatalkan(): void
    {
        $this->httpFake([self::EVENTS => Http::response(['items' => [
            ['id' => 'a1', 'summary' => 'Rapat', 'start' => ['dateTime' => '2026-12-01T10:00:00+07:00'], 'end' => ['dateTime' => '2026-12-01T11:00:00+07:00'], 'location' => 'Kantor'],
            ['id' => 'a2', 'summary' => 'Libur', 'start' => ['date' => '2026-12-25'], 'end' => ['date' => '2026-12-27']],
            ['id' => 'a3', 'status' => 'cancelled', 'summary' => 'Batal', 'start' => ['date' => '2026-12-05'], 'end' => ['date' => '2026-12-06']],
            ['id' => 'a4', 'summary' => 'Tanpa waktu'],
        ]])]);

        $events = $this->calendar()->listEvents($this->user->id, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'));

        $this->assertCount(2, $events);
        $this->assertSame('2026-12-01 03:00:00', $events[0]->startsAt->format('Y-m-d H:i:s')); // UTC
        $this->assertSame('Kantor', $events[0]->location);
        $this->assertTrue($events[1]->allDay);
        $this->assertSame('2026-12-26', $events[1]->endsAt->toDateString()); // akhir eksklusif Google dikurangi 1 hari
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer access-1') && $r['singleEvents'] === 'true' && $r['orderBy'] === 'startTime');
    }

    public function test_list_events_mengikuti_halaman_berikutnya(): void
    {
        $this->httpFake([self::EVENTS => Http::sequence()
            ->push(['items' => [['id' => 'a1', 'summary' => 'Satu', 'start' => ['date' => '2026-12-01'], 'end' => ['date' => '2026-12-02']]], 'nextPageToken' => 'p2'])
            ->push(['items' => [['id' => 'a2', 'summary' => 'Dua', 'start' => ['date' => '2026-12-03'], 'end' => ['date' => '2026-12-04']]]]),
        ]);

        $events = $this->calendar()->listEvents($this->user->id, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31'));

        $this->assertSame(['a1', 'a2'], array_map(fn ($e) => $e->externalId, $events));
        Http::assertSent(fn (Request $r) => ($r['pageToken'] ?? null) === 'p2');
    }

    public function test_upsert_membuat_acara_baru_dan_memperbarui_yang_ada(): void
    {
        $this->httpFake([self::EVENTS => Http::response(['id' => 'evt-baru'])]);
        $this->assertSame('evt-baru', $this->calendar()->upsertEvent($this->user->id, $this->event()));
        Http::assertSent(fn (Request $r) => $r->method() === 'POST' && $r['summary'] === 'Liburan Bali' && $r['start']['dateTime'] === '2026-12-20T09:00:00+00:00' && $r['location'] === 'Bali');

        $this->httpFake([self::EVENTS => Http::response(['id' => 'evt-lama'])]);
        $this->assertSame('evt-lama', $this->calendar()->upsertEvent($this->user->id, $this->event('evt-lama')));
        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && str_ends_with($r->url(), '/events/evt-lama'));
    }

    public function test_upsert_acara_seharian_memakai_tanggal_akhir_eksklusif(): void
    {
        $this->httpFake([self::EVENTS => Http::response(['id' => 'x'])]);
        $this->calendar()->upsertEvent($this->user->id, $this->event(allDay: true));

        Http::assertSent(fn (Request $r) => $r['start'] === ['date' => '2026-12-20'] && $r['end'] === ['date' => '2026-12-23']);
    }

    public function test_upsert_membuat_ulang_bila_acara_sudah_dihapus_di_google(): void
    {
        $this->httpFake([self::EVENTS => Http::sequence()->push(['error' => 'x'], 404)->push(['id' => 'evt-ulang'])]);

        $this->assertSame('evt-ulang', $this->calendar()->upsertEvent($this->user->id, $this->event('evt-hilang')));
        Http::assertSentCount(2);
    }

    public function test_delete_event_idempoten_untuk_404_dan_410(): void
    {
        $this->httpFake([self::EVENTS => Http::sequence()->push('', 204)->push('', 404)->push('', 410)]);

        $this->calendar()->deleteEvent($this->user->id, 'a');
        $this->calendar()->deleteEvent($this->user->id, 'a');
        $this->calendar()->deleteEvent($this->user->id, 'a');
        Http::assertSentCount(3);
    }

    public function test_401_menyegarkan_token_sekali_lalu_mengulang_permintaan(): void
    {
        $this->httpFake([
            self::EVENTS => Http::sequence()->push(['error' => 'x'], 401)->push(['items' => []]),
            self::TOKEN => Http::response(['access_token' => 'akses-segar', 'expires_in' => 3600]),
        ]);

        $this->assertSame([], $this->calendar()->listEvents($this->user->id, now(), now()->addDay()));

        $requests = Http::recorded()->map(fn ($pair) => $pair[0])->values();
        $this->assertCount(3, $requests);
        $this->assertTrue($requests[0]->hasHeader('Authorization', 'Bearer access-1'));
        $this->assertTrue($requests[2]->hasHeader('Authorization', 'Bearer akses-segar'));
    }

    public function test_401_berulang_mencabut_koneksi_dan_meminta_hubungkan_ulang(): void
    {
        $this->httpFake([
            self::EVENTS => Http::response(['error' => 'x'], 401),
            self::TOKEN => Http::response(['access_token' => 'akses-segar', 'expires_in' => 3600]),
        ]);

        try {
            $this->calendar()->listEvents($this->user->id, now(), now()->addDay());
            $this->fail('seharusnya melempar');
        } catch (GoogleApiException $e) {
            $this->assertSame(401, $e->status);
            $this->assertTrue($e->reconnectRequired);
        }
        $this->assertFalse($this->calendar()->isConnected($this->user->id));
    }

    public function test_429_diulang_dengan_backoff_lalu_berhasil(): void
    {
        $this->httpFake([self::EVENTS => Http::sequence()->push('', 429, ['Retry-After' => '2'])->push(['items' => []])]);

        $this->assertSame([], $this->calendar()->listEvents($this->user->id, now(), now()->addDay()));

        Http::assertSentCount(2);
        Sleep::assertSleptTimes(1);
        Sleep::assertSequence([Sleep::for(2000)->milliseconds()]);
    }

    public function test_429_terus_menerus_berakhir_dengan_galat_setelah_percobaan_maksimal(): void
    {
        $this->httpFake([self::EVENTS => Http::response('', 429)]);

        try {
            $this->calendar()->listEvents($this->user->id, now(), now()->addDay());
            $this->fail('seharusnya melempar');
        } catch (GoogleApiException $e) {
            $this->assertSame(429, $e->status);
            $this->assertFalse($e->reconnectRequired);
            $this->assertStringContainsString('Batas permintaan', $e->getMessage());
        }
        Http::assertSentCount(3);
    }

    public function test_5xx_diulang_lalu_berhasil_atau_menyerah(): void
    {
        $this->httpFake([self::EVENTS => Http::sequence()->push('', 503)->push(['items' => []])]);
        $this->assertSame([], $this->calendar()->listEvents($this->user->id, now(), now()->addDay()));
        Http::assertSentCount(2);

        $this->httpFake([self::EVENTS => Http::response('rahasia-isi-respons', 500)]);
        try {
            $this->calendar()->listEvents($this->user->id, now(), now()->addDay());
            $this->fail('seharusnya melempar');
        } catch (GoogleApiException $e) {
            $this->assertSame(500, $e->status);
            $this->assertStringNotContainsString('rahasia-isi-respons', $e->getMessage());
            $this->assertStringNotContainsString('access-1', $e->getMessage());
        }
    }

    public function test_403_dan_400_tidak_diulang(): void
    {
        $this->httpFake([self::EVENTS => Http::response(['error' => 'forbidden'], 403)]);
        try {
            $this->calendar()->listEvents($this->user->id, now(), now()->addDay());
            $this->fail('seharusnya melempar');
        } catch (GoogleApiException $e) {
            $this->assertSame(403, $e->status);
        }
        Http::assertSentCount(1);

        $this->httpFake([self::EVENTS => Http::response(['error' => 'bad'], 400)]);
        $this->expectException(GoogleApiException::class);
        $this->calendar()->upsertEvent($this->user->id, $this->event());
    }

    public function test_jaringan_putus_diulang_lalu_galat_tanpa_membocorkan_detail(): void
    {
        $calls = 0;
        $this->httpFake(function () use (&$calls) {
            $calls++;
            throw new ConnectionException('cURL error 28: timeout host internal');
        });

        try {
            $this->calendar()->listEvents($this->user->id, now(), now()->addDay());
            $this->fail('seharusnya melempar');
        } catch (GoogleApiException $e) {
            $this->assertSame(0, $e->status);
            $this->assertStringNotContainsString('internal', $e->getMessage());
        }
        $this->assertSame(3, $calls);
        Sleep::assertSleptTimes(2);
    }

    public function test_pemanggilan_tanpa_koneksi_meminta_hubungkan(): void
    {
        $this->httpFake();
        $stranger = World::user('Tanpa Koneksi');

        try {
            $this->calendar()->listEvents($stranger->id, now(), now()->addDay());
            $this->fail('seharusnya melempar');
        } catch (GoogleApiException $e) {
            $this->assertTrue($e->reconnectRequired);
        }
        Http::assertNothingSent();
    }

    // ---- YouTube ----

    private function videoFile(string $content = "\x00\x01\x02\x03binary-video"): string
    {
        $path = tempnam(sys_get_temp_dir(), 'vid');
        file_put_contents($path, $content);
        $this->beforeApplicationDestroyed(fn () => @unlink($path));

        return $path;
    }

    public function test_upload_resumable_menginisiasi_sesi_lalu_mengirim_berkas(): void
    {
        $path = $this->videoFile();
        $this->httpFake([
            'www.googleapis.com/upload/youtube/v3/videos*' => Http::response('', 200, ['Location' => 'https://upload.googleapis.com/session/abc']),
            'upload.googleapis.com/session/abc' => Http::response(['id' => 'vid123']),
        ]);

        $result = app(HttpYouTubeGateway::class)->upload($this->user->id, $path, 'Video Liburan', 'Deskripsi', 'unlisted');

        $this->assertSame('vid123', $result->externalId);
        $this->assertSame('https://www.youtube.com/watch?v=vid123', $result->url);
        $this->assertSame('processing', $result->status);

        $requests = Http::recorded()->map(fn ($pair) => $pair[0])->values();
        $this->assertCount(2, $requests);
        $this->assertSame('POST', $requests[0]->method());
        $this->assertStringContainsString('uploadType=resumable', $requests[0]->url());
        $this->assertSame('Video Liburan', $requests[0]['snippet']['title']);
        $this->assertSame('unlisted', $requests[0]['status']['privacyStatus']);
        $this->assertSame([(string) filesize($path)], $requests[0]->header('X-Upload-Content-Length'));
        $this->assertSame('PUT', $requests[1]->method());
        $this->assertSame(file_get_contents($path), $requests[1]->body());
    }

    public function test_upload_menolak_berkas_hilang_bukan_video_dan_privasi_salah(): void
    {
        $this->httpFake();
        $gateway = app(HttpYouTubeGateway::class);

        foreach ([
            fn () => $gateway->upload($this->user->id, '/tidak/ada.mp4', 'T', 'D'),
            fn () => $gateway->upload($this->user->id, $this->videoFile('hanya teks biasa'), 'T', 'D'),
            fn () => $gateway->upload($this->user->id, $this->videoFile(), 'T', 'D', 'rahasia'),
        ] as $call) {
            try {
                $call();
                $this->fail('seharusnya ditolak');
            } catch (GoogleApiException) {
                $this->addToAssertionCount(1);
            }
        }
        Http::assertNothingSent();
    }

    public function test_upload_gagal_bila_google_tidak_memberi_sesi_atau_server_error(): void
    {
        $this->httpFake(['www.googleapis.com/upload/youtube/v3/videos*' => Http::response('', 200)]);
        try {
            app(HttpYouTubeGateway::class)->upload($this->user->id, $this->videoFile(), 'T', 'D');
            $this->fail('seharusnya melempar');
        } catch (GoogleApiException $e) {
            $this->assertStringContainsString('sesi unggah', $e->getMessage());
        }

        $this->httpFake(['www.googleapis.com/upload/youtube/v3/videos*' => Http::response('', 500)]);
        $this->expectException(GoogleApiException::class);
        app(HttpYouTubeGateway::class)->upload($this->user->id, $this->videoFile(), 'T', 'D');
    }

    public function test_status_video_dipetakan_ke_processing_ready_failed(): void
    {
        $gateway = app(HttpYouTubeGateway::class);
        $url = 'www.googleapis.com/youtube/v3/videos*';

        $this->httpFake([$url => Http::response(['items' => [['status' => ['uploadStatus' => 'uploaded'], 'processingDetails' => ['processingStatus' => 'processing']]]])]);
        $this->assertSame('processing', $gateway->status($this->user->id, 'v1'));

        $this->httpFake([$url => Http::response(['items' => [['status' => ['uploadStatus' => 'processed']]]])]);
        $this->assertSame('ready', $gateway->status($this->user->id, 'v1'));

        $this->httpFake([$url => Http::response(['items' => [['status' => ['uploadStatus' => 'rejected']]]])]);
        $this->assertSame('failed', $gateway->status($this->user->id, 'v1'));

        $this->httpFake([$url => Http::response(['items' => []])]);
        $this->assertSame('failed', $gateway->status($this->user->id, 'v1'));
    }

    // ---- Live ----

    public function test_siaran_langsung_dibuat_dan_diikat_ke_stream(): void
    {
        $this->httpFake([
            'www.googleapis.com/youtube/v3/liveBroadcasts/bind*' => Http::response(['id' => 'b1']),
            'www.googleapis.com/youtube/v3/liveBroadcasts*' => Http::response(['id' => 'b1']),
            'www.googleapis.com/youtube/v3/liveStreams*' => Http::response(['id' => 's1', 'cdn' => ['ingestionInfo' => ['ingestionAddress' => 'rtmp://a.rtmp.youtube.com/live2', 'streamName' => 'kunci-stream']]]),
        ]);

        $broadcast = app(HttpLiveStreamGateway::class)->createBroadcast($this->user->id, 'Siaran Keluarga', 'unlisted');

        $this->assertSame('b1', $broadcast->externalId);
        $this->assertSame('rtmp://a.rtmp.youtube.com/live2', $broadcast->ingestUrl);
        $this->assertSame('kunci-stream', $broadcast->streamKey);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'liveBroadcasts/bind') && $r['streamId'] === 's1' && $r['id'] === 'b1');
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'liveBroadcasts?') && ($r['status']['privacyStatus'] ?? null) === 'unlisted');
    }

    public function test_siaran_langsung_gagal_bila_respons_tidak_lengkap(): void
    {
        $this->httpFake([
            'www.googleapis.com/youtube/v3/liveBroadcasts*' => Http::response(['id' => 'b1']),
            'www.googleapis.com/youtube/v3/liveStreams*' => Http::response(['id' => 's1']),
        ]);

        $this->expectException(GoogleApiException::class);
        app(HttpLiveStreamGateway::class)->createBroadcast($this->user->id, 'Siaran');
    }

    public function test_akhiri_siaran_idempoten(): void
    {
        $this->httpFake(['www.googleapis.com/youtube/v3/liveBroadcasts/transition*' => Http::sequence()->push(['id' => 'b1'])->push('', 404)]);
        $gateway = app(HttpLiveStreamGateway::class);

        $gateway->endBroadcast($this->user->id, 'b1');
        $gateway->endBroadcast($this->user->id, 'b1');
        Http::assertSent(fn (Request $r) => $r['broadcastStatus'] === 'complete');
    }

    // ---- Pemilihan adapter nyata/palsu ----

    public function test_kontrak_terikat_ke_adapter_routing(): void
    {
        $this->assertInstanceOf(RoutingCalendarGateway::class, app(GoogleCalendarGateway::class));
        $this->assertInstanceOf(RoutingYouTubeGateway::class, app(YouTubeGateway::class));
        $this->assertInstanceOf(RoutingLiveStreamGateway::class, app(LiveStreamGateway::class));
    }

    public function test_tanpa_kredensial_adapter_palsu_dipakai_walau_ada_koneksi(): void
    {
        config(['services.google.client_id' => '', 'services.google.client_secret' => '']);
        $this->httpFake();
        $calendar = app(GoogleCalendarGateway::class);

        $this->assertFalse($calendar->isConnected($this->user->id));
        $id = $calendar->upsertEvent($this->user->id, $this->event());
        $this->assertStringStartsWith('fake-evt-', $id);
        $this->assertCount(1, $calendar->listEvents($this->user->id, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31')));
        $calendar->deleteEvent($this->user->id, $id);
        $this->assertCount(0, $calendar->listEvents($this->user->id, CarbonImmutable::parse('2026-12-01'), CarbonImmutable::parse('2026-12-31')));

        $upload = app(YouTubeGateway::class)->upload($this->user->id, '/tidak/perlu/ada.mp4', 'Judul', 'Desk');
        $this->assertStringStartsWith('fake-yt-', $upload->externalId);
        $this->assertSame('ready', app(YouTubeGateway::class)->status($this->user->id, $upload->externalId));
        $live = app(LiveStreamGateway::class)->createBroadcast($this->user->id, 'Siaran');
        $this->assertStringStartsWith('fake-live-', $live->externalId);
        app(LiveStreamGateway::class)->endBroadcast($this->user->id, $live->externalId);

        Http::assertNothingSent();
    }

    public function test_pengguna_belum_terhubung_memakai_adapter_palsu_meski_kredensial_ada(): void
    {
        $this->httpFake();
        $stranger = World::user('Belum Terhubung');

        $this->assertFalse(app(GoogleCalendarGateway::class)->isConnected($stranger->id));
        $this->assertFalse(app(YouTubeGateway::class)->isConnected($stranger->id));
        $this->assertStringStartsWith('fake-evt-', app(GoogleCalendarGateway::class)->upsertEvent($stranger->id, $this->event()));
        Http::assertNothingSent();
    }

    public function test_pengguna_terhubung_dengan_kredensial_memakai_adapter_nyata(): void
    {
        $this->httpFake([self::EVENTS => Http::response(['id' => 'evt-nyata'])]);
        $calendar = app(GoogleCalendarGateway::class);

        $this->assertTrue($calendar->isConnected($this->user->id));
        $this->assertSame('evt-nyata', $calendar->upsertEvent($this->user->id, $this->event()));
        Http::assertSentCount(1);
    }

    public function test_scope_kurang_membuat_adapter_youtube_memakai_palsu(): void
    {
        $limited = World::user('Hanya Kalender');
        $this->connection($limited, ['scopes' => [GoogleCredentials::SCOPE_CALENDAR]]);
        $this->httpFake();

        $this->assertTrue(app(GoogleCalendarGateway::class)->isConnected($limited->id));
        $this->assertFalse(app(YouTubeGateway::class)->isConnected($limited->id));
        $this->assertStringStartsWith('fake-yt-', app(YouTubeGateway::class)->upload($limited->id, '/x.mp4', 'T', 'D')->externalId);
        Http::assertNothingSent();
    }

    public function test_adapter_palsu_menolak_privasi_tidak_valid(): void
    {
        $this->expectException(GoogleApiException::class);
        app(FakeYouTubeGateway::class)->upload($this->user->id, '/x.mp4', 'T', 'D', 'rahasia');
    }
}
