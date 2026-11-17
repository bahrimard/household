<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Application\MediaUploader;
use App\Modules\Media\Models\MediaAsset;
use App\Shared\Domain\DataClassification;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\FeatureTestCase;
use Tests\Support\World;

abstract class MediaTestCase extends FeatureTestCase
{
    protected User $owner;

    protected Household $household;

    private int $seed = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('media_test');
        config(['filesystems.media_disk' => 'media_test']);
        $this->owner = World::user('Pemilik Rumah');
        $this->household = World::household($this->owner);
    }

    /** JPEG nyata (GD) dengan isi unik per $seed. */
    protected function jpeg(?int $seed = null, int $w = 40, int $h = 30): string
    {
        $seed ??= ++$this->seed + random_int(1, 1_000_000);
        $im = imagecreatetruecolor($w, $h);
        imagefilledrectangle($im, 0, 0, $w, $h, (int) imagecolorallocate($im, $seed % 256, ($seed >> 8) % 256, ($seed >> 16) % 256));
        ob_start();
        imagejpeg($im, null, 90);

        return (string) ob_get_clean();
    }

    protected function png(?int $seed = null): string
    {
        $seed ??= ++$this->seed + random_int(1, 1_000_000);
        $im = imagecreatetruecolor(20, 20);
        imagefilledrectangle($im, 0, 0, 20, 20, (int) imagecolorallocate($im, $seed % 256, ($seed >> 8) % 256, 100));
        ob_start();
        imagepng($im);

        return (string) ob_get_clean();
    }

    /** Berkas MP4 minimal yang dikenali finfo sebagai video/mp4. */
    protected function mp4(int $pad = 2048): string
    {
        return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom".random_bytes($pad);
    }

    protected function pdf(): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n% ".bin2hex(random_bytes(8))."\n%%EOF\n";
    }

    protected function fake(string $name, string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $content);
    }

    protected function store(User $by, string $name, string $content, DataClassification $class = DataClassification::Shared, ?Household $household = null, ?string $activityId = null): MediaAsset
    {
        return app(MediaUploader::class)->store(($household ?? $this->household)->id, World::personId($by), $by->id, $this->fake($name, $content), $class, $activityId);
    }

    protected function photo(User $by, DataClassification $class = DataClassification::Shared, ?Household $household = null): MediaAsset
    {
        return $this->store($by, 'foto-'.random_int(1, 99999).'.jpg', $this->jpeg(), $class, $household);
    }

    protected function actingMember(string $role = 'member', string $name = 'Anggota'): User
    {
        return World::member($this->household, $this->owner, $role, $name);
    }
}
