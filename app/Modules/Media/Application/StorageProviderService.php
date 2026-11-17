<?php

declare(strict_types=1);

namespace App\Modules\Media\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\StorageProvider;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Penyedia penyimpanan per rumah tangga (lokal / S3-kompatibel). Hanya media.manage; rahasia terenkripsi dan tidak pernah ditampilkan. */
final class StorageProviderService
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly Auditor $auditor,
    ) {}

    public function canManage(string $userId, string $householdId): bool
    {
        return $this->authorizer->allows($userId, 'media.manage', ResourceContext::household($householdId));
    }

    /** @param  array<string, mixed>  $config  key, secret, bucket, region, endpoint */
    public function create(string $userId, string $householdId, string $name, string $kind, array $config, bool $makeDefault): StorageProvider
    {
        if (! $this->canManage($userId, $householdId)) {
            throw new AuthorizationException('Anda tidak dapat mengelola penyimpanan.');
        }
        if (! in_array($kind, ['local', 's3'], true)) {
            throw new DomainRuleViolation('Jenis penyimpanan tidak valid.', 'kind');
        }
        $stored = null;
        if ($kind === 's3') {
            foreach (['key', 'secret', 'bucket'] as $required) {
                if (trim((string) ($config[$required] ?? '')) === '') {
                    throw new DomainRuleViolation('Kunci akses, rahasia, dan bucket wajib diisi.', $required);
                }
            }
            $endpoint = trim((string) ($config['endpoint'] ?? ''));
            if ($endpoint !== '') {
                $this->assertSafeEndpoint($endpoint);
            }
            $stored = [
                'key' => (string) $config['key'], 'secret' => (string) $config['secret'], 'bucket' => (string) $config['bucket'],
                'region' => (string) ($config['region'] ?? 'auto') ?: 'auto', 'endpoint' => $endpoint, 'path_style' => true,
            ];
        }

        return DB::transaction(function () use ($userId, $householdId, $name, $kind, $stored, $makeDefault) {
            if ($makeDefault) {
                StorageProvider::query()->where('household_id', $householdId)->update(['is_default' => false]);
            }
            $provider = StorageProvider::query()->create([
                'household_id' => $householdId, 'name' => mb_substr(trim($name) ?: 'Penyimpanan', 0, 120), 'kind' => $kind,
                'config' => $stored, 'is_default' => $makeDefault, 'created_by_user_id' => $userId,
            ]);
            $this->auditor->record('media.storage_provider_created', $householdId, 'storage_provider', $provider->id, ['kind' => $kind, 'default' => $makeDefault], $userId);

            return $provider;
        });
    }

    public function setDefault(string $userId, StorageProvider $provider): void
    {
        if (! $this->canManage($userId, $provider->household_id)) {
            throw new AuthorizationException('Anda tidak dapat mengelola penyimpanan.');
        }
        DB::transaction(function () use ($userId, $provider) {
            StorageProvider::query()->where('household_id', $provider->household_id)->update(['is_default' => false]);
            $provider->update(['is_default' => true]);
            $this->auditor->record('media.storage_provider_default', $provider->household_id, 'storage_provider', $provider->id, [], $userId);
        });
    }

    public function delete(string $userId, StorageProvider $provider): void
    {
        if (! $this->canManage($userId, $provider->household_id)) {
            throw new AuthorizationException('Anda tidak dapat mengelola penyimpanan.');
        }
        if (MediaAsset::query()->where('storage_provider_id', $provider->id)->exists()) {
            throw new DomainRuleViolation('Penyimpanan masih dipakai media; tidak dapat dihapus.', 'provider');
        }
        $this->auditor->record('media.storage_provider_deleted', $provider->household_id, 'storage_provider', $provider->id, [], $userId);
        $provider->delete();
    }

    /** Mencegah SSRF dasar: hanya https dan bukan host internal/IP privat. */
    private function assertSafeEndpoint(string $endpoint): void
    {
        $parts = parse_url($endpoint);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (($parts['scheme'] ?? '') !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new DomainRuleViolation('Endpoint harus berupa URL https yang valid.', 'endpoint');
        }
        if ($host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new DomainRuleViolation('Endpoint internal tidak diizinkan.', 'endpoint');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw new DomainRuleViolation('Endpoint internal tidak diizinkan.', 'endpoint');
        }
    }
}
