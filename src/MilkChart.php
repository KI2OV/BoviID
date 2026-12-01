<?php
declare(strict_types=1);

/**
 * Server-rendered SVG line chart for milk tests.
 * No JavaScript and no chart library: the chart works offline and inside a cached page.
 */
final class MilkChart
{
    /**
     * @param array<int, array{test_date?: string, milk_kg?: mixed}> $tests newest first (as the passport loads them)
     */
    public static function render(array $tests, int $limit = 16): string
    {
        $rows = [];
        foreach ($tests as $row) {
            if (($row['milk_kg'] ?? null) === null || ($row['test_date'] ?? null) === null) {
                continue;
            }
            $rows[] = [
                'date' => (string)$row['test_date'],
                'value' => (float)$row['milk_kg'],
            ];
        }
        // Newest first in the query; the chart reads left to right.
        $rows = array_reverse($rows);
        if (count($rows) > $limit) {
            $rows = array_slice($rows, -$limit);
        }
        $count = count($rows);
        if ($count < 2) {
            return '<p class="muted">Недостаточно данных для графика: нужно минимум две контрольные дойки.</p>';
        }

        $width = 640;
        $height = 220;
        $left = 46;
        $right = 14;
        $top = 16;
        $bottom = 30;
        $plotW = $width - $left - $right;
        $plotH = $height - $top - $bottom;

        $values = array_column($rows, 'value');
        $min = min($values);
        $max = max($values);
        if ($max - $min < 0.5) {
            $max += 1.0;
            $min -= 1.0;
        }
        $pad = ($max - $min) * 0.12;
        $min = max(0.0, $min - $pad); // milk yield never goes below zero
        $max += $pad;

        $points = [];
        foreach ($rows as $i => $row) {
            $x = $left + $plotW * $i / ($count - 1);
            $y = $top + $plotH * (1 - (($row['value'] - $min) / ($max - $min)));
            $points[] = [$x, $y, $row];
        }

        $polyline = implode(' ', array_map(
            static fn (array $p): string => round($p[0], 1) . ',' . round($p[1], 1),
            $points
        ));
        $area = $points[0][0] . ',' . ($top + $plotH) . ' ' . $polyline . ' '
            . $points[$count - 1][0] . ',' . ($top + $plotH);

        $svg = '<svg class="milk-chart" viewBox="0 0 ' . $width . ' ' . $height . '" role="img" '
            . 'aria-label="График удоев по контрольным дойкам" preserveAspectRatio="xMidYMid meet">';

        // Horizontal grid and y labels.
        for ($i = 0; $i <= 3; $i++) {
            $y = $top + $plotH * $i / 3;
            $label = $max - ($max - $min) * $i / 3;
            $svg .= '<line x1="' . $left . '" y1="' . round($y, 1) . '" x2="' . ($width - $right)
                . '" y2="' . round($y, 1) . '" class="chart-grid"/>';
            $svg .= '<text x="' . ($left - 8) . '" y="' . round($y + 4, 1)
                . '" class="chart-label" text-anchor="end">' . round($label) . '</text>';
        }

        $svg .= '<polygon points="' . $area . '" class="chart-area"/>';
        $svg .= '<polyline points="' . $polyline . '" class="chart-line"/>';

        foreach ($points as [$x, $y, $row]) {
            $title = fmt_date($row['date']) . ': ' . fmt_num($row['value'], 1) . ' кг';
            $svg .= '<circle cx="' . round($x, 1) . '" cy="' . round($y, 1) . '" r="4" class="chart-dot">'
                . '<title>' . e($title) . '</title></circle>';
        }

        // First and last date labels.
        $first = $points[0];
        $last = $points[$count - 1];
        $svg .= '<text x="' . round($first[0], 1) . '" y="' . ($height - 8)
            . '" class="chart-label" text-anchor="start">' . e(fmt_date($first[2]['date'])) . '</text>';
        $svg .= '<text x="' . round($last[0], 1) . '" y="' . ($height - 8)
            . '" class="chart-label" text-anchor="end">' . e(fmt_date($last[2]['date'])) . '</text>';

        $svg .= '</svg>';
        return $svg;
    }
}
