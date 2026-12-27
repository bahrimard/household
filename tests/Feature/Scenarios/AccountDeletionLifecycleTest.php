<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use App\Modules\Accounting\Application\ReportService;
use App\Modules\Family\Models\Household;
use App\Modules\Identity\Application\AccountLifecycle;
use App\Modules\Identity\Models\User;
use App\Modules\Planning\Contracts\Notifier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Legacy\Fakes\FakeNotifier;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * Lintas-cutting (1): siklus penghapusan akun. Pengguna mengisi data di SEMUA modul lewat HTTP; setelah akun dianonimkan
 * tidak boleh tersisa nama/email/telepon/catatan pribadinya di tabel mana pun, sementara jurnal dan data keuangan tetap utuh.
 */
final class AccountDeletionLifecycleTest extends FeatureTestCase
{
    use ScenarioHelpers;

    private const NAME = 'Sari Penghapusan';

    private const EMAIL = 'sari.penghapusan@example.test';

    private const PHONE = '+6281299887766';

    /** Penanda unik di setiap kolom teks bebas yang ditulis pengguna. */
    private const TOKENS = ['Penghapusan', 'penghapusan@', '81299887766', 'ZQ-'];

    private User $owner;

    private User $sari;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('media_test');
        config(['filesystems.media_disk' => 'media_test']);
        $this->app->instance(Notifier::class, new FakeNotifier);
    }

    /** @return array<string, list<string>> tabel => kolom yang memuat salah satu penanda */
    private function scan(array $tokens = self::TOKENS): array
    {
        $hits = [];
        $columns = DB::select("select table_name, column_name from information_schema.columns where table_schema = 'public'
            and data_type in ('text','character varying','json','jsonb') and table_name not in ('migrations') order by table_name, ordinal_position");
        foreach ($columns as $c) {
            foreach ($tokens as $token) {
                $count = DB::table($c->table_name)->whereRaw('"'.$c->column_name.'"::text ILIKE ?', ['%'.$token.'%'])->count();
                if ($count > 0) {
                    $hits[$c->table_name.'.'.$c->column_name][] = $token.'×'.$count;
                }
            }
        }
        ksort($hits);

        return $hits;
    }

    public function test_setelah_anonimisasi_tidak_ada_data_pribadi_tersisa_dan_pembukuan_utuh(): void
    {
        Mail::fake();
        $this->owner = World::user('Pemilik Rumah Tangga');
        $this->household = World::household($this->owner);
        $h = $this->household->id;

        // Sari diundang lewat email (undangan menyimpan emailnya), mendaftar, dan menerima.
        $this->actingAs($this->owner)->post('/household/invitations', ['email' => self::EMAIL, 'role_key' => 'owner'])->assertSessionHasNoErrors();
        $token = $this->invitationTokenSentTo(self::EMAIL);
        $this->forgetAuth();
        $this->sari = World::user(self::NAME, self::EMAIL);
        DB::table('users')->where('id', $this->sari->id)->update(['phone' => self::PHONE]);
        $this->actingAs($this->sari)->post('/invitations/'.$token.'/accept')->assertSessionHasNoErrors();
        $sariPerson = World::personId($this->sari);

        // Keuangan: rekening, transaksi draf & posted bercatatan, lawan transaksi, lampiran.
        $this->post('/finance/accounts', ['code' => '1210', 'name' => 'Bank BCA', 'type' => 'asset', 'parent_id' => $this->acc($h, '1200'), 'is_cash' => '1', 'is_postable' => '1'])->assertSessionHasNoErrors();
        $bank = $this->acc($h, '1210');
        $this->post('/finance/opening-balance', ['date' => '2026-03-01', 'balances' => [$bank => '10000000']])->assertSessionHasNoErrors();
        $this->post('/finance/transactions', [
            'type' => 'expense', 'occurred_on' => '2026-03-02', 'description' => 'Belanja bulanan', 'amount' => '500000', 'from_account_id' => $bank,
            'category_account_id' => $this->acc($h, '5100'), 'notes' => 'ZQ-catatan-posted', 'post' => '1',
        ])->assertSessionHasNoErrors();
        $this->post('/finance/transactions', [
            'type' => 'expense', 'occurred_on' => '2026-03-03', 'description' => 'Draf pengeluaran', 'amount' => '100000', 'from_account_id' => $bank,
            'category_account_id' => $this->acc($h, '5100'), 'notes' => 'ZQ-catatan-draf',
        ])->assertSessionHasNoErrors();
        $draftId = (string) DB::table('transactions')->where('description', 'Draf pengeluaran')->value('id');
        $this->post('/finance/transactions/'.$draftId.'/attachments', ['file' => UploadedFile::fake()->createWithContent('struk-ZQ-sari.pdf', "%PDF-1.4\n% x\n%%EOF\n")])->assertSessionHasNoErrors();
        $this->post('/finance/counterparties', ['name' => 'Toko Langganan', 'type' => 'vendor', 'phone' => '0811', 'notes' => 'ZQ-catatan-lawan'])->assertSessionHasNoErrors();

        // Aset pribadi bercatatan.
        $this->post('/assets', [
            'name' => 'Kamera Pribadi', 'category_id' => (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id'),
            'acquisition_date' => '2026-03-04', 'acquisition_cost' => '3000000', 'useful_life_months' => 36, 'payment_account_id' => $bank,
            'serial_number' => 'ZQ-SERI-1', 'description' => 'ZQ-deskripsi-aset', 'notes' => 'ZQ-catatan-aset', 'location' => 'ZQ-lemari', 'classification' => 'private', 'owner_percent' => [$sariPerson => '100'],
        ])->assertSessionHasNoErrors();
        $assetId = (string) DB::table('assets')->where('name', 'Kamera Pribadi')->value('id');
        $this->post('/assets/'.$assetId.'/valuations', ['valued_on' => '2026-03-05', 'type' => 'market', 'amount' => '2500000', 'source' => 'ZQ-sumber', 'notes' => 'ZQ-catatan-valuasi'])->assertSessionHasNoErrors();
        $this->post('/assets/'.$assetId.'/maintenance', ['performed_on' => '2026-03-06', 'description' => 'Servis', 'cost' => '0', 'vendor' => 'ZQ-vendor'])->assertSessionHasNoErrors();

        // Keluarga: catatan person, relasi, anak yang dibuatnya.
        $this->put('/family/persons/'.$sariPerson, ['full_name' => self::NAME, 'nickname' => 'Sari-ZQ', 'birth_date' => '1990-01-01', 'gender' => 'female', 'notes' => 'ZQ-catatan-person'])->assertSessionHasNoErrors();
        $this->post('/family/persons', ['full_name' => 'Anak Tanpa Akun', 'add_to_household' => '1', 'role_key' => 'child', 'notes' => 'ZQ-catatan-anak'])->assertSessionHasNoErrors();
        $kid = (string) DB::table('persons')->where('full_name', 'Anak Tanpa Akun')->value('id');
        $this->post('/family/relationships', [
            'from_person_id' => $sariPerson, 'to_person_id' => $kid, 'relationship_type_id' => (string) DB::table('relationship_types')->where('key', 'biological_parent')->value('id'), 'notes' => 'ZQ-catatan-relasi',
        ])->assertSessionHasNoErrors();

        // Komunikasi: pesan, catatan rahasia.
        $conversation = (string) DB::table('conversations')->where('household_id', $h)->value('id');
        $this->postJson('/chat/'.$conversation.'/messages', ['body' => 'ZQ-pesan-chat dari Sari'])->assertCreated();
        $this->post('/notes', ['title' => 'ZQ-judul-catatan', 'body' => 'ZQ-isi-catatan', 'personal' => '1'])->assertSessionHasNoErrors();

        // Kalender: kalender pribadi, acara, pengingat.
        $this->post('/calendar/calendars', ['name' => 'ZQ-kalender', 'color' => '#336699', 'scope' => 'personal', 'visibility' => 'private'])->assertSessionHasNoErrors();
        $this->post('/calendar/events', ['kind' => 'event', 'title' => 'ZQ-acara', 'description' => 'ZQ-deskripsi-acara', 'location' => 'ZQ-lokasi-acara', 'starts_at' => '2026-12-01T10:00', 'ends_at' => '2026-12-01T11:00', 'timezone' => 'Asia/Jakarta'])->assertSessionHasNoErrors();
        $this->post('/calendar/reminders', ['title' => 'ZQ-pengingat', 'remind_at' => now('Asia/Jakarta')->addDays(30)->format('Y-m-d\T09:00'), 'channel' => 'in_app'])->assertSessionHasNoErrors();

        // Media: foto dengan keterangan.
        $jpeg = (function () {
            $im = imagecreatetruecolor(20, 20);
            ob_start();
            imagejpeg($im);

            return (string) ob_get_clean();
        })();
        $this->postJson('/gallery', ['file' => UploadedFile::fake()->createWithContent('foto-ZQ-sari.jpg', $jpeg)])->assertOk();
        $assetMedia = (string) DB::table('media_assets')->where('household_id', $h)->value('id');
        $this->put('/gallery/'.$assetMedia, ['caption' => 'ZQ-keterangan-foto', 'classification' => 'private'])->assertSessionHasNoErrors();
        $this->post('/activities', ['title' => 'Aktivitas Sari', 'kind' => 'event', 'description' => 'ZQ-aktivitas-deskripsi', 'starts_on' => '2026-03-10', 'status' => 'planned'])->assertSessionHasNoErrors();

        // Legacy: dokumen, wasiat (hanya pemilik rumah tangga boleh membuat wasiat; Sari dokumen saja), kontak.
        $this->post('/documents', ['title' => 'ZQ-dokumen-pribadi', 'category' => 'identity', 'personal' => '1', 'file' => UploadedFile::fake()->createWithContent('ktp-ZQ-x.pdf', "%PDF-1.4\n% ZQ-isi\n%%EOF\n")])->assertSessionHasNoErrors();
        $this->post('/legacy/contacts', ['email' => $this->owner->email, 'role' => 'emergency', 'activation_policy' => 'manual_approval', 'waiting_period_days' => 3, 'access_days' => 7, 'scope' => 'all'])->assertSessionHasNoErrors();
        $this->post('/will', ['title' => 'ZQ-wasiat-judul', 'content' => 'ZQ-wasiat-isi', 'personal' => '1', 'beneficiaries' => [['name' => 'ZQ-penerima-warisan', 'share_percent' => '100', 'notes' => 'ZQ-catatan-penerima']]])->assertSessionHasNoErrors();

        // Lokasi: persetujuan, berbagi, titik, SOS.
        $this->post('/location/consents', ['viewer_user_id' => $this->owner->id, 'scopes' => ['live', 'emergency'], 'duration' => '7', 'consent' => '1'])->assertSessionHasNoErrors();
        $this->post('/location/share', ['precision' => 'exact', 'duration' => '240', 'save_history' => '1'])->assertSessionHasNoErrors();
        $this->postJson('/location/ping', ['records' => [['latitude' => -6.2, 'longitude' => 106.8, 'accuracy' => 10, 'recorded_at' => now()->toIso8601String()]]])->assertOk();
        $this->post('/location/sos', ['latitude' => -6.2, 'longitude' => 106.8, 'message' => 'ZQ-pesan-sos'])->assertSessionHasNoErrors();

        // Laporan tersimpan + token API + perangkat.
        $this->post('/reports/saved', ['name' => 'ZQ-laporan-saya', 'report_key' => 'finance.balance-sheet', 'parameters' => '', 'visibility' => 'personal'])->assertSessionHasNoErrors();
        $this->sari->createToken('ZQ-token-sari');
        $this->assertGreaterThan(0, DB::table('personal_access_tokens')->where('tokenable_id', $this->sari->id)->count());

        $this->forgetAuth();
        $this->post('/forgot-password', ['email' => self::EMAIL]);
        $this->actingAs($this->sari);
        $this->assertSame(1, DB::table('password_reset_tokens')->count(), 'fixture: ada permintaan reset kata sandi');
        // Pembanding keuangan sebelum anonimisasi.
        $bsBefore = app(ReportService::class)->balanceSheet($h, '2026-12-31');
        $journalLinesBefore = DB::table('journal_lines')->where('household_id', $h)->count();
        $journalSumBefore = (string) DB::table('journal_lines')->where('household_id', $h)->sum('debit');
        $this->assertNotEmpty($this->scan(['ZQ-']), 'fixture harus mengisi data pribadi');

        // Penghapusan: permintaan dengan kata sandi → masa tenggang → penjadwal menganonimkan.
        $this->post('/settings/account/delete', ['password' => 'Rahasia-Aman-123'])->assertSessionHasNoErrors();
        $this->assertNotNull(User::query()->find($this->sari->id)->deletion_scheduled_at);
        $this->forgetAuth();
        $this->travel(AccountLifecycle::GRACE_DAYS + 1)->days();
        $this->assertSame(1, app(AccountLifecycle::class)->purgeDue());

        // Identitas (nama, email, telepon) tidak tersisa di tabel mana pun.
        $identity = $this->scan(['Penghapusan', 'penghapusan@', '81299887766']);
        $this->assertSame([], $identity, "Identitas tersisa setelah anonimisasi:\n".json_encode($identity, JSON_PRETTY_PRINT));

        // Teks bebas pribadi (catatan, judul, pesan, dokumen, wasiat, lokasi, token) hilang; yang tersisa hanya konten
        // milik rumah tangga yang memang dipertahankan tanpa pembuat (acara/aktivitas bersama, lawan transaksi, catatan
        // transaksi terposting, catatan person lain yang dibuatnya).
        $retainedByDesign = ['activity_records.description', 'counterparties.notes', 'events.description', 'events.location', 'events.title', 'persons.notes', 'transactions.notes'];
        $leftover = array_diff_key($this->scan(['ZQ-']), array_flip($retainedByDesign));
        $this->assertSame([], $leftover, "Data pribadi tersisa setelah anonimisasi:\n".json_encode($leftover, JSON_PRETTY_PRINT));
        // Catatan person milik akun yang dihapus sendiri hilang (yang tersisa hanya catatan anak yang dibuatnya).
        $this->assertSame(['Anak Tanpa Akun'], DB::table('persons')->whereNotNull('notes')->pluck('full_name')->all());

        // Pembukuan tetap utuh dan seimbang.
        $this->assertSame($journalLinesBefore, DB::table('journal_lines')->where('household_id', $h)->count());
        $this->assertSame($journalSumBefore, (string) DB::table('journal_lines')->where('household_id', $h)->sum('debit'));
        $bsAfter = app(ReportService::class)->balanceSheet($h, '2026-12-31');
        $this->assertSame($bsBefore['total_assets'], $bsAfter['total_assets']);
        $this->assertTrue($bsAfter['balanced']);
        $this->assertSame('deleted', User::query()->find($this->sari->id)->status);
        // Pemilik masih bisa membuka laporan dan halaman anggota tanpa error.
        $this->actingAs($this->owner)->get('/finance/reports/balance-sheet')->assertOk();
        $this->get('/household')->assertOk()->assertDontSee(self::NAME);
        $this->get('/family')->assertOk()->assertDontSee(self::NAME);
        $this->get('/')->assertOk();
    }
}
