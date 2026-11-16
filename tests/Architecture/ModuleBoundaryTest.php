<?php

declare(strict_types=1);

namespace Tests\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Menjaga batas modul pada modular monolith (ADR-0001):
 *  1. Modul hanya boleh memakai modul lain lewat namespace publik: Contracts, Events, Data.
 *  2. Lapisan Domain bebas dari framework (tidak mengimpor Illuminate\*).
 *  3. Shared Kernel tidak boleh bergantung pada modul mana pun.
 * Jika tes ini gagal, jangan melonggarkan aturannya; pindahkan kontrak ke namespace publik modul pemilik.
 */
final class ModuleBoundaryTest extends TestCase
{
    private const PUBLIC_SEGMENTS = ['Contracts', 'Events', 'Data'];

    /** @return list<string> */
    private function phpFiles(string $dir): array
    {
        $files = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($it as $file) {
            if ($file->isFile() && $file->getExtension() === 'php' && ! str_contains(str_replace('\\', '/', $file->getPathname()), '/Database/migrations/')) {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }

    public function test_modul_hanya_memakai_namespace_publik_modul_lain(): void
    {
        $base = dirname(__DIR__, 2).'/app/Modules';
        $violations = [];

        foreach ($this->phpFiles($base) as $file) {
            $relative = str_replace('\\', '/', substr($file, strlen($base) + 1));
            $module = explode('/', $relative)[0];
            $source = (string) file_get_contents($file);

            if (preg_match_all('/App\\\\Modules\\\\(\w+)\\\\(\w+)/', $source, $m, PREG_SET_ORDER)) {
                foreach ($m as [$full, $targetModule, $segment]) {
                    if ($targetModule !== $module && ! in_array($segment, self::PUBLIC_SEGMENTS, true)) {
                        $violations[] = "{$relative} → {$full}";
                    }
                }
            }
        }

        $this->assertSame([], array_values(array_unique($violations)), "Pelanggaran batas modul:\n".implode("\n", array_unique($violations)));
    }

    public function test_lapisan_domain_tidak_bergantung_pada_framework(): void
    {
        $root = dirname(__DIR__, 2).'/app';
        $violations = [];

        foreach ($this->phpFiles($root) as $file) {
            $path = str_replace('\\', '/', $file);
            if (! preg_match('#/Domain/#', $path)) {
                continue;
            }
            $source = (string) file_get_contents($file);
            if (preg_match('/^use\s+(Illuminate\\\\|Laravel\\\\)/m', $source) || preg_match('/(?<![\w\\\\])\\\\(Illuminate|Laravel)\\\\/', $source)) {
                $violations[] = substr($path, strlen($root) + 1);
            }
        }

        $this->assertSame([], $violations, "Domain tidak boleh mengimpor framework:\n".implode("\n", $violations));
    }

    public function test_shared_kernel_tidak_bergantung_pada_modul(): void
    {
        $dir = dirname(__DIR__, 2).'/app/Shared';
        $violations = [];

        foreach ($this->phpFiles($dir) as $file) {
            if (str_contains((string) file_get_contents($file), 'App\\Modules\\')) {
                $violations[] = substr(str_replace('\\', '/', $file), strlen($dir) + 1);
            }
        }

        $this->assertSame([], $violations, "Shared tidak boleh mengimpor modul:\n".implode("\n", $violations));
    }
}
