<?php

declare(strict_types=1);

namespace Tests\Unit\Planning;

use App\Modules\Planning\Domain\RecurrenceRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RecurrenceRuleDescribeTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function rules(): array
    {
        return [
            'mingguan dengan jumlah' => ['FREQ=WEEKLY;COUNT=3', 'Setiap minggu, 3 kali'],
            'harian tanpa akhir' => ['FREQ=DAILY', 'Setiap hari'],
            'interval dua minggu dengan dua hari' => ['FREQ=WEEKLY;INTERVAL=2;BYDAY=MO,WE', 'Setiap 2 minggu pada Senin dan Rabu'],
            'tiga hari dalam seminggu' => ['FREQ=WEEKLY;BYDAY=MO,WE,FR', 'Setiap minggu pada Senin, Rabu dan Jumat'],
            'bulanan hari ke-n' => ['FREQ=MONTHLY;BYDAY=2TU', 'Setiap bulan pada Selasa ke-2'],
            'bulanan hari terakhir' => ['FREQ=MONTHLY;BYDAY=-1FR', 'Setiap bulan pada Jumat terakhir'],
            'bulanan dari akhir' => ['FREQ=MONTHLY;BYDAY=-2MO', 'Setiap bulan pada Senin ke-2 dari akhir'],
            'tahunan sampai tanggal' => ['FREQ=YEARLY;UNTIL=20271231', 'Setiap tahun, sampai 31 Des 2027'],
            'sampai instan UTC' => ['FREQ=DAILY;UNTIL=20261205T000000Z', 'Setiap hari, sampai 5 Des 2026'],
        ];
    }

    #[DataProvider('rules')]
    public function test_menjelaskan_aturan_dalam_bahasa_indonesia(string $rule, string $expected): void
    {
        $this->assertSame($expected, RecurrenceRule::parse($rule)->describe());
    }
}
