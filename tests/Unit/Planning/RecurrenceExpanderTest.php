<?php

declare(strict_types=1);

namespace Tests\Unit\Planning;

use App\Modules\Planning\Domain\Occurrence;
use App\Modules\Planning\Domain\RecurrenceExpander;
use App\Modules\Planning\Domain\RecurrenceRule;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecurrenceExpanderTest extends TestCase
{
    private RecurrenceExpander $expander;

    protected function setUp(): void
    {
        $this->expander = new RecurrenceExpander;
    }

    private function utc(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, 'UTC');
    }

    /**
     * @param  list<string>  $exceptions
     * @return list<Occurrence>
     */
    private function expand(string $rule, string $start, string $end, string $tz, string $from, string $to, array $exceptions = [], bool $allDay = false): array
    {
        return $this->expander->expand(RecurrenceRule::parse($rule), $this->utc($start), $this->utc($end), $tz, $this->utc($from), $this->utc($to), $exceptions, $allDay);
    }

    /**
     * @param  list<Occurrence>  $occurrences
     * @return list<string> tanggal lokal awal kemunculan
     */
    private function dates(array $occurrences): array
    {
        return array_map(fn (Occurrence $o) => $o->originalDate, $occurrences);
    }

    public function test_harian_dengan_count(): void
    {
        $o = $this->expand('FREQ=DAILY;COUNT=5', '2026-01-05 02:00', '2026-01-05 03:00', 'Asia/Jakarta', '2026-01-01 00:00', '2026-12-31 00:00');

        $this->assertSame(['2026-01-05', '2026-01-06', '2026-01-07', '2026-01-08', '2026-01-09'], $this->dates($o));
        $this->assertSame('2026-01-05 02:00:00', $o[0]->startsAt->format('Y-m-d H:i:s'));
        $this->assertSame('2026-01-05 03:00:00', $o[0]->endsAt->format('Y-m-d H:i:s'));
    }

    public function test_harian_dengan_interval_dan_rentang_dipotong(): void
    {
        $o = $this->expand('FREQ=DAILY;INTERVAL=3', '2026-01-01 00:00', '2026-01-01 01:00', 'UTC', '2026-01-08 00:00', '2026-01-20 00:00');

        $this->assertSame(['2026-01-10', '2026-01-13', '2026-01-16', '2026-01-19'], $this->dates($o));
    }

    public function test_mingguan_tanpa_byday_memakai_hari_awal(): void
    {
        // 2026-01-07 adalah hari Rabu.
        $o = $this->expand('FREQ=WEEKLY;COUNT=3', '2026-01-07 10:00', '2026-01-07 11:00', 'UTC', '2026-01-01 00:00', '2026-03-01 00:00');

        $this->assertSame(['2026-01-07', '2026-01-14', '2026-01-21'], $this->dates($o));
    }

    public function test_mingguan_byday_dan_interval_dua_minggu(): void
    {
        // Senin 2026-01-05; setiap 2 minggu pada Sen & Jum.
        $o = $this->expand('FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,FR;COUNT=6', '2026-01-05 01:00', '2026-01-05 02:00', 'UTC', '2026-01-01 00:00', '2026-06-01 00:00');

        $this->assertSame(['2026-01-05', '2026-01-09', '2026-01-19', '2026-01-23', '2026-02-02', '2026-02-06'], $this->dates($o));
    }

    public function test_hari_sebelum_dtstart_pada_minggu_pertama_tidak_dihitung(): void
    {
        // Mulai Rabu 2026-01-07 dengan BYDAY=MO,WE,FR: Senin minggu itu dilewati dan tidak mengurangi COUNT.
        $o = $this->expand('FREQ=WEEKLY;BYDAY=MO,WE,FR;COUNT=4', '2026-01-07 01:00', '2026-01-07 02:00', 'UTC', '2026-01-01 00:00', '2026-06-01 00:00');

        $this->assertSame(['2026-01-07', '2026-01-09', '2026-01-12', '2026-01-14'], $this->dates($o));
    }

    public function test_bulanan_tanggal_31_maju_ke_akhir_bulan_pendek(): void
    {
        $o = $this->expand('FREQ=MONTHLY;COUNT=5', '2026-01-31 03:00', '2026-01-31 04:00', 'Asia/Jakarta', '2026-01-01 00:00', '2027-01-01 00:00');

        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30', '2026-05-31'], $this->dates($o));
    }

    public function test_bulanan_tanggal_29_di_tahun_kabisat(): void
    {
        $o = $this->expand('FREQ=MONTHLY;COUNT=3', '2028-01-29 05:00', '2028-01-29 06:00', 'UTC', '2028-01-01 00:00', '2028-12-31 00:00');

        $this->assertSame(['2028-01-29', '2028-02-29', '2028-03-29'], $this->dates($o));
    }

    public function test_bulanan_byday_urutan_dan_urutan_dari_akhir(): void
    {
        $second = $this->expand('FREQ=MONTHLY;BYDAY=2TU;COUNT=3', '2026-01-13 01:00', '2026-01-13 02:00', 'UTC', '2026-01-01 00:00', '2026-12-31 00:00');
        $this->assertSame(['2026-01-13', '2026-02-10', '2026-03-10'], $this->dates($second));

        $last = $this->expand('FREQ=MONTHLY;BYDAY=-1FR;COUNT=3', '2026-01-30 01:00', '2026-01-30 02:00', 'UTC', '2026-01-01 00:00', '2026-12-31 00:00');
        $this->assertSame(['2026-01-30', '2026-02-27', '2026-03-27'], $this->dates($last));
    }

    public function test_bulanan_byday_urutan_yang_tidak_ada_dilewati(): void
    {
        // Minggu ke-5 hari Senin tidak ada di setiap bulan.
        $o = $this->expand('FREQ=MONTHLY;BYDAY=5MO', '2026-03-30 01:00', '2026-03-30 02:00', 'UTC', '2026-01-01 00:00', '2026-09-01 00:00');

        $this->assertSame(['2026-03-30', '2026-06-29', '2026-08-31'], $this->dates($o));
    }

    public function test_tahunan_29_februari_menjadi_28_pada_tahun_biasa(): void
    {
        $o = $this->expand('FREQ=YEARLY;COUNT=5', '2024-02-29 00:00', '2024-02-29 01:00', 'UTC', '2024-01-01 00:00', '2030-01-01 00:00');

        $this->assertSame(['2024-02-29', '2025-02-28', '2026-02-28', '2027-02-28', '2028-02-29'], $this->dates($o));
    }

    public function test_tahunan_dengan_interval(): void
    {
        $o = $this->expand('FREQ=YEARLY;INTERVAL=2', '2026-06-01 00:00', '2026-06-01 01:00', 'UTC', '2026-01-01 00:00', '2032-01-01 00:00');

        $this->assertSame(['2026-06-01', '2028-06-01', '2030-06-01'], $this->dates($o));
    }

    public function test_count_tetap_menghitung_kemunculan_yang_dikecualikan(): void
    {
        $o = $this->expand('FREQ=DAILY;COUNT=4', '2026-01-01 01:00', '2026-01-01 02:00', 'UTC', '2026-01-01 00:00', '2026-02-01 00:00', ['2026-01-02']);

        $this->assertSame(['2026-01-01', '2026-01-03', '2026-01-04'], $this->dates($o));
    }

    public function test_pengecualian_memakai_tanggal_lokal_bukan_utc(): void
    {
        // 23:00 WIB tanggal 5 = 16:00 UTC tanggal 5; 02:00 WIB tanggal 6 = 19:00 UTC tanggal 5.
        $o = $this->expand('FREQ=DAILY;COUNT=3', '2026-01-05 19:00', '2026-01-05 20:00', 'Asia/Jakarta', '2026-01-01 00:00', '2026-02-01 00:00', ['2026-01-06']);

        // Kemunculan pertama terjadi pada 6 Jan lokal (02:00 WIB) sehingga ia yang dikecualikan.
        $this->assertSame(['2026-01-07', '2026-01-08'], $this->dates($o));
    }

    public function test_until_tanggal_inklusif_sampai_akhir_hari_lokal(): void
    {
        $o = $this->expand('FREQ=DAILY;UNTIL=20260103', '2026-01-01 16:30', '2026-01-01 17:00', 'Asia/Jakarta', '2026-01-01 00:00', '2026-02-01 00:00');

        // 16:30 UTC = 23:30 WIB; kemunculan 3 Jan 23:30 WIB masih termasuk.
        $this->assertSame(['2026-01-01', '2026-01-02', '2026-01-03'], $this->dates($o));
    }

    public function test_until_instan_utc_inklusif(): void
    {
        $o = $this->expand('FREQ=DAILY;UNTIL=20260103T020000Z', '2026-01-01 02:00', '2026-01-01 03:00', 'UTC', '2026-01-01 00:00', '2026-02-01 00:00');

        $this->assertSame(['2026-01-01', '2026-01-02', '2026-01-03'], $this->dates($o));
    }

    public function test_dst_jam_lokal_tetap_dan_instan_utc_bergeser(): void
    {
        // New York: DST mulai 2026-03-08. 09:00 lokal = 14:00 UTC (EST) sebelum, 13:00 UTC (EDT) sesudahnya.
        $o = $this->expand('FREQ=WEEKLY;COUNT=3', '2026-03-01 14:00', '2026-03-01 15:00', 'America/New_York', '2026-03-01 00:00', '2026-04-01 00:00');

        $this->assertSame(['2026-03-01', '2026-03-08', '2026-03-15'], $this->dates($o));
        $this->assertSame('14:00', $o[0]->startsAt->format('H:i'));
        $this->assertSame('13:00', $o[1]->startsAt->format('H:i'), '8 Maret 09:00 sudah setelah pergantian pukul 02:00 (EDT, UTC-4).');
        $this->assertSame('13:00', $o[2]->startsAt->format('H:i'));
        $this->assertSame('2026-03-15 09:00', $o[2]->startsAt->setTimezone('America/New_York')->format('Y-m-d H:i'));
    }

    public function test_dst_akhir_musim_jam_lokal_tetap(): void
    {
        // DST berakhir 2026-11-01 di New York: 09:00 lokal = 13:00 UTC (EDT) lalu 14:00 UTC (EST).
        $o = $this->expand('FREQ=DAILY;COUNT=3', '2026-10-31 13:00', '2026-10-31 14:00', 'America/New_York', '2026-10-01 00:00', '2026-12-01 00:00');

        $this->assertSame(['13:00', '14:00', '14:00'], array_map(fn (Occurrence $x) => $x->startsAt->format('H:i'), $o));
        foreach ($o as $x) {
            $this->assertSame('09:00', $x->startsAt->setTimezone('America/New_York')->format('H:i'));
        }
    }

    public function test_jam_yang_tidak_ada_saat_dst_maju_dimajukan(): void
    {
        // 02:30 lokal tidak ada pada 2026-03-08 di New York; menjadi 03:30 EDT = 07:30 UTC.
        $o = $this->expand('FREQ=DAILY;COUNT=3', '2026-03-07 07:30', '2026-03-07 08:00', 'America/New_York', '2026-03-01 00:00', '2026-04-01 00:00');

        $this->assertSame('2026-03-08 07:30', $o[1]->startsAt->format('Y-m-d H:i'));
        $this->assertSame('2026-03-09 06:30', $o[2]->startsAt->format('Y-m-d H:i'));
    }

    public function test_zona_tanpa_dst_tidak_bergeser(): void
    {
        $o = $this->expand('FREQ=MONTHLY;COUNT=3', '2026-01-10 02:00', '2026-01-10 03:00', 'Asia/Jakarta', '2026-01-01 00:00', '2026-12-31 00:00');

        foreach ($o as $x) {
            $this->assertSame('02:00', $x->startsAt->format('H:i'));
        }
    }

    public function test_rentang_jauh_dari_dtstart_sama_hasilnya_dengan_iterasi_penuh(): void
    {
        $rules = ['FREQ=DAILY;INTERVAL=7', 'FREQ=WEEKLY;INTERVAL=3;BYDAY=TU,SA', 'FREQ=MONTHLY;INTERVAL=5', 'FREQ=YEARLY'];
        foreach ($rules as $rule) {
            $far = $this->expand($rule, '2018-02-06 01:00', '2018-02-06 02:00', 'UTC', '2026-05-01 00:00', '2027-05-01 00:00');
            $all = $this->expand($rule, '2018-02-06 01:00', '2018-02-06 02:00', 'UTC', '2018-01-01 00:00', '2027-05-01 00:00');
            $expected = array_values(array_filter($all, fn (Occurrence $o) => $o->startsAt->gte($this->utc('2026-05-01 00:00'))));

            $this->assertNotEmpty($far, $rule);
            $this->assertSame($this->dates($expected), $this->dates($far), $rule);
        }
    }

    public function test_acara_berhari_banyak_yang_sedang_berlangsung_ikut_terhitung(): void
    {
        // Acara 3 hari mulai 1 Jan tiap 10 hari; rentang mulai 12 Jan (kemunculan 11 Jan masih berlangsung).
        $o = $this->expand('FREQ=DAILY;INTERVAL=10', '2026-01-01 00:00', '2026-01-04 00:00', 'UTC', '2026-01-12 00:00', '2026-01-15 00:00');

        $this->assertSame(['2026-01-11'], $this->dates($o));
        $this->assertSame('2026-01-14 00:00', $o[0]->endsAt->format('Y-m-d H:i'));
    }

    public function test_acara_sehari_penuh_berhari_banyak_menjaga_durasi_hari(): void
    {
        // Libur 3 hari (1-3 Jan, akhir eksklusif 4 Jan 00:00 lokal) tiap bulan.
        $start = '2025-12-31 17:00';   // 1 Jan 00:00 WIB
        $end = '2026-01-03 17:00';     // 4 Jan 00:00 WIB
        $o = $this->expand('FREQ=MONTHLY;COUNT=2', $start, $end, 'Asia/Jakarta', '2026-01-01 00:00', '2026-12-31 00:00', [], true);

        $this->assertCount(2, $o);
        $this->assertSame('2026-01-31 17:00', $o[1]->startsAt->format('Y-m-d H:i'));
        $this->assertSame('2026-02-03 17:00', $o[1]->endsAt->format('Y-m-d H:i'));
    }

    public function test_tanpa_aturan_menghasilkan_satu_kemunculan_bila_dalam_rentang(): void
    {
        $in = $this->expander->expand(null, $this->utc('2026-01-05 01:00'), $this->utc('2026-01-05 02:00'), 'UTC', $this->utc('2026-01-01 00:00'), $this->utc('2026-02-01 00:00'));
        $out = $this->expander->expand(null, $this->utc('2026-05-05 01:00'), $this->utc('2026-05-05 02:00'), 'UTC', $this->utc('2026-01-01 00:00'), $this->utc('2026-02-01 00:00'));

        $this->assertCount(1, $in);
        $this->assertSame([], $out);
    }

    public function test_rentang_eksklusif_di_batas_akhir(): void
    {
        $o = $this->expand('FREQ=DAILY', '2026-01-01 00:00', '2026-01-01 01:00', 'UTC', '2026-01-01 00:00', '2026-01-03 00:00');

        $this->assertSame(['2026-01-01', '2026-01-02'], $this->dates($o));
    }

    public function test_batas_limit_menghentikan_aturan_tanpa_akhir(): void
    {
        $o = $this->expander->expand(RecurrenceRule::parse('FREQ=DAILY'), $this->utc('2026-01-01 00:00'), $this->utc('2026-01-01 01:00'), 'UTC', $this->utc('2026-01-01 00:00'), $this->utc('2060-01-01 00:00'), [], false, 10);

        $this->assertCount(10, $o);
    }

    public function test_next_mengembalikan_kemunculan_berikutnya(): void
    {
        $next = $this->expander->next(RecurrenceRule::parse('FREQ=WEEKLY;COUNT=2'), $this->utc('2026-01-05 01:00'), $this->utc('2026-01-05 02:00'), 'UTC', $this->utc('2026-01-06 00:00'));
        $none = $this->expander->next(RecurrenceRule::parse('FREQ=WEEKLY;COUNT=2'), $this->utc('2026-01-05 01:00'), $this->utc('2026-01-05 02:00'), 'UTC', $this->utc('2026-02-01 00:00'));

        $this->assertSame('2026-01-12', $next?->originalDate);
        $this->assertNull($none);
    }

    public function test_parse_dan_serialisasi_bolak_balik(): void
    {
        foreach (['FREQ=DAILY', 'FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE;COUNT=10', 'FREQ=MONTHLY;BYDAY=-1FR;UNTIL=20261231', 'FREQ=YEARLY;UNTIL=20300101T000000Z'] as $text) {
            $this->assertSame($text, RecurrenceRule::parse($text)->toString());
        }
        $this->assertSame('FREQ=DAILY;COUNT=3', RecurrenceRule::parse('RRULE:FREQ=DAILY;COUNT=3')->toString());
    }

    /** @return array<string, array{string}> */
    public static function invalidRules(): array
    {
        return [
            'frekuensi tak dikenal' => ['FREQ=HOURLY'],
            'tanpa FREQ' => ['INTERVAL=2'],
            'interval nol' => ['FREQ=DAILY;INTERVAL=0'],
            'count dan until' => ['FREQ=DAILY;COUNT=3;UNTIL=20260101'],
            'BYMONTHDAY tidak didukung' => ['FREQ=MONTHLY;BYMONTHDAY=3'],
            'byday pada harian' => ['FREQ=DAILY;BYDAY=MO'],
            'byday ordinal pada mingguan' => ['FREQ=WEEKLY;BYDAY=2MO'],
            'byday ngawur' => ['FREQ=WEEKLY;BYDAY=XX'],
            'until ngawur' => ['FREQ=DAILY;UNTIL=besok'],
            'until tanggal mustahil' => ['FREQ=DAILY;UNTIL=20261340'],
            'count terlalu besar' => ['FREQ=DAILY;COUNT=999999'],
            'interval bukan angka' => ['FREQ=DAILY;INTERVAL=abc'],
        ];
    }

    #[DataProvider('invalidRules')]
    public function test_aturan_tidak_valid_ditolak(string $rule): void
    {
        $this->expectException(DomainRuleViolation::class);
        RecurrenceRule::parse($rule);
    }
}
