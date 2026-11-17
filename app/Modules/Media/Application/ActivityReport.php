<?php

declare(strict_types=1);

namespace App\Modules\Media\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Accounting\Contracts\ActivityExpenseReader;
use App\Modules\Accounting\Data\ActivityExpense;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Media\Models\ActivityRecord;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Planning\Contracts\EventDirectory;
use App\Modules\Planning\Data\EventSummary;
use App\Shared\Domain\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Laporan aktivitas akhir (PRD §14.2): menggabungkan peserta, acara kalender, pengeluaran (dari Accounting), media, dan tempat.
 * Hanya media yang boleh dilihat pemohon yang ikut; integrasi yang belum aktif ditandai, bukan menggagalkan laporan.
 */
final class ActivityReport
{
    public function __construct(
        private readonly MediaAccess $mediaAccess,
        private readonly PersonDirectory $people,
        private readonly Authorizer $authorizer,
    ) {}

    /**
     * @return array{
     *   activity: ActivityRecord, participants: list<string>, event: EventSummary|null,
     *   expenses: list<ActivityExpense>, expenseTotals: array<string, string>, expensesAvailable: bool, expensesRestricted: bool,
     *   media: list<MediaAsset>, mediaCounts: array<string, int>, hiddenMedia: int,
     *   places: list<array{name: string, lat: string|null, lng: string|null}>, links: list<array{title: string, url: string|null, provider: string}>,
     *   timeline: list<array{date: string, label: string}>, generatedAt: CarbonImmutable
     * }
     */
    public function build(string $userId, ActivityRecord $activity): array
    {
        $participantIds = DB::table('activity_participants')->where('activity_id', $activity->id)->pluck('person_id')->map(fn ($v) => (string) $v)->all();
        $names = array_values(array_map(fn ($p) => $p->fullName, $this->people->findMany($participantIds)));
        sort($names);

        [$expenses, $available] = $this->expenses($userId, $activity);
        $totals = [];
        foreach ($expenses as $expense) {
            $totals[$expense->currency] = Decimal::add($totals[$expense->currency] ?? '0', $expense->amount);
        }

        $all = MediaAsset::query()->where('household_id', $activity->household_id)->where('activity_id', $activity->id)->where('status', 'ready')
            ->orderByRaw('COALESCE(captured_at, created_at)')->get();
        $media = $all->filter(fn (MediaAsset $m) => $this->mediaAccess->canView($userId, $m))->values();
        $counts = [];
        foreach ($media as $m) {
            $counts[$m->type] = ($counts[$m->type] ?? 0) + 1;
        }

        $places = $activity->places()->get()->map(fn ($p) => ['name' => $p->name, 'lat' => $p->lat, 'lng' => $p->lng])->all();
        $links = $activity->externalLinks()->get()->map(fn ($l) => ['title' => (string) ($l->title ?? $l->external_id), 'url' => $l->safeUrl(), 'provider' => $l->provider])->all();
        $event = $this->event($userId, $activity);

        $timeline = [['date' => $activity->starts_on->format('Y-m-d'), 'label' => 'Aktivitas dimulai: '.$activity->title]];
        foreach ($expenses as $e) {
            $timeline[] = ['date' => $e->date, 'label' => sprintf('Pengeluaran: %s (%s %s)', $e->description, $e->currency, Decimal::round($e->amount, 2))];
        }
        foreach ($media as $m) {
            $timeline[] = ['date' => $m->takenAt()->format('Y-m-d'), 'label' => 'Media: '.$m->original_name];
        }
        if ($activity->ends_on !== null) {
            $timeline[] = ['date' => $activity->ends_on->format('Y-m-d'), 'label' => 'Aktivitas berakhir'];
        }
        usort($timeline, fn (array $a, array $b) => strcmp($a['date'], $b['date']));

        return [
            'activity' => $activity, 'participants' => $names, 'event' => $event,
            'expenses' => $expenses, 'expenseTotals' => $totals, 'expensesAvailable' => $available,
            'expensesRestricted' => ! $this->authorizer->allows($userId, 'finance.view', ResourceContext::household($activity->household_id)),
            'media' => $media->all(), 'mediaCounts' => $counts, 'hiddenMedia' => $all->count() - $media->count(),
            'places' => $places, 'links' => $links, 'timeline' => $timeline, 'generatedAt' => CarbonImmutable::now('UTC'),
        ];
    }

    /**
     * Pengeluaran hanya untuk pemohon yang berizin keuangan (finance.view): peserta aktivitas (mis. anak) tidak otomatis
     * boleh membaca catatan keuangan rumah tangga lewat laporan aktivitas.
     *
     * @return array{0: list<ActivityExpense>, 1: bool}
     */
    private function expenses(string $userId, ActivityRecord $activity): array
    {
        if (! app()->bound(ActivityExpenseReader::class)) {
            return [[], false];
        }
        if (! $this->authorizer->allows($userId, 'finance.view', ResourceContext::household($activity->household_id))) {
            return [[], false];
        }
        try {
            return [array_values(app(ActivityExpenseReader::class)->expensesFor($activity->household_id, $activity->id)), true];
        } catch (Throwable) {
            return [[], false];
        }
    }

    private function event(string $userId, ActivityRecord $activity): ?EventSummary
    {
        if ($activity->event_id === null || ! app()->bound(EventDirectory::class)) {
            return null;
        }

        return app(EventDirectory::class)->find($userId, $activity->household_id, $activity->event_id);
    }
}
