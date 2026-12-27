<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use App\Modules\Accounting\Application\BudgetService;
use App\Modules\Accounting\Application\ReconciliationService;
use App\Modules\Accounting\Application\RecurringService;
use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Modules\Planning\Contracts\Notifier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\Feature\Legacy\Fakes\FakeNotifier;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * Lintas-cutting (4): IDOR menyeluruh. Pengguna rumah tangga B (pemilik penuh di rumah tangganya sendiri) memakai ID
 * sumber daya rumah tangga A di SETIAP rute berparameter (web dan API): hasilnya harus 403/404 (atau galat validasi),
 * tidak ada kebocoran isi, dan tidak ada satu baris pun di basis data yang berubah.
 */
final class CrossHouseholdIdorTest extends FeatureTestCase
{
    use ScenarioHelpers;

    private const SECRET = 'RAHASIA-RUMAH-A';

    private User $ownerA;

    private User $memberA;

    private User $ownerB;

    private Household $a;

    private Household $b;

    /** @var array<string, string> */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('media_test');
        config(['filesystems.media_disk' => 'media_test']);
        $this->app->instance(Notifier::class, new FakeNotifier);
        Mail::fake();
    }

    private function seedWorld(): void
    {
        $this->ownerA = World::user('Pemilik A');
        $this->a = World::household($this->ownerA, ['name' => 'Rumah A '.self::SECRET]);
        $this->memberA = World::member($this->a, $this->ownerA, 'member', 'Anggota A');
        $h = $this->a->id;
        $s = self::SECRET;
        $memberPerson = World::personId($this->memberA);
        $ownerPerson = World::personId($this->ownerA);
        $jpeg = (function () {
            $im = imagecreatetruecolor(20, 20);
            ob_start();
            imagejpeg($im);

            return (string) ob_get_clean();
        })();

        $this->actingAs($this->ownerA);
        // Keuangan
        $this->post('/finance/accounts', ['code' => '1210', 'name' => 'Bank '.$s, 'type' => 'asset', 'parent_id' => $this->acc($h, '1200'), 'is_cash' => '1', 'is_postable' => '1'])->assertSessionHasNoErrors();
        $bank = $this->acc($h, '1210');
        $this->ids['account'] = $bank;
        $this->post('/finance/opening-balance', ['date' => '2026-03-01', 'balances' => [$bank => '9000000']])->assertSessionHasNoErrors();
        $this->post('/finance/transactions', ['type' => 'expense', 'occurred_on' => '2026-03-02', 'description' => 'TRX posted '.$s, 'amount' => '1000', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h, '5100'), 'post' => '1'])->assertSessionHasNoErrors();
        $this->post('/finance/transactions', ['type' => 'expense', 'occurred_on' => '2026-03-03', 'description' => 'TRX draf '.$s, 'amount' => '2000', 'from_account_id' => $bank, 'category_account_id' => $this->acc($h, '5100'), 'notes' => $s])->assertSessionHasNoErrors();
        $this->ids['transaction'] = (string) DB::table('transactions')->where('description', 'TRX draf '.$s)->value('id');
        $this->post('/finance/transactions/'.$this->ids['transaction'].'/attachments', ['file' => UploadedFile::fake()->createWithContent('struk.pdf', "%PDF-1.4\n% x\n%%EOF\n")])->assertSessionHasNoErrors();
        $this->ids['attachment'] = (string) DB::table('transaction_attachments')->value('id');
        $this->post('/finance/counterparties', ['name' => 'Toko '.$s, 'type' => 'vendor'])->assertSessionHasNoErrors();
        $this->ids['counterparty'] = (string) DB::table('counterparties')->where('household_id', $h)->value('id');
        $this->ids['budget'] = app(BudgetService::class)->set($h, $this->ownerA->id, $this->acc($h, '5100'), 'monthly', '2026-03-01', '500000')->id;
        $this->post('/finance/periods', ['name' => 'Periode '.$s, 'start_date' => '2026-01-01', 'end_date' => '2026-01-31'])->assertSessionHasNoErrors();
        $this->ids['period'] = (string) DB::table('accounting_periods')->where('household_id', $h)->value('id');
        $this->ids['reconciliation'] = app(ReconciliationService::class)->start($h, $this->ownerA->id, $bank, '2026-03-31', '8000000')->id;
        $this->ids['recurring'] = app(RecurringService::class)->create($h, $this->ownerA->id, [
            'name' => 'Langganan '.$s, 'type' => 'expense', 'frequency' => 'monthly', 'interval_n' => 1, 'start_date' => '2026-04-01', 'amount' => '50000',
            'from_account_id' => $bank, 'category_account_id' => $this->acc($h, '5100'), 'description' => 'Langganan '.$s,
        ])->id;
        // Aset
        $electronics = (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id');
        $this->post('/assets', ['name' => 'ASET '.$s, 'category_id' => $electronics, 'acquisition_date' => '2026-03-04', 'acquisition_cost' => '3000000', 'useful_life_months' => 36, 'payment_account_id' => $bank, 'serial_number' => 'SN-'.$s])->assertSessionHasNoErrors();
        $this->ids['asset_asset'] = (string) DB::table('assets')->where('household_id', $h)->value('id');
        $this->post('/assets/categories', ['name' => 'Kategori '.$s, 'default_useful_life_months' => 12])->assertSessionHasNoErrors();
        $this->ids['category'] = (string) DB::table('asset_categories')->where('household_id', $h)->value('id');
        // Kalender
        $this->post('/calendar/calendars', ['name' => 'Kalender '.$s, 'color' => '#112233', 'scope' => 'personal', 'visibility' => 'private'])->assertSessionHasNoErrors();
        $this->ids['calendar'] = (string) DB::table('calendars')->where('household_id', $h)->where('name', 'Kalender '.$s)->value('id');
        $this->post('/calendar/events', ['kind' => 'event', 'title' => 'ACARA '.$s, 'starts_at' => '2026-12-01T10:00', 'ends_at' => '2026-12-01T11:00', 'timezone' => 'Asia/Jakarta', 'participants' => [$memberPerson]])->assertSessionHasNoErrors();
        $this->ids['event'] = (string) DB::table('events')->where('household_id', $h)->where('title', 'ACARA '.$s)->value('id');
        $this->post('/calendar/reminders', ['title' => 'Pengingat '.$s, 'remind_at' => now('Asia/Jakarta')->addDays(30)->format('Y-m-d\T09:00'), 'channel' => 'in_app'])->assertSessionHasNoErrors();
        $this->ids['reminder'] = (string) DB::table('reminders')->where('user_id', $this->ownerA->id)->value('id');
        $this->ids['notification'] = (string) (DB::table('notifications')->where('user_id', $this->memberA->id)->value('id') ?? (string) Str::uuid7());
        // Obrolan
        $this->ids['conversation'] = (string) DB::table('conversations')->where('household_id', $h)->value('id');
        $this->postJson('/chat/'.$this->ids['conversation'].'/messages', ['body' => 'PESAN '.$s])->assertCreated();
        $this->ids['message'] = (string) DB::table('messages')->where('conversation_id', $this->ids['conversation'])->value('id');
        $this->post('/notes', ['title' => 'Catatan '.$s, 'body' => 'Isi '.$s, 'personal' => '1'])->assertSessionHasNoErrors();
        $this->ids['note'] = (string) DB::table('private_notes')->where('created_by_user_id', $this->ownerA->id)->value('id');
        $this->post('/notes/'.$this->ids['note'].'/shares', ['user_id' => $this->memberA->id])->assertSessionHasNoErrors();
        // Legacy
        $this->post('/documents', ['title' => 'Dokumen '.$s, 'category' => 'legal', 'classification' => 'shared', 'file' => UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n% ".$s."\n%%EOF\n")])->assertSessionHasNoErrors();
        $this->ids['document'] = (string) DB::table('documents')->where('household_id', $h)->value('id');
        $this->ids['version'] = (string) DB::table('document_versions')->where('document_id', $this->ids['document'])->value('id');
        $this->post('/documents/'.$this->ids['document'].'/shares', ['user_id' => $this->memberA->id])->assertSessionHasNoErrors();
        $this->ids['policy'] = (string) DB::table('data_sharing_policies')->where('resource_type', 'document')->value('id');
        $this->post('/will', ['title' => 'Wasiat '.$s, 'content' => 'Isi wasiat '.$s, 'personal' => '1'])->assertSessionHasNoErrors();
        $this->ids['will'] = (string) DB::table('wills')->value('id');
        $this->post('/legacy/contacts', ['email' => $this->memberA->email, 'role' => 'emergency', 'activation_policy' => 'manual_approval', 'waiting_period_days' => 3, 'access_days' => 7, 'scope' => 'all'])->assertSessionHasNoErrors();
        $this->ids['contact'] = (string) DB::table('legacy_contacts')->value('id');
        $this->forgetAuth();
        $this->actingAs($this->memberA)->post('/legacy/requests', ['contact_id' => $this->ids['contact'], 'reason' => 'Alasan darurat '.$s.' cukup panjang'])->assertSessionHasNoErrors();
        $this->ids['emergency'] = (string) DB::table('emergency_access_requests')->value('id');
        $this->forgetAuth();
        $this->actingAs($this->ownerA);
        // Media & aktivitas
        $this->postJson('/gallery', ['file' => UploadedFile::fake()->createWithContent('MEDIA-'.$s.'.jpg', $jpeg)])->assertOk();
        $this->ids['media'] = (string) DB::table('media_assets')->where('household_id', $h)->value('id');
        $this->post('/gallery/albums', ['name' => 'Album '.$s])->assertSessionHasNoErrors();
        $this->ids['album'] = (string) DB::table('albums')->where('household_id', $h)->value('id');
        $this->post('/gallery/'.$this->ids['media'].'/share', ['person_id' => $memberPerson])->assertSessionHasNoErrors();
        $this->ids['share'] = (string) DB::table('data_sharing_policies')->where('resource_type', 'media_asset')->value('id');
        $this->post('/activities', ['title' => 'AKTIVITAS '.$s, 'kind' => 'event', 'starts_on' => '2026-03-10', 'status' => 'planned', 'participants' => [$memberPerson]])->assertSessionHasNoErrors();
        $this->ids['activity'] = (string) DB::table('activity_records')->where('household_id', $h)->value('id');
        $this->post('/activities/'.$this->ids['activity'].'/places', ['name' => 'Tempat '.$s])->assertSessionHasNoErrors();
        $this->ids['place'] = (string) DB::table('activity_places')->value('id');
        // Keluarga
        $this->ids['person'] = $memberPerson;
        $this->post('/family/relationships', ['from_person_id' => $ownerPerson, 'to_person_id' => $memberPerson, 'relationship_type_id' => (string) DB::table('relationship_types')->where('key', 'spouse')->value('id'), 'notes' => $s])->assertSessionHasNoErrors();
        $this->ids['relationship'] = (string) DB::table('relationships')->value('id');
        $this->ids['member'] = (string) DB::table('household_members')->where('household_id', $h)->where('person_id', $memberPerson)->value('id');
        $this->post('/household/invitations', ['email' => 'calon@example.test', 'role_key' => 'member'])->assertSessionHasNoErrors();
        $this->ids['invitation'] = (string) DB::table('household_invitations')->where('household_id', $h)->value('id');
        // Lokasi
        $this->post('/location/consents', ['viewer_user_id' => $this->memberA->id, 'scopes' => ['live'], 'duration' => '7', 'consent' => '1'])->assertSessionHasNoErrors();
        $this->ids['permission'] = (string) DB::table('location_permissions')->value('id');
        $this->post('/location/sos', ['latitude' => -6.1, 'longitude' => 106.8, 'message' => 'SOS '.$s])->assertSessionHasNoErrors();
        $this->ids['incident'] = (string) DB::table('emergency_incidents')->value('id');
        $this->post('/reports/saved', ['name' => 'Laporan '.$s, 'report_key' => 'finance.balance-sheet', 'parameters' => '', 'visibility' => 'household'])->assertSessionHasNoErrors();
        $this->ids['definition'] = (string) DB::table('report_definitions')->value('id');
        $this->post('/gallery/storage', ['name' => 'R2 '.$s, 'kind' => 's3', 'key' => 'AKIA-'.$s, 'secret' => 'SECRET-'.$s, 'bucket' => 'arsip', 'region' => 'auto', 'endpoint' => 'https://acct.r2.cloudflarestorage.com'])->assertSessionHasNoErrors();
        $this->ids['provider'] = (string) DB::table('storage_providers')->where('household_id', $h)->value('id');
        $this->post('/finance/import', ['file' => UploadedFile::fake()->createWithContent('bank.csv', "Tanggal,Keterangan,Jumlah\n2026-03-01,Gaji ".$s.",1000\n")]);
        $this->ids['batch'] = (string) DB::table('import_batches')->where('household_id', $h)->value('id');
        $this->ids['job'] = (string) Str::uuid7();
        DB::table('upload_jobs')->insert(['id' => $this->ids['job'], 'household_id' => $h, 'media_asset_id' => $this->ids['media'], 'user_id' => $this->ownerA->id, 'status' => 'failed', 'last_error' => $s, 'created_at' => now(), 'updated_at' => now()]);
        $this->ids['link'] = (string) Str::uuid7();
        DB::table('media_external_links')->insert(['id' => $this->ids['link'], 'household_id' => $h, 'activity_id' => $this->ids['activity'], 'provider' => 'youtube', 'external_id' => 'abc123', 'url' => 'https://youtube.com/watch?v=abc123', 'privacy' => 'private', 'status' => 'live', 'title' => 'Siaran '.$s, 'created_by_user_id' => $this->ownerA->id, 'created_at' => now(), 'updated_at' => now()]);
        $this->forgetAuth();

        foreach ($this->ids as $key => $value) {
            $this->assertNotSame('', $value, "fixture {$key} tidak terbentuk");
        }
        // Rumah tangga B: pemilik penuh, dengan datanya sendiri (agar B punya konteks dan akses penuh).
        $this->ownerB = World::user('Pemilik B');
        $this->b = World::household($this->ownerB, ['name' => 'Rumah B']);
        $this->actingAs($this->ownerB)->post('/finance/accounts', ['code' => '1210', 'name' => 'Bank B', 'type' => 'asset', 'parent_id' => $this->acc($this->b->id, '1200'), 'is_cash' => '1', 'is_postable' => '1']);
        $this->forgetAuth();
    }

    /** Sidik jari seluruh tabel (selain log append-only) untuk mendeteksi perubahan sekecil apa pun. */
    private function snapshot(): array
    {
        $skip = ['audit_logs', 'file_access_logs', 'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'migrations', 'emergency_access_events', 'personal_access_tokens', 'sessions', 'devices'];
        $out = [];
        foreach (DB::select("select tablename from pg_tables where schemaname = 'public' order by tablename") as $t) {
            if (in_array($t->tablename, $skip, true)) {
                continue;
            }
            $out[$t->tablename] = DB::selectOne('select md5(coalesce(string_agg(x::text, \'\' order by x::text), \'\')) as h from "'.$t->tablename.'" x')->h;
        }

        return $out;
    }

    private function resolveParam(string $uri, string $param): ?string
    {
        return match ($param) {
            'asset' => str_contains($uri, 'gallery') || str_contains($uri, '/media/') ? $this->ids['media'] : $this->ids['asset_asset'],
            'person' => $this->ids['person'],
            'transaction', 'account', 'attachment', 'counterparty', 'budget', 'period', 'reconciliation', 'recurring', 'category', 'calendar', 'event', 'reminder',
            'notification', 'conversation', 'message', 'note', 'document', 'version', 'will', 'album', 'activity', 'place', 'relationship', 'member', 'invitation',
            'permission', 'incident', 'definition', 'provider', 'batch', 'job', 'link' => $this->ids[$param] ?? null,
            'policy' => $this->ids['policy'],
            'share' => $this->ids['share'],
            'contact' => $this->ids['contact'],
            'emergency' => $this->ids['emergency'],
            default => null,
        };
    }

    /** @return list<array{string, string, string}> [method, uri, nama-rute] seluruh rute web/API berparameter yang dapat diisi ID rumah tangga A */
    private function routes(): array
    {
        $out = [];
        // reference/: data acuan global dan publik (bukan resource rumah tangga); aksesnya diuji di ReferenceAccessTest.
        $skipPrefix = ['invitations/', 'email/', 'reset-password', 'auth/', 'api/v1/auth', 'storage', 'settings/', 'two-factor', 'sanctum', 'reference/', 'api/v1/reference/'];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! str_contains($uri, '{')) {
                continue;
            }
            foreach ($skipPrefix as $p) {
                if (str_starts_with($uri, $p)) {
                    continue 2;
                }
            }
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $out[] = [$method, $uri, (string) $route->getName()];
            }
        }

        return $out;
    }

    public function test_idor_menyeluruh_semua_rute_berparameter(): void
    {
        $this->seedWorld();
        $before = $this->snapshot();
        $this->actingAs($this->ownerB)->withSession(['household_id' => $this->b->id]);

        $failures = [];
        $tested = 0;
        $untested = [];
        $payload = fn () => [
            'name' => 'x', 'title' => 'x', 'body' => 'x', 'description' => 'x', 'amount' => '1', 'date' => '2026-03-01', 'occurred_on' => '2026-03-01', 'end_date' => '2026-03-31',
            'start_date' => '2026-03-01', 'reason' => 'alasan serangan IDOR cukup panjang', 'role_key' => 'child', 'user_id' => $this->ownerB->id, 'person_id' => World::personId($this->ownerB),
            'rsvp' => 'accepted', 'caption' => 'x', 'classification' => 'shared', 'event_id' => null, 'asset_id' => $this->ids['media'], 'file' => UploadedFile::fake()->createWithContent('x.pdf', "%PDF-1.4\n%%EOF\n"),
            'content' => 'x', 'disposed_on' => '2026-03-02', 'proceeds' => '1', 'valued_on' => '2026-03-02', 'type' => 'market', 'performed_on' => '2026-03-02', 'cost' => '1', 'end_date_' => '2026-03-31',
        ];
        foreach ($this->routes() as [$method, $uri, $name]) {
            preg_match_all('/\{([a-z_]+)\??\}/', $uri, $m);
            $url = $uri;
            $ok = true;
            foreach ($m[1] as $param) {
                $value = $this->resolveParam($uri, $param);
                if ($value === null) {
                    $ok = false;
                    break;
                }
                $url = preg_replace('/\{'.$param.'\??\}/', $value, $url, 1);
            }
            if (! $ok) {
                $untested[] = "{$method} /{$uri}";

                continue;
            }
            $tested++;
            $this->forgetAuth();
            $this->actingAs($this->ownerB)->withSession(['household_id' => $this->b->id]);
            $isApi = str_starts_with($uri, 'api/');
            if ($isApi) {
                $this->forgetAuth();
                Sanctum::actingAs($this->ownerB, ['*']);
            }
            $headers = $isApi ? ['X-Household-Id' => $this->b->id, 'Accept' => 'application/json'] : ['Accept' => 'text/html'];
            $response = $this->call($method, '/'.$url, $method === 'GET' || $method === 'DELETE' ? [] : $payload(), [], [], $this->transformHeadersToServerVars($headers));
            $status = $response->getStatusCode();
            $body = $response->baseResponse instanceof StreamedResponse || $response->baseResponse instanceof BinaryFileResponse ? '' : (string) $response->getContent();
            if ($status >= 500) {
                $failures[] = "{$method} /{$url} ({$name}) → {$status} galat server: ".mb_substr((string) $response->exception?->getMessage(), 0, 100);
            } elseif ($status === 200 && $method === 'GET' && ! in_array($name, ['gallery.albums.show'], true)) {
                $failures[] = "{$method} /{$url} ({$name}) → 200 (seharusnya 403/404)";
            } elseif (str_contains($body, self::SECRET)) {
                $failures[] = "{$method} /{$url} ({$name}) → {$status} membocorkan isi rumah tangga A";
            } elseif ($status >= 200 && $status < 300) {
                $failures[] = "{$method} /{$url} ({$name}) → {$status} sukses untuk pengguna rumah tangga lain";
            }
        }

        $this->assertGreaterThan(140, $tested, 'seharusnya semua rute berparameter yang dapat diisi diuji');
        $this->assertSame([], $untested, 'rute berparameter tanpa data seed: '.implode(', ', $untested));
        $after = $this->snapshot();
        $changed = array_keys(array_filter($after, fn ($hash, $table) => $hash !== $before[$table], ARRAY_FILTER_USE_BOTH));
        $this->assertSame([], $failures, "IDOR/kebocoran:\n".implode("\n", $failures));
        $this->assertSame([], $changed, 'Tabel berubah oleh pengguna rumah tangga lain: '.implode(', ', $changed));
    }

    public function test_sesi_atau_header_yang_menunjuk_rumah_tangga_orang_lain_ditolak(): void
    {
        $this->seedWorld();
        $tx = $this->ids['transaction'];
        $web = ['/finance', '/finance/transactions', '/finance/transactions/'.$tx, '/finance/reports/balance-sheet', '/assets', '/assets/'.$this->ids['asset_asset'], '/calendar', '/gallery', '/chat', '/activities', '/documents', '/location', '/household', '/family', '/reports', '/search?q=RAHASIA'];
        foreach ($web as $url) {
            $this->forgetAuth();
            $body = (string) $this->actingAs($this->ownerB)->withSession(['household_id' => $this->a->id])->get($url)->getContent();
            $this->assertStringNotContainsString(self::SECRET, $body, "GET {$url} dengan sesi rumah tangga A membocorkan data");
        }
        $this->forgetAuth();
        $this->actingAs($this->ownerB)->post('/households/switch', ['household_id' => $this->a->id])->assertForbidden();
        foreach (['/api/v1/finance/transactions', '/api/v1/finance/transactions/'.$tx, '/api/v1/finance/accounts', '/api/v1/assets', '/api/v1/assets/'.$this->ids['asset_asset'], '/api/v1/location/family'] as $url) {
            $this->forgetAuth();
            Sanctum::actingAs($this->ownerB, ['*']);
            $response = $this->getJson($url, ['X-Household-Id' => $this->a->id]);
            $this->assertContains($response->getStatusCode(), [403, 404], "API {$url} dengan header rumah tangga A harus ditolak");
            $this->assertStringNotContainsString(self::SECRET, (string) $response->getContent());
        }
        $this->forgetAuth();
        Sanctum::actingAs($this->ownerB, ['*']);
        $this->postJson('/api/v1/finance/transactions', ['type' => 'expense', 'occurred_on' => '2026-03-05', 'description' => 'Serangan', 'amount' => '1', 'from_account_id' => $this->ids['account'], 'category_account_id' => $this->acc($this->a->id, '5100'), 'post' => true], ['X-Household-Id' => $this->a->id])->assertForbidden();
        // Rumah tangga B sendiri, tetapi akun/kategori milik A di payload: ditolak (akun bukan milik rumah tangga aktif).
        $this->forgetAuth();
        Sanctum::actingAs($this->ownerB, ['*']);
        $bankB = $this->acc($this->b->id, '1210');
        $response = $this->postJson('/api/v1/finance/transactions', ['type' => 'expense', 'occurred_on' => '2026-03-05', 'description' => 'Akun silang', 'amount' => '1', 'from_account_id' => $this->ids['account'], 'category_account_id' => $this->acc($this->b->id, '5100'), 'post' => true], ['X-Household-Id' => $this->b->id]);
        $this->assertGreaterThanOrEqual(400, $response->getStatusCode());
        $this->assertSame(0, DB::table('transactions')->where('description', 'Akun silang')->count());
        $this->assertNotSame('', $bankB);
        $assetPayload = ['name' => 'Aset silang', 'category_id' => (string) DB::table('asset_categories')->whereNull('household_id')->where('key', 'electronics')->value('id'), 'acquisition_date' => '2026-03-06', 'acquisition_cost' => '1000', 'useful_life_months' => 12, 'payment_account_id' => $this->ids['account']];
        $this->assertGreaterThanOrEqual(400, $this->postJson('/api/v1/assets', $assetPayload, ['X-Household-Id' => $this->b->id])->getStatusCode());
        $this->assertSame(0, DB::table('assets')->where('name', 'Aset silang')->count());
        // Orang tua/peserta lintas rumah tangga: aktivitas & acara rumah tangga B tidak boleh menautkan media/acara/peserta milik A.
        $this->forgetAuth();
        $this->actingAs($this->ownerB)->withSession(['household_id' => $this->b->id]);
        $this->post('/activities', ['title' => 'Aktivitas B', 'kind' => 'event', 'starts_on' => '2026-03-10', 'status' => 'planned', 'participants' => [World::personId($this->memberA)]])->assertSessionHasErrors();
        $this->post('/calendar/events', ['kind' => 'event', 'title' => 'Acara B', 'starts_at' => '2026-12-01T10:00', 'timezone' => 'Asia/Jakarta', 'participants' => [World::personId($this->memberA)]]);
        $this->assertSame(0, DB::table('event_participants')->where('person_id', World::personId($this->memberA))->whereIn('event_id', DB::table('events')->where('household_id', $this->b->id)->pluck('id'))->count(), 'peserta dari rumah tangga lain tidak boleh ditambahkan');
        $this->post('/activities', ['title' => 'Aktivitas B2', 'kind' => 'event', 'starts_on' => '2026-03-10', 'status' => 'planned'])->assertSessionHasNoErrors();
        $activityB = (string) DB::table('activity_records')->where('title', 'Aktivitas B2')->value('id');
        $this->post('/activities/'.$activityB.'/media', ['asset_id' => $this->ids['media']])->assertStatus(404);
        $this->put('/activities/'.$activityB.'/event', ['event_id' => $this->ids['event']])->assertSessionHasErrors();
        $this->assertNotSame($activityB, DB::table('media_assets')->where('id', $this->ids['media'])->value('activity_id'));
        $this->assertNotSame($activityB, DB::table('events')->where('id', $this->ids['event'])->value('activity_id'));
    }
}
