<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Infrastructure;

use App\Modules\Legacy\Domain\AllowedFileTypes;
use App\Shared\Domain\DomainRuleViolation;
use finfo;
use Illuminate\Http\UploadedFile;
use ZipArchive;

/** Memeriksa tipe berkas dari ISI (finfo), bukan dari klaim klien. */
final class FileInspector
{
    /** @return array{mime: string, size: int} */
    public function inspect(UploadedFile $file): array
    {
        $path = $file->getRealPath();
        if (! $file->isValid() || $path === false) {
            throw new DomainRuleViolation('Unggahan berkas gagal.', 'file');
        }

        $size = (int) filesize($path);
        $mime = (string) (new finfo(FILEINFO_MIME_TYPE))->file($path);
        $extension = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));

        // .docx adalah arsip zip: finfo kerap melaporkan application/zip. Pastikan benar-benar dokumen Word.
        if (in_array($mime, ['application/zip', 'application/octet-stream'], true) && $extension === 'docx' && $this->isDocx($path)) {
            $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        }

        AllowedFileTypes::assertAllowed($mime, $extension, $size);

        return ['mime' => $mime, 'size' => $size];
    }

    private function isDocx(string $path): bool
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            return false;
        }
        $ok = $zip->locateName('[Content_Types].xml') !== false && $zip->locateName('word/document.xml') !== false;
        $zip->close();

        return $ok;
    }
}
