<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use App\Modules\Family\Application\ManagedAccountService;
use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Modules\Location\Models\LocationPermission;
use App\Modules\Media\Models\ActivityRecord;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Planning\Contracts\Notifier;
use App\Modules\Planning\Models\Event;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Location\FakeNotifier;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * PRD §19.4 Skenario D lewat HTTP dengan modul sungguhan (tanpa pembaca/notifier palsu antar-modul): acara kalender →
 * aktivitas → pengeluaran bersama (activity_id) → persetujuan + berbagi lokasi → unggah video → laporan akhir HTML/PDF;
 * akses media dan lokasi oleh pihak tak berwenang ditolak; pencabutan persetujuan menutup akses seketika.
 */
final class ScenarioDVacationTest extends FeatureTestCase
{
    use ScenarioHelpers;

    private User $ayah;

    private User $ibu;

    private User $anak;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_test');
        config(['filesystems.media_disk' => 'media_test']);
        $this->ayah = World::user('Ayah Liburan');
        $this->household = World::household($this->ayah, ['name' => 'Liburan Bali']);
        $this->ibu = World::member($this->household, $this->ayah, 'member', 'Ibu Liburan');
        $personId = app(ManagedAccountService::class)->createChildAccount($this->household->id, $this->ayah->id, 'Anak Liburan', 'anak.liburan@example.test', 'Rahasia-Aman-123', now()->subYears(9)->toDateString());
        $this->anak = User::query()->findOrFail(DB::table('person_user_links')->where('person_id', $personId)->value('user_id'));
    }

    private function mp4(): string
    {
        return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom".random_bytes(4096);
    }

    public function test_skenario_d_liburan_keluarga_dari_acara_sampai_laporan_akhir(): void
    {
        $h = $this->household->id;
        $ibuPerson = World::personId($this->ibu);
        $anakPerson = World::personId($this->anak);
        $ayahPerson = World::personId($this->ayah);
        $this->app->instance(Notifier::class, $notifier = new FakeNotifier);

        // 1. Ayah membuat acara kalender liburan dan mengundang Ibu dan Anak.
        $this->actingAs($this->ayah)->post('/calendar/events', [
            'kind' => 'event', 'title' => 'Liburan Bali', 'starts_at' => '2026-12-20T08:00', 'ends_at' => '2026-12-27T20:00', 'timezone' => 'Asia/Jakarta',
            'location' => 'Sanur, Bali', 'participants' => [$ibuPerson, $anakPerson], 'visible_to_children' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $event = Event::query()->where('household_id', $h)->where('title', 'Liburan Bali')->firstOrFail();
        $this->assertSame(2, DB::table('event_participants')->where('event_id', $event->id)->count(), '2 undangan');
        $this->forgetAuth();
        $this->actingAs($this->ibu)->post('/calendar/events/'.$event->id.'/rsvp', ['rsvp' => 'accepted'])->assertSessionHasNoErrors();
        $this->assertSame('accepted', DB::table('event_participants')->where('event_id', $event->id)->where('person_id', $ibuPerson)->value('rsvp'));
        $this->get('/calendar/events/'.$event->id)->assertOk()->assertSee('Liburan Bali')->assertSee('Sanur');
        $this->get('/notifications')->assertOk();

        // 2. Ayah membuat aktivitas liburan, menautkan acara, dan menambah tempat.
        $this->forgetAuth();
        $this->actingAs($this->ayah)->post('/activities', [
            'title' => 'Liburan Bali 2026', 'kind' => 'vacation', 'description' => 'Liburan akhir tahun', 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-27',
            'status' => 'ongoing', 'participants' => [$ibuPerson, $anakPerson],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $activity = ActivityRecord::query()->where('household_id', $h)->firstOrFail();
        $this->put('/activities/'.$activity->id.'/event', ['event_id' => $event->id])->assertSessionHasNoErrors();
        $this->assertSame($activity->id, DB::table('events')->where('id', $event->id)->value('activity_id'));
        $this->post('/activities/'.$activity->id.'/places', ['name' => 'Pantai Sanur', 'lat' => '-8.6905', 'lng' => '115.2630'])->assertSessionHasNoErrors();

        // 3. Pengeluaran bersama yang ditautkan ke aktivitas: hotel (Ayah) dan makan malam (Ibu); satu transaksi lain tanpa aktivitas.
        $bank = $this->bank($h);
        $this->post('/finance/opening-balance', ['date' => '2026-12-01', 'balances' => [$bank => '50000000']])->assertSessionHasNoErrors();
        $expense = fn (string $desc, string $amount, ?string $activityId, string $date) => [
            'type' => 'expense', 'occurred_on' => $date, 'description' => $desc, 'amount' => $amount, 'from_account_id' => $bank,
            'category_account_id' => $this->acc($h, '5100'), 'activity_id' => $activityId, 'post' => '1',
        ];
        $this->post('/finance/transactions', $expense('Hotel Sanur 7 malam', '7000000', $activity->id, '2026-12-20'))->assertSessionHasNoErrors();
        $this->forgetAuth();
        $this->actingAs($this->ibu)->post('/finance/transactions', $expense('Makan malam seafood', '850000', $activity->id, '2026-12-22'))->assertSessionHasNoErrors();
        $this->post('/finance/transactions', $expense('Belanja dapur rumah', '300000', null, '2026-12-23'))->assertSessionHasNoErrors();
        $this->assertSame(2, DB::table('transactions')->where('activity_id', $activity->id)->count());

        // 4. Persetujuan lokasi: Ibu menyetujui Ayah melihat lokasinya, lalu membagikan lokasi dan mengirim titik.
        $this->post('/location/consents', ['viewer_user_id' => $this->ayah->id, 'scopes' => ['live'], 'duration' => '7', 'consent' => '1'])->assertSessionHasNoErrors();
        $this->post('/location/share', ['precision' => 'exact', 'duration' => '240'])->assertSessionHasNoErrors();
        $this->postJson('/location/ping', ['records' => [['latitude' => -8.6905, 'longitude' => 115.2630, 'accuracy' => 10, 'recorded_at' => now()->toIso8601String()]]])->assertOk();

        // 5. Unggah video liburan ke aktivitas (disk palsu, MIME valid).
        $this->forgetAuth();
        $this->actingAs($this->ayah)->postJson('/gallery', ['files' => [UploadedFile::fake()->createWithContent('pantai-sanur.mp4', $this->mp4())], 'activity_id' => $activity->id])
            ->assertOk()->assertJsonCount(1, 'uploaded');
        $video = MediaAsset::query()->where('household_id', $h)->where('original_name', 'pantai-sanur.mp4')->firstOrFail();
        $this->assertSame('video', $video->type);
        $this->assertSame($activity->id, $video->activity_id);

        // 6. Arsip aktivitas ditutup, lalu laporan akhir HTML menggabungkan peserta, acara, pengeluaran, media, dan tempat.
        $this->put('/activities/'.$activity->id, [
            'title' => 'Liburan Bali 2026', 'kind' => 'vacation', 'description' => 'Liburan akhir tahun', 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-27',
            'status' => 'completed', 'participants' => [$ayahPerson, $ibuPerson, $anakPerson],
        ])->assertSessionHasNoErrors();
        $this->assertSame('completed', $activity->refresh()->status);
        $report = $this->get('/activities/'.$activity->id.'/report');
        $report->assertOk()->assertSee('Liburan Bali 2026')->assertSee('Ayah Liburan')->assertSee('Ibu Liburan')->assertSee('Anak Liburan')
            ->assertSee('Hotel Sanur 7 malam')->assertSee('Makan malam seafood')->assertDontSee('Belanja dapur rumah')
            ->assertSee('7.850.000')->assertSee('pantai-sanur.mp4')->assertSee('Pantai Sanur')->assertSee('Liburan Bali');
        $pdf = $this->get('/activities/'.$activity->id.'/report.pdf');
        $pdf->assertOk();
        $this->assertStringStartsWith('%PDF', (string) $pdf->getContent());
        $this->get('/activities/'.$activity->id)->assertOk()->assertSee('Hotel Sanur 7 malam');

        // 7. Peserta dengan izin: Ibu melihat video (anggota rumah tangga, klasifikasi shared); log akses mencatat.
        $this->forgetAuth();
        $this->actingAs($this->ibu)->get('/gallery/'.$video->id.'/file')->assertOk();
        $this->assertDatabaseHas('file_access_logs', ['file_id' => $video->id, 'action' => 'view']);

        // 8. Pihak luar rumah tangga: tidak dapat membuka media, aktivitas, acara, laporan, maupun lokasi.
        $stranger = World::user('Orang Luar');
        World::household($stranger, ['name' => 'Rumah Orang Luar']);
        $this->forgetAuth();
        $this->actingAs($stranger);
        $this->get('/gallery/'.$video->id.'/file')->assertNotFound();
        $this->get('/gallery/'.$video->id.'/download')->assertNotFound();
        $this->get('/gallery/'.$video->id)->assertNotFound();
        $this->get('/activities/'.$activity->id)->assertNotFound();
        $this->get('/activities/'.$activity->id.'/report')->assertNotFound();
        $this->get('/activities/'.$activity->id.'/report.pdf')->assertNotFound();
        $this->get('/calendar/events/'.$event->id)->assertNotFound();
        $this->get('/finance/transactions')->assertOk()->assertDontSee('Hotel Sanur');
        $this->get('/location/family-data')->assertOk()->assertJsonCount(0, 'data');

        // 9. Anak (peserta tanpa izin keuangan): melihat aktivitas, tetapi TIDAK pengeluaran rumah tangga.
        $this->forgetAuth();
        $this->actingAs($this->anak)->get('/activities/'.$activity->id)->assertOk()->assertSee('Liburan Bali 2026');
        $childReport = $this->get('/activities/'.$activity->id.'/report')->assertOk();
        $childReport->assertDontSee('Hotel Sanur 7 malam')->assertDontSee('Makan malam seafood')->assertDontSee('7.850.000');
        $this->get('/finance')->assertForbidden();
        // Anak tidak melihat lokasi Ibu (tidak ada persetujuan untuknya).
        $this->get('/location/family-data')->assertOk()->assertJsonCount(0, 'data');

        // 10. Ayah melihat lokasi Ibu lewat persetujuan; setelah dicabut, akses berhenti pada request berikutnya.
        $this->forgetAuth();
        $this->actingAs($this->ayah);
        $this->get('/location/family-data')->assertOk()->assertJsonPath('data.0.latitude', -8.6905);
        $permission = LocationPermission::query()->where('subject_user_id', $this->ibu->id)->where('viewer_user_id', $this->ayah->id)->whereNull('revoked_at')->firstOrFail();
        $this->forgetAuth();
        $this->actingAs($this->ibu)->delete('/location/consents/'.$permission->id)->assertSessionHasNoErrors();
        $this->forgetAuth();
        $this->actingAs($this->ayah)->get('/location/family-data')->assertOk()->assertJsonCount(0, 'data');
        $this->get('/location/history?subject='.$this->ibu->id)->assertStatus(403);
    }

    private function bank(string $h): string
    {
        $this->post('/finance/accounts', [
            'code' => '1210', 'name' => 'Bank BCA', 'type' => 'asset', 'parent_id' => $this->acc($h, '1200'), 'is_cash' => '1', 'is_postable' => '1',
        ])->assertSessionHasNoErrors();

        return $this->acc($h, '1210');
    }
}
