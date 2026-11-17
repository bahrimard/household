<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Reporting\Data\ReportLink;
use App\Modules\Reporting\Models\ReportDefinition;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Routing\Exceptions\UrlGenerationException;
use Illuminate\Support\Collection;

/** Laporan tersimpan/kustom: nama + laporan modul lain + parameter, milik pengguna atau dibagikan ke rumah tangga. */
final class SavedReportService
{
    public const MAX_PARAMETERS = 20;

    public function __construct(private readonly ReportCatalog $catalog, private readonly Auditor $auditor) {}

    /**
     * Parameter sederhana: satu baris "kunci=nilai". Kunci huruf kecil/angka/garis bawah; nilai maksimal 200 karakter.
     *
     * @return array<string, string>
     */
    public static function parseParameters(?string $text): array
    {
        $params = [];
        foreach (preg_split('/\R/u', (string) $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (! str_contains($line, '=')) {
                throw new DomainRuleViolation('Parameter harus berformat kunci=nilai (satu per baris).', 'parameters');
            }
            [$key, $value] = array_map('trim', explode('=', $line, 2));
            if (preg_match('/^[a-z][a-z0-9_]{0,39}$/', $key) !== 1) {
                throw new DomainRuleViolation('Kunci parameter hanya boleh huruf kecil, angka, dan garis bawah.', 'parameters');
            }
            if (mb_strlen($value) > 200) {
                throw new DomainRuleViolation('Nilai parameter terlalu panjang (maks. 200 karakter).', 'parameters');
            }
            $params[$key] = $value;
        }
        if (count($params) > self::MAX_PARAMETERS) {
            throw new DomainRuleViolation('Terlalu banyak parameter (maks. '.self::MAX_PARAMETERS.').', 'parameters');
        }

        return $params;
    }

    /** @param  array<string, string>  $parameters */
    public function create(string $userId, string $householdId, string $name, string $reportKey, array $parameters, string $visibility): ReportDefinition
    {
        if (! in_array($visibility, ['personal', 'household'], true)) {
            throw new DomainRuleViolation('Visibilitas tidak valid.', 'visibility');
        }
        if ($this->catalog->find($userId, $householdId, $reportKey) === null) {
            throw new DomainRuleViolation('Laporan tidak tersedia untuk Anda.', 'report_key');
        }

        $definition = ReportDefinition::query()->create([
            'household_id' => $householdId, 'user_id' => $userId, 'name' => trim($name),
            'report_key' => $reportKey, 'parameters' => $parameters, 'visibility' => $visibility,
        ]);
        $this->auditor->record('report.saved', $householdId, 'report_definition', $definition->id, ['report_key' => $reportKey, 'visibility' => $visibility], $userId);

        return $definition;
    }

    /**
     * Laporan tersimpan yang boleh dibuka pengguna: miliknya + yang dibagikan ke rumah tangga, selama laporan
     * dasarnya masih diizinkan baginya.
     *
     * @return Collection<int, array{definition: ReportDefinition, link: ReportLink, url: string}>
     */
    public function listFor(string $userId, string $householdId): Collection
    {
        return ReportDefinition::query()->where('household_id', $householdId)
            ->where(fn ($q) => $q->where('user_id', $userId)->orWhere('visibility', 'household'))
            ->orderBy('name')->get()
            ->map(fn (ReportDefinition $d) => $this->resolve($d, $userId, $householdId))
            ->filter()->values();
    }

    /**
     * @return array{definition: ReportDefinition, link: ReportLink, url: string}
     *
     * @throws AuthorizationException
     */
    public function open(string $userId, string $householdId, string $definitionId): array
    {
        /** @var ReportDefinition $definition */
        $definition = ReportDefinition::query()->where('household_id', $householdId)->whereKey($definitionId)->firstOrFail();
        if ($definition->user_id !== $userId && $definition->visibility !== 'household') {
            throw new AuthorizationException('Laporan tersimpan ini bersifat pribadi.');
        }

        return $this->resolve($definition, $userId, $householdId)
            ?? throw new AuthorizationException('Anda tidak lagi memiliki akses ke laporan ini.');
    }

    public function delete(string $userId, string $householdId, string $definitionId): void
    {
        /** @var ReportDefinition $definition */
        $definition = ReportDefinition::query()->where('household_id', $householdId)->whereKey($definitionId)->firstOrFail();
        if ($definition->user_id !== $userId) {
            throw new AuthorizationException('Hanya pembuat yang dapat menghapus laporan tersimpan.');
        }

        $definition->delete();
        $this->auditor->record('report.deleted', $householdId, 'report_definition', $definitionId, [], $userId);
    }

    /** @return array{definition: ReportDefinition, link: ReportLink, url: string}|null */
    private function resolve(ReportDefinition $definition, string $userId, string $householdId): ?array
    {
        $link = $this->catalog->find($userId, $householdId, $definition->report_key);
        if ($link === null) {
            return null;
        }

        try {
            $url = route($link->routeName, $definition->parameters);
        } catch (UrlGenerationException) {
            return null;
        }

        return ['definition' => $definition, 'link' => $link, 'url' => $url];
    }
}
