<?php

declare(strict_types=1);

namespace Tests\Unit\Media;

use App\Modules\Media\Infrastructure\ClamAvScanner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Server clamd palsu: pasangan soket (stream_socket_pair); balasan ditulis lebih dulu pada sisi "server". */
final class ClamAvScannerTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'clam');
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    /**
     * @return array{0: ClamAvScanner, 1: resource} scanner dan sisi server
     */
    private function scannerWithReply(string $reply): array
    {
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertNotFalse($pair);
        [$client, $server] = $pair;
        fwrite($server, $reply);

        return [new ClamAvScanner(connector: fn () => $client), $server];
    }

    public function test_berkas_bersih(): void
    {
        file_put_contents($this->file, 'isi biasa');
        [$scanner, $server] = $this->scannerWithReply("stream: OK\0");

        $result = $scanner->scan($this->file);

        $this->assertFalse($result->infected);
        $this->assertNull($result->signature);
        fclose($server);
    }

    public function test_berkas_terinfeksi_mengembalikan_signature(): void
    {
        file_put_contents($this->file, 'X5O!P%@AP EICAR');
        [$scanner, $server] = $this->scannerWithReply("stream: Eicar-Test-Signature FOUND\0");

        $result = $scanner->scan($this->file);

        $this->assertTrue($result->infected);
        $this->assertSame('Eicar-Test-Signature', $result->signature);
        fclose($server);
    }

    public function test_protokol_instream_dikirim_dengan_benar(): void
    {
        $content = str_repeat('A', 20000); // > 2 potongan 8 KB
        file_put_contents($this->file, $content);
        [$scanner, $server] = $this->scannerWithReply("stream: OK\0");

        $scanner->scan($this->file);

        stream_set_blocking($server, false);
        $sent = (string) stream_get_contents($server);
        $this->assertStringStartsWith("zINSTREAM\0", $sent);

        $body = substr($sent, strlen("zINSTREAM\0"));
        $received = '';
        $offset = 0;
        $chunks = 0;
        while (true) {
            $len = unpack('N', substr($body, $offset, 4))[1];
            $offset += 4;
            if ($len === 0) {
                break;
            }
            $received .= substr($body, $offset, $len);
            $offset += $len;
            $chunks++;
        }
        $this->assertSame($content, $received);
        $this->assertSame(3, $chunks);
        $this->assertSame(strlen($body), $offset, 'potongan penutup panjang 0 adalah yang terakhir');
        fclose($server);
    }

    public function test_galat_clamd_menjadi_exception(): void
    {
        file_put_contents($this->file, 'x');
        [$scanner, $server] = $this->scannerWithReply("INSTREAM size limit exceeded. ERROR\0");

        $this->expectException(RuntimeException::class);
        try {
            $scanner->scan($this->file);
        } finally {
            fclose($server);
        }
    }

    public function test_balasan_kosong_menjadi_exception(): void
    {
        file_put_contents($this->file, 'x');
        [$scanner, $server] = $this->scannerWithReply("\0");

        $this->expectException(RuntimeException::class);
        try {
            $scanner->scan($this->file);
        } finally {
            fclose($server);
        }
    }

    public function test_server_tidak_terjangkau_menjadi_exception(): void
    {
        file_put_contents($this->file, 'x');
        $scanner = new ClamAvScanner('127.0.0.1', 1, 1);

        set_error_handler(fn () => true); // peringatan koneksi ditolak dari PHP bukan bagian yang diuji
        try {
            $this->expectException(RuntimeException::class);
            $scanner->scan($this->file);
        } finally {
            restore_error_handler();
        }
    }

    public function test_berkas_tidak_ada_menjadi_exception(): void
    {
        $this->expectException(RuntimeException::class);
        (new ClamAvScanner(connector: fn () => fopen('php://memory', 'r+')))->scan('/tidak/ada/berkas');
    }
}
