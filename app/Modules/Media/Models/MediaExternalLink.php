<?php

declare(strict_types=1);

namespace App\Modules\Media\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $household_id
 * @property string|null $media_asset_id
 * @property string|null $activity_id
 * @property string $provider
 * @property string $external_id
 * @property string $url
 * @property string $privacy
 * @property string $status
 * @property string|null $title
 */
class MediaExternalLink extends Model
{
    use HasUuids;

    protected $table = 'media_external_links';

    protected $guarded = [];

    /** Hanya tautan http(s) yang boleh ditampilkan sebagai href (mencegah javascript: dari data penyedia). */
    public function safeUrl(): ?string
    {
        return preg_match('#^https?://#i', $this->url) === 1 ? $this->url : null;
    }
}
