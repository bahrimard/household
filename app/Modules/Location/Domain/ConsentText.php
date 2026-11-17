<?php

declare(strict_types=1);

namespace App\Modules\Location\Domain;

/**
 * Teks persetujuan berversi. Setiap izin menyimpan versi yang disetujui; ubah VERSION bila isi berubah
 * agar jejak persetujuan lama tetap menunjuk ke teks yang benar.
 */
final class ConsentText
{
    public const VERSION = '2026-11-v1';

    public static function text(): string
    {
        return 'Saya memahami dan menyetujui bahwa penerima yang saya pilih dapat melihat lokasi saya sesuai cakupan yang dipilih '
            .'(langsung, riwayat, atau darurat). Saya dapat mencabut persetujuan ini kapan saja dan akses penerima berhenti seketika. '
            .'Aplikasi ini tidak melacak lokasi secara diam-diam: lokasi hanya direkam saat saya mengaktifkan sesi berbagi.';
    }
}
