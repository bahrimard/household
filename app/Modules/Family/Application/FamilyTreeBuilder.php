<?php

declare(strict_types=1);

namespace App\Modules\Family\Application;

use Illuminate\Support\Facades\DB;

/**
 * Membangun pohon keluarga dari graf relasi (PRD §5.5). Tidak mengasumsikan biner/tunggal-orang-tua:
 * satu person bisa punya banyak orang tua, banyak pasangan, dan hubungan lain.
 *
 * Hasil:
 *  - 'root'        : simpul akar
 *  - 'ancestors'   : orang tua/wali (dan leluhur di atasnya) per tingkat
 *  - 'descendants' : keturunan bersarang (anak → cucu …), tiap simpul membawa pasangan & relasi lain
 */
final class FamilyTreeBuilder
{
    public function __construct(private readonly FamilyAccess $access) {}

    /** @return array<string, mixed>|null null bila person tidak boleh dilihat */
    public function build(string $viewerUserId, string $rootPersonId, int $up = 3, int $down = 4, ?string $typeKeyFilter = null): ?array
    {
        if (! $this->access->canView($viewerUserId, $rootPersonId)) {
            return null;
        }

        [$people, $edges] = $this->loadComponent($rootPersonId, $up + $down + 2);

        $visible = [];
        $canDetail = [];
        foreach (array_keys($people) as $id) {
            if ($this->access->canView($viewerUserId, $id)) {
                $visible[$id] = true;
                $canDetail[$id] = $this->access->canViewDetails($viewerUserId, $id);
            }
        }

        $byFrom = [];
        $byTo = [];
        foreach ($edges as $e) {
            if (! isset($visible[$e->from_person_id], $visible[$e->to_person_id])) {
                continue;
            }
            if ($typeKeyFilter !== null && $e->type_key !== $typeKeyFilter && ! $e->is_parental) {
                continue;
            }
            $byFrom[$e->from_person_id][] = $e;
            $byTo[$e->to_person_id][] = $e;
        }

        $node = fn (string $id) => $this->personNode($people[$id], $canDetail[$id] ?? false);

        // Leluhur: naik lewat relasi parental (to = person → from = orang tua).
        $ancestors = [];
        $frontier = [$rootPersonId];
        $seen = [$rootPersonId => true];
        for ($level = 1; $level <= $up && $frontier !== []; $level++) {
            $next = [];
            foreach ($frontier as $childId) {
                foreach ($byTo[$childId] ?? [] as $e) {
                    if (! $e->is_parental || isset($seen[$e->from_person_id])) {
                        continue;
                    }
                    $seen[$e->from_person_id] = true;
                    $next[] = $e->from_person_id;
                    $ancestors[$level][] = $node($e->from_person_id) + ['relation' => $this->edgeInfo($e, true), 'child_id' => $childId];
                }
            }
            $frontier = $next;
        }

        $descend = function (string $id, int $depth, array $path) use (&$descend, $byFrom, $byTo, $node): array {
            $n = $node($id);
            $n['spouses'] = [];
            $n['others'] = [];
            $n['children'] = [];

            foreach (array_merge($byFrom[$id] ?? [], $byTo[$id] ?? []) as $e) {
                $otherId = $e->from_person_id === $id ? $e->to_person_id : $e->from_person_id;
                $outgoing = $e->from_person_id === $id;

                if ($e->is_parental) {
                    if ($outgoing && $depth > 0 && ! isset($path[$otherId])) {
                        $n['children'][] = $descend($otherId, $depth - 1, $path + [$otherId => true]) + ['relation' => $this->edgeInfo($e, false)];
                    }

                    continue;
                }
                $entry = $node($otherId) + ['relation' => $this->edgeInfo($e, ! $outgoing)];
                if ($e->type_key === 'spouse') {
                    $n['spouses'][] = $entry;
                } else {
                    $n['others'][] = $entry;
                }
            }

            return $n;
        };

        return [
            'root' => $node($rootPersonId),
            'ancestors' => $ancestors,
            'descendants' => $descend($rootPersonId, $down, [$rootPersonId => true]),
        ];
    }

    /**
     * Linimasa perubahan relasi untuk person-person yang terlihat oleh viewer.
     *
     * @return list<array<string, mixed>>
     */
    public function timeline(string $viewerUserId, string $rootPersonId): array
    {
        if (! $this->access->canView($viewerUserId, $rootPersonId)) {
            return [];
        }
        [$people, $edges] = $this->loadComponent($rootPersonId, 4);

        $events = [];
        foreach ($edges as $e) {
            if (! $this->access->canView($viewerUserId, $e->from_person_id) || ! $this->access->canView($viewerUserId, $e->to_person_id)) {
                continue;
            }
            $from = (string) $people[$e->from_person_id]->full_name;
            $to = (string) $people[$e->to_person_id]->full_name;
            if ($e->start_date) {
                $events[] = ['date' => (string) $e->start_date, 'text' => "{$from} — {$e->label} — {$to} dimulai", 'relationship_id' => (string) $e->id];
            }
            if ($e->end_date) {
                $events[] = ['date' => (string) $e->end_date, 'text' => "{$from} — {$e->label} — {$to} berakhir", 'relationship_id' => (string) $e->id];
            }
        }

        return collect($events)->sortBy('date')->values()->all();
    }

    /**
     * Muat komponen terhubung (BFS) dengan batas kedalaman agar graf besar tidak membebani.
     *
     * @return array{0: array<string, object>, 1: list<object>}
     */
    private function loadComponent(string $rootId, int $maxDepth): array
    {
        $ids = [$rootId => true];
        $frontier = [$rootId];
        $edges = [];
        $edgeSeen = [];

        for ($depth = 0; $depth < $maxDepth && $frontier !== []; $depth++) {
            $rows = DB::table('relationships as r')
                ->join('relationship_types as t', 't.id', '=', 'r.relationship_type_id')
                ->where(fn ($q) => $q->whereIn('r.from_person_id', $frontier)->orWhereIn('r.to_person_id', $frontier))
                ->get(['r.id', 'r.from_person_id', 'r.to_person_id', 'r.start_date', 'r.end_date', 'r.status', 'r.verification_status',
                    't.key as type_key', 't.label', 't.inverse_label', 't.is_parental', 't.is_symmetric', 't.category']);

            $frontier = [];
            foreach ($rows as $row) {
                if (isset($edgeSeen[$row->id])) {
                    continue;
                }
                $edgeSeen[$row->id] = true;
                $edges[] = $row;
                foreach ([$row->from_person_id, $row->to_person_id] as $pid) {
                    if (! isset($ids[$pid])) {
                        $ids[$pid] = true;
                        $frontier[] = $pid;
                    }
                }
            }
            if (count($ids) > 500) {
                break;
            }
        }

        $people = DB::table('persons')->whereIn('id', array_keys($ids))->whereNull('deleted_at')->get()->keyBy('id')->all();
        $edges = array_values(array_filter($edges, fn ($e) => isset($people[$e->from_person_id], $people[$e->to_person_id])));

        return [$people, $edges];
    }

    /** @return array<string, mixed> */
    private function personNode(object $p, bool $detail): array
    {
        return [
            'id' => $p->id,
            'name' => $p->full_name,
            'detail' => $detail,
            'birth_date' => $detail ? $p->birth_date : null,
            'death_date' => $detail ? $p->death_date : null,
            'is_deceased' => (bool) $p->is_deceased,
            'gender' => $detail ? $p->gender : null,
        ];
    }

    /** @return array<string, mixed> */
    private function edgeInfo(object $e, bool $otherIsFrom): array
    {
        return [
            'id' => $e->id,
            'type' => $e->type_key,
            'label' => $e->is_symmetric || $otherIsFrom ? $e->label : $e->inverse_label,
            'category' => $e->category,
            'start_date' => $e->start_date,
            'end_date' => $e->end_date,
            'status' => $e->status,
            'verification' => $e->verification_status,
        ];
    }
}
