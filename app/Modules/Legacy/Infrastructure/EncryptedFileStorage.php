<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Infrastructure;

use Generator;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Penyimpanan berkas dokumen terenkripsi di disk privat (tidak pernah dilayani dari URL publik).
 *
 * Skema: berkas dipotong 1 MiB; tiap potongan dienkripsi terautentikasi dengan kunci aplikasi (Laravel Encrypter,
 * AES-256 + MAC) dan ditulis satu baris. Nomor urut potongan ikut dienkripsi dan jumlah potongan disimpan di
 * database sehingga penyusunan ulang/pemotongan berkas terdeteksi. Memori terbatas ~beberapa MiB, bukan seukuran berkas.
 *
 * Keterbatasan: kunci enkripsi = APP_KEY (server-side, bukan end-to-end); kehilangan APP_KEY berarti berkas tak
 * terbaca, dan operator server yang memegang kunci secara teknis dapat mendekripsi.
 */
final class EncryptedFileStorage
{
    public const CHUNK_BYTES = 1048576;

    public function diskName(): string
    {
        return 'local';
    }

    /** @return array{size: int, sha256: string, chunks: int} */
    public function put(string $path, string $sourcePath): array
    {
        $in = fopen($sourcePath, 'rb');
        if ($in === false) {
            throw new RuntimeException('Berkas sumber tidak dapat dibaca.');
        }
        $tmp = fopen('php://temp/maxmemory:4194304', 'w+b');
        if ($tmp === false) {
            fclose($in);
            throw new RuntimeException('Tidak dapat menyiapkan penyimpanan sementara.');
        }

        $hash = hash_init('sha256');
        $size = 0;
        $index = 0;
        try {
            while (! feof($in)) {
                $chunk = fread($in, self::CHUNK_BYTES);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                hash_update($hash, $chunk);
                $size += strlen($chunk);
                fwrite($tmp, Crypt::encryptString($index.'|'.$chunk)."\n");
                $index++;
            }
        } finally {
            fclose($in);
        }

        rewind($tmp);
        $ok = Storage::disk($this->diskName())->writeStream($path, $tmp);
        fclose($tmp);
        if ($ok === false) {
            throw new RuntimeException('Gagal menyimpan berkas.');
        }

        return ['size' => $size, 'sha256' => hash_final($hash), 'chunks' => $index];
    }

    /**
     * Membaca dan mendekripsi berkas potongan demi potongan.
     *
     * @return Generator<int, string>
     */
    public function stream(string $path, int $expectedChunks): Generator
    {
        $h = Storage::disk($this->diskName())->readStream($path);
        if ($h === null || $h === false) {
            throw new RuntimeException('Berkas tidak ditemukan di penyimpanan.');
        }

        $count = 0;
        try {
            while (($line = fgets($h)) !== false) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                try {
                    $plain = Crypt::decryptString($line);
                } catch (DecryptException) {
                    throw new RuntimeException('Berkas rusak atau kunci enkripsi tidak cocok.');
                }
                $sep = strpos($plain, '|');
                if ($sep === false || (int) substr($plain, 0, $sep) !== $count) {
                    throw new RuntimeException('Urutan potongan berkas tidak valid.');
                }
                $count++;
                yield substr($plain, $sep + 1);
            }
        } finally {
            fclose($h);
        }

        if ($count !== $expectedChunks) {
            throw new RuntimeException('Berkas tidak lengkap.');
        }
    }

    public function delete(string $path): void
    {
        Storage::disk($this->diskName())->delete($path);
    }

    public function exists(string $path): bool
    {
        return Storage::disk($this->diskName())->exists($path);
    }
}
