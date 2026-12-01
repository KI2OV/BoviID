<?php
declare(strict_types=1);

/**
 * Read-only queries for the herd summary API.
 */
final class HerdRepository
{
    /**
     * All herd_groups.kind values from AGENTS.md, in presentation order.
     * Domain enumeration (not an access rule); kinds are reported even with zero animals.
     */
    private const KINDS = ['calf', 'bull', 'heifer', 'pregnant_heifer', 'dry', 'dairy', 'hospital', 'other'];

    private int $farmId;

    public function __construct()
    {
        $this->farmId = (int)cfg('farm_id', 1);
    }

    public function summary(): array
    {
        $farm = $this->farmId;

        // Same "disposed" definition as the dashboard; "other" covers status 'other',
        // so total = in_herd + disposed + other.
        $totals = Db::one(
            "SELECT COUNT(*) AS total,
                    COALESCE(SUM(status = 'in_herd'), 0) AS in_herd,
                    COALESCE(SUM(status IN ('sold','culled','died')), 0) AS disposed,
                    COALESCE(SUM(status = 'other'), 0) AS other
               FROM animals WHERE farm_id = ?",
            [$farm]
        );

        // Head counts per group, in_herd animals only.
        $groups = Db::all(
            "SELECT g.id, g.name, g.kind, COUNT(a.id) AS cnt
               FROM herd_groups g
               LEFT JOIN animals a ON a.group_id = g.id AND a.farm_id = g.farm_id AND a.status = 'in_herd'
              WHERE g.farm_id = ?
              GROUP BY g.id, g.name, g.kind
              ORDER BY g.sort_order, g.name",
            [$farm]
        );

        // Head counts per group kind, zero-filled so every kind is present.
        $byKind = array_fill_keys(self::KINDS, 0);
        foreach (Db::all(
            "SELECT g.kind AS kind, COUNT(a.id) AS cnt
               FROM animals a
               JOIN herd_groups g ON g.id = a.group_id AND g.farm_id = a.farm_id
              WHERE a.farm_id = ? AND a.status = 'in_herd'
              GROUP BY g.kind",
            [$farm]
        ) as $row) {
            $byKind[$row['kind']] = (int)$row['cnt'];
        }

        // in_herd animals without a group, reported separately.
        $ungrouped = (int)Db::value(
            "SELECT COUNT(*) FROM animals WHERE farm_id = ? AND status = 'in_herd' AND group_id IS NULL",
            [$farm]
        );

        return [
            'totals' => [
                'total' => (int)($totals['total'] ?? 0),
                'in_herd' => (int)($totals['in_herd'] ?? 0),
                'disposed' => (int)($totals['disposed'] ?? 0),
                'other' => (int)($totals['other'] ?? 0),
            ],
            'groups' => array_map(
                static fn (array $g): array => [
                    'id' => (int)$g['id'],
                    'name' => $g['name'],
                    'kind' => $g['kind'],
                    'cnt' => (int)$g['cnt'],
                ],
                $groups
            ),
            'by_kind' => $byKind,
            'ungrouped_in_herd' => $ungrouped,
            'history_gaps' => HistoryChecker::counts(),
        ];
    }
}
