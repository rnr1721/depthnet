<?php

namespace App\Services\Agent\Capabilities\Home\History;

use App\Services\Agent\Capabilities\Home\DTO\EntityRef;
use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use App\Services\Agent\Capabilities\Home\Format\BinaryLabels;

/**
 * Turns recorder rows into a judgement. Pure: rows and the window in, a
 * HistorySummary out.
 *
 * The verdict logic (flat / step / trend / unresolved, noise floor, minimum
 * span, UNKNOWN as an answer) is Ada's, from her historian. The recorder
 * stores CHANGES, not samples, so the step function is resampled onto a
 * regular grid before fitting — a long flat stretch weighs what it lasted.
 */
class HistoryAnalyzer
{
    public const GRID        = 96;    // resampling points per window
    public const MIN_GRID    = 300;   // seconds between grid points, at least
    public const MIN_SPAN    = 1.0;   // hours: any flat/trend claim needs this much
    public const NOISE_SIGMA = 3.0;   // "real" means at least this many noise widths
    public const LATE_START  = 600;   // history starting later than this is flagged
    public const MIN_GAP     = 60;    // shorter unavailable blips are not listed

    private const UNKNOWN = ['unavailable', 'unknown'];

    /** @param list<EntityState> $rows */
    public function analyze(EntityRef $ref, array $rows, int $start, int $end): HistorySummary
    {
        if ($rows === []) {
            return new HistorySummary($ref, $start, $end, HistorySummary::EMPTY);
        }

        // Change points [ts, state], deduplicated: rows that changed only an
        // attribute would otherwise count as extra openings.
        $points = [];
        foreach ($rows as $row) {
            $t = $row->lastChanged ?? $row->lastUpdated;
            if ($t !== null) {
                $points[] = [$t->getTimestamp(), $row->state];
            }
        }
        usort($points, fn ($a, $b) => $a[0] <=> $b[0]);
        $points = array_values(array_filter(
            $points,
            fn ($p, $i) => $i === 0 || $p[1] !== $points[$i - 1][1],
            ARRAY_FILTER_USE_BOTH,
        ));

        if ($points === []) {
            return new HistorySummary($ref, $start, $end, HistorySummary::UNREADABLE);
        }

        $t0       = max($start, $points[0][0]);
        $t1       = $end;
        $beginsAt = $points[0][0] > $start + self::LATE_START ? $points[0][0] : null;

        // Segments [from, to, state], clipped to the window.
        $segments = [];
        foreach ($points as $i => [$t, $s]) {
            $to         = $points[$i + 1][0] ?? $t1;
            $segments[] = [max($t, $t0), min($to, $t1), $s];
        }

        $gaps = [];
        foreach ($segments as [$from, $to, $s]) {
            if (in_array($s, self::UNKNOWN, true) && $to - $from >= self::MIN_GAP) {
                $gaps[] = [$s, $from, $to];
            }
        }

        $deviceClass = $rows[0]->deviceClass();
        $unit        = $rows[0]->unit();

        if ($ref->domain() === 'binary_sensor') {
            return new HistorySummary($ref, $start, $end, HistorySummary::OK, $beginsAt, $gaps,
                binary: $this->binary($ref, $deviceClass, $segments));
        }

        return new HistorySummary($ref, $start, $end, HistorySummary::OK, $beginsAt, $gaps,
            numeric: $this->numeric($segments, $points, $unit, $deviceClass, $t0, $t1));
    }

    /** @return array<string, mixed> */
    protected function binary(EntityRef $ref, ?string $deviceClass, array $segments): array
    {
        [$off, $on] = BinaryLabels::for($ref, $deviceClass);

        $ons = array_values(array_filter($segments, fn ($s) => $s[2] === 'on' && $s[1] > $s[0]));
        $out = ['on_label' => $on, 'off_label' => $off, 'ons' => array_map(fn ($s) => [$s[0], $s[1]], $ons)];

        if ($ons === []) {
            return $out + ['known_off' => array_filter($segments, fn ($s) => $s[2] === 'off') !== []];
        }

        $longest = $ons[0];
        foreach ($ons as $s) {
            if ($s[1] - $s[0] > $longest[1] - $longest[0]) {
                $longest = $s;
            }
        }

        return $out + [
            'total'   => array_sum(array_map(fn ($s) => $s[1] - $s[0], $ons)),
            'longest' => [$longest[0], $longest[1]],
        ];
    }

    /** @return array<string, mixed> */
    protected function numeric(array $segments, array $points, ?string $unit, ?string $class, int $t0, int $t1): array
    {
        $numeric = array_values(array_filter($points, fn ($p) => is_numeric($p[1])));
        if ($numeric === []) {
            return ['unit' => $unit, 'states_seen' => array_values(array_unique(array_map(fn ($p) => $p[1], $points)))];
        }

        $step = max(self::MIN_GRID, (int) (($t1 - $t0) / self::GRID));
        $pts  = [];
        $si   = 0;
        for ($g = $t0; $g <= $t1; $g += $step) {
            while ($si + 1 < count($segments) && $segments[$si][1] <= $g) {
                $si++;
            }
            $s = $segments[$si][2];
            if (is_numeric($s)) {
                $pts[] = [($g - $t0) / 3600, (float) $s, $g];
            }
        }

        $values     = array_map(fn ($p) => (float) $p[1], $numeric);
        $changes    = 0;
        $lastChange = null;
        for ($i = 1; $i < count($numeric); $i++) {
            if ((float) $numeric[$i][1] !== (float) $numeric[$i - 1][1]) {
                $changes++;
                $lastChange = $numeric[$i][0];
            }
        }

        $out = [
            'unit'        => $unit,
            'min'         => min($values),
            'max'         => max($values),
            'changes'     => $changes,
            'last_change' => $lastChange,
        ];

        // The first point is the state at the window start, not a change:
        // "no change" means "not for at least the whole window".
        if ($lastChange === null) {
            $continuous = in_array($class, ['temperature', 'humidity'], true) || in_array($unit, ['°C', '°F'], true);

            return $out + ['verdict' => new Verdict(Verdict::FROZEN, ['span' => $t1 - $t0, 'continuous' => $continuous])];
        }

        return $out + ['verdict' => $this->verdict($pts, $numeric, $this->noise($unit, $class, $values))];
    }

    /**
     * @param array<int, array{0: float, 1: float, 2: int}> $pts grid: [hours, value, ts]
     */
    protected function verdict(array $pts, array $numeric, float $noise): Verdict
    {
        if (count($pts) < 2) {
            return new Verdict(Verdict::TOO_FEW);
        }

        $span = $pts[count($pts) - 1][0] - $pts[0][0];
        $ys   = array_column($pts, 1);
        $sp   = max($ys) - min($ys);

        if ($span < self::MIN_SPAN) {
            return new Verdict(Verdict::TOO_SHORT, ['span' => $span]);
        }

        if ($sp < self::NOISE_SIGMA * $noise) {
            return new Verdict(Verdict::FLAT, ['spread' => $sp, 'span' => $span]);
        }

        [$slope, $r2, $rssLin] = $this->linFit($pts);
        $change = $slope * $span;

        $st = $this->bestStep($ys);
        if ($st !== null && abs($st[0]) >= self::NOISE_SIGMA * $noise && $st[2] < 0.5 * $rssLin) {
            [$delta, $k] = $st;
            $a     = $pts[$k - 1][2];
            $b     = $pts[$k][2];
            $inner = array_values(array_filter($numeric, fn ($p) => $p[0] > $a && $p[0] <= $b));

            return new Verdict(Verdict::STEP, [
                'delta'  => $delta,
                'at'     => count($inner) === 1 ? $inner[0][0] : null,
                'from'   => $a,
                'to'     => $b,
                // Only the last reading at the new level: could be an outlier.
                'lonely' => count($pts) - $k <= 1,
            ]);
        }

        if (abs($change) >= self::NOISE_SIGMA * $noise && $r2 >= 0.7) {
            return new Verdict(Verdict::TREND, ['slope' => $slope, 'change' => $change, 'span' => $span, 'r2' => $r2]);
        }

        return new Verdict(Verdict::UNRESOLVED, ['change' => $change, 'span' => $span, 'r2' => $r2, 'spread' => $sp]);
    }

    /** @return array{0: float, 1: float, 2: float} slope, r², residual SS */
    protected function linFit(array $pts): array
    {
        $n  = count($pts);
        $mx = array_sum(array_column($pts, 0)) / $n;
        $my = array_sum(array_column($pts, 1)) / $n;

        $sxx = $sxy = $sst = 0.0;
        foreach ($pts as [$x, $y]) {
            $sxx += ($x - $mx) ** 2;
            $sxy += ($x - $mx) * ($y - $my);
            $sst += ($y - $my) ** 2;
        }
        $s = $sxx > 0 ? $sxy / $sxx : 0.0;

        $rss = 0.0;
        foreach ($pts as [$x, $y]) {
            $rss += ($y - ($my + $s * ($x - $mx))) ** 2;
        }

        return [$s, $sst > 0 ? 1 - $rss / $sst : 0.0, $rss];
    }

    /** Best single change point: [delta, k, rss], at least 2 points on the left. O(n). */
    protected function bestStep(array $ys): ?array
    {
        $n = count($ys);
        if ($n < 3) {
            return null;
        }

        $ps = $pq = [0.0];
        foreach ($ys as $i => $y) {
            $ps[$i + 1] = $ps[$i] + $y;
            $pq[$i + 1] = $pq[$i] + $y * $y;
        }

        $best = null;
        for ($k = 2; $k < $n; $k++) {
            $sa  = $ps[$k];
            $sb  = $ps[$n] - $sa;
            $rss = ($pq[$k] - $sa * $sa / $k) + (($pq[$n] - $pq[$k]) - $sb * $sb / ($n - $k));
            if ($best === null || $rss < $best[2]) {
                $best = [$sb / ($n - $k) - $sa / $k, $k, $rss];
            }
        }

        return $best;
    }

    /** What a reading's wobble is: known units, else twice the finest step seen. */
    protected function noise(?string $unit, ?string $class, array $values): float
    {
        if ($class === 'temperature' || $unit === '°C') {
            return 0.2;
        }
        if ($unit === '°F') {
            return 0.4;
        }
        if ($class === 'humidity') {
            return 1.0;
        }

        $distinct = array_values(array_unique(array_map(fn ($v) => round($v, 4), $values)));
        sort($distinct);
        $res = null;
        for ($i = 1; $i < count($distinct); $i++) {
            $d   = $distinct[$i] - $distinct[$i - 1];
            $res = $res === null ? $d : min($res, $d);
        }

        return $res !== null ? 2 * $res : 0.0;
    }
}
