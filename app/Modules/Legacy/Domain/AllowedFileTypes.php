<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Domain;

use App\Shared\Domain\DomainRuleViolation;

/**
 * Tipe berkas dokumen yang diizinkan. Tipe ditentukan dari ISI berkas (finfo), lalu ekstensi nama berkas
 * harus cocok dengan tipe tersebut, sehingga berkas berbahaya yang "menyamar" ditolak.
 */
final class AllowedFileTypes
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    /** @var array<string, list<string>> mime => ekstensi yang sah */
    public const MAP = [
        'application/pdf' => ['pdf'],
        'image/jpeg' => ['jpg', 'jpeg'],
        'image/png' => ['png'],
        'image/webp' => ['webp'],
        'text/plain' => ['txt'],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['docx'],
    ];

    public static function assertAllowed(string $detectedMime, string $clientExtension, int $sizeBytes): void
    {
        if ($sizeBytes <= 0) {
            throw new DomainRuleViolation('Berkas kosong.', 'file');
        }
        if ($sizeBytes > self::MAX_BYTES) {
            throw new DomainRuleViolation('Ukuran berkas maksimal 20 MB.', 'file');
        }
        $extensions = self::MAP[$detectedMime] ?? null;
        if ($extensions === null) {
            throw new DomainRuleViolation('Tipe berkas tidak diizinkan. Gunakan PDF, gambar (JPG/PNG/WebP), teks, atau dokumen Word.', 'file');
        }
        if (! in_array(strtolower($clientExtension), $extensions, true)) {
            throw new DomainRuleViolation('Ekstensi berkas tidak sesuai dengan isi berkas.', 'file');
        }
    }
}
