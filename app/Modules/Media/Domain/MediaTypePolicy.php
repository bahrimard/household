<?php

declare(strict_types=1);

namespace App\Modules\Media\Domain;

/**
 * Daftar putih jenis berkas. Keputusan memakai MIME hasil deteksi isi berkas (finfo), bukan MIME dari klien,
 * dan ekstensi nama berkas harus cocok dengan MIME tersebut (mis. isi PHP/HTML berekstensi .jpg ditolak).
 */
final class MediaTypePolicy
{
    /** @var array<string, array{0: string, 1: list<string>}> mime => [jenis, ekstensi yang diizinkan] */
    private const ALLOWED = [
        'image/jpeg' => ['photo', ['jpg', 'jpeg']],
        'image/png' => ['photo', ['png']],
        'image/gif' => ['photo', ['gif']],
        'image/webp' => ['photo', ['webp']],
        'image/heic' => ['photo', ['heic']],
        'image/heif' => ['photo', ['heif', 'heic']],
        'video/mp4' => ['video', ['mp4', 'm4v']],
        'video/quicktime' => ['video', ['mov']],
        'video/webm' => ['video', ['webm']],
        'video/3gpp' => ['video', ['3gp']],
        'video/x-matroska' => ['video', ['mkv']],
        'audio/mpeg' => ['audio', ['mp3']],
        'audio/mp4' => ['audio', ['m4a']],
        'audio/x-m4a' => ['audio', ['m4a']],
        'audio/aac' => ['audio', ['aac']],
        'audio/wav' => ['audio', ['wav']],
        'audio/x-wav' => ['audio', ['wav']],
        'audio/ogg' => ['audio', ['ogg', 'oga']],
        'audio/webm' => ['audio', ['webm']],
        'application/ogg' => ['audio', ['ogg', 'oga']],
        'application/pdf' => ['document', ['pdf']],
        'text/plain' => ['document', ['txt']],
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => ['document', ['docx']],
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => ['document', ['xlsx']],
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => ['document', ['pptx']],
    ];

    /** MIME yang aman ditampilkan langsung di peramban (inline). */
    private const INLINE_PREFIXES = ['image/', 'video/', 'audio/'];

    /** @return string|null jenis (photo|video|audio|document) atau null bila tidak diizinkan / ekstensi tidak cocok */
    public static function classify(string $mime, string $extension): ?string
    {
        $entry = self::ALLOWED[strtolower($mime)] ?? null;
        if ($entry === null) {
            return null;
        }

        return in_array(strtolower($extension), $entry[1], true) ? $entry[0] : null;
    }

    public static function isInlineSafe(string $mime): bool
    {
        $mime = strtolower($mime);
        if ($mime === 'application/pdf') {
            return true;
        }
        foreach (self::INLINE_PREFIXES as $prefix) {
            if (str_starts_with($mime, $prefix)) {
                return true;
            }
        }

        return false;
    }

    public static function isImage(string $mime): bool
    {
        return in_array(strtolower($mime), ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);
    }

    /** @return list<string> */
    public static function allowedMimes(): array
    {
        return array_keys(self::ALLOWED);
    }
}
