<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Family\Events\HouseholdCreated;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** COA bawaan hierarkis (PRD §6.2). Idempoten: akun yang sudah ada (berdasar kode) dilewati. */
final class ChartSeeder
{
    /**
     * [kode, nama, tipe, kode induk, postable, kas]
     *
     * @var list<array{0: string, 1: string, 2: string, 3: ?string, 4: bool, 5: bool}>
     */
    public const DEFAULT = [
        ['1000', 'Aset', 'asset', null, false, false],
        ['1100', 'Kas', 'asset', '1000', true, true],
        ['1200', 'Rekening Bank', 'asset', '1000', true, true],
        ['1300', 'E-wallet', 'asset', '1000', true, true],
        ['1400', 'Persediaan', 'asset', '1000', true, false],
        ['1500', 'Kendaraan', 'asset', '1000', true, false],
        ['1510', 'Elektronik', 'asset', '1000', true, false],
        ['1520', 'Furnitur', 'asset', '1000', true, false],
        ['1530', 'Properti', 'asset', '1000', true, false],
        ['1600', 'Investasi', 'asset', '1000', true, false],
        ['1900', 'Aset Lain', 'asset', '1000', true, false],
        ['2000', 'Kewajiban', 'liability', null, false, false],
        ['2100', 'Utang Kartu Kredit', 'liability', '2000', true, false],
        ['2200', 'Pinjaman Pribadi', 'liability', '2000', true, false],
        ['2300', 'KPR', 'liability', '2000', true, false],
        ['2400', 'Cicilan', 'liability', '2000', true, false],
        ['2900', 'Kewajiban Lain', 'liability', '2000', true, false],
        ['3000', 'Ekuitas', 'equity', null, false, false],
        ['3100', 'Saldo Awal', 'equity', '3000', true, false],
        ['3200', 'Ekuitas Rumah Tangga', 'equity', '3000', true, false],
        ['3300', 'Kontribusi Pemilik', 'equity', '3000', true, false],
        ['3400', 'Surplus Ditahan', 'equity', '3000', true, false],
        ['4000', 'Pendapatan', 'income', null, false, false],
        ['4100', 'Gaji', 'income', '4000', true, false],
        ['4200', 'Pendapatan Usaha', 'income', '4000', true, false],
        ['4300', 'Freelance', 'income', '4000', true, false],
        ['4400', 'Sewa', 'income', '4000', true, false],
        ['4500', 'Investasi', 'income', '4000', true, false],
        ['4600', 'Hadiah', 'income', '4000', true, false],
        ['4900', 'Pendapatan Lain', 'income', '4000', true, false],
        ['5000', 'Beban', 'expense', null, false, false],
        ['5100', 'Makanan', 'expense', '5000', true, false],
        ['5200', 'Transportasi', 'expense', '5000', true, false],
        ['5300', 'Utilitas', 'expense', '5000', true, false],
        ['5400', 'Pendidikan', 'expense', '5000', true, false],
        ['5500', 'Kesehatan', 'expense', '5000', true, false],
        ['5600', 'Perumahan', 'expense', '5000', true, false],
        ['5700', 'Hiburan', 'expense', '5000', true, false],
        ['5800', 'Aktivitas Keluarga', 'expense', '5000', true, false],
        ['5810', 'Asuransi', 'expense', '5000', true, false],
        ['5820', 'Pemeliharaan', 'expense', '5000', true, false],
        ['5900', 'Beban Lain', 'expense', '5000', true, false],
    ];

    /** Listener HouseholdCreated: dijalankan dalam transaksi pembuatan rumah tangga. */
    public function onHouseholdCreated(HouseholdCreated $event): void
    {
        $this->seed($event->householdId, $event->baseCurrency);
    }

    /** @return int jumlah akun baru yang dibuat */
    public function seed(string $householdId, string $currency): int
    {
        return DB::transaction(function () use ($householdId, $currency) {
            $existing = DB::table('accounts')->where('household_id', $householdId)->pluck('id', 'code')->all();
            $created = 0;
            $order = 0;
            $now = now();

            foreach (self::DEFAULT as [$code, $name, $type, $parent, $postable, $cash]) {
                $order += 10;
                if (isset($existing[$code])) {
                    continue;
                }
                $id = (string) Str::uuid7();
                DB::table('accounts')->insert([
                    'id' => $id,
                    'household_id' => $householdId,
                    'parent_id' => $parent !== null ? ($existing[$parent] ?? null) : null,
                    'code' => $code,
                    'name' => $name,
                    'type' => $type,
                    'is_contra' => false,
                    'is_cash' => $cash,
                    'is_postable' => $postable,
                    'is_system' => true,
                    'is_active' => true,
                    'currency' => strtoupper($currency),
                    'sort_order' => $order,
                    'version' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $existing[$code] = $id;
                $created++;
            }

            return $created;
        });
    }
}
