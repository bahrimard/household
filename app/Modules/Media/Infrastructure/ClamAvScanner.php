<?php

declare(strict_types=1);

namespace App\Modules\Media\Infrastructure;

use App\Modules\Media\Contracts\MalwareScanner;
use App\Modules\Media\Data\ScanResult;
use Closure;
use RuntimeException;

/**
 * Klien clamd lewat soket TCP dengan protokol INSTREAM (berkas dialirkan, tidak perlu berbagi filesystem):
 * "zINSTREAM\0", lalu potongan [panjang 4 byte big-endian][data], diakhiri potongan panjang 0; balasan diakhiri \0.
 */
final class ClamAvScanner implements MalwareScanner
{
    private const CHUNK = 8192;

    /** @param  Closure(): resource|null  $connector  untuk pengujian (mis. stream_socket_pair); bawaan: tcp ke host:port */
    public function __construct(
        private readonly string $host = 'clamav',
        private readonly int $port = 3310,
        private readonly int $timeout = 10,
        private readonly ?Closure $connector = null,
    ) {}

    public function scan(string $path): ScanResult
    {
        $file = is_file($path) && is_readable($path) ? fopen($path, 'rb') : false;
        if ($file === false) {
            throw new RuntimeException('Berkas tidak dapat dibaca untuk dipindai.');
        }

        try {
            $socket = $this->connect();
            try {
                fwrite($socket, "zINSTREAM\0");
                while (! feof($file)) {
                    $chunk = fread($file, self::CHUNK);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    if (@fwrite($socket, pack('N', strlen($chunk)).$chunk) === false) {
                        throw new RuntimeException('Koneksi ke pemindai terputus.');
                    }
                }
                fwrite($socket, pack('N', 0));

                $reply = stream_get_line($socket, 4096, "\0");
            } finally {
                fclose($socket);
            }
        } finally {
            fclose($file);
        }

        return $this->parse(is_string($reply) ? trim($reply) : '');
    }

    private function parse(string $reply): ScanResult
    {
        if ($reply === '') {
            throw new RuntimeException('Pemindai tidak memberi jawaban.');
        }
        if (str_ends_with($reply, 'OK')) {
            return ScanResult::clean();
        }
        if (preg_match('/^stream:\s*(.+?)\s+FOUND$/', $reply, $m) === 1) {
            return ScanResult::infected($m[1]);
        }

        throw new RuntimeException('Pemindai mengembalikan galat.');
    }

    /** @return resource */
    private function connect()
    {
        if ($this->connector !== null) {
            return ($this->connector)();
        }

        $socket = @stream_socket_client("tcp://{$this->host}:{$this->port}", $errno, $error, $this->timeout);
        if ($socket === false) {
            throw new RuntimeException('Tidak dapat terhubung ke pemindai malware.');
        }
        stream_set_timeout($socket, $this->timeout);

        return $socket;
    }
}
