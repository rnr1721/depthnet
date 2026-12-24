<?php

namespace App\Services\Agent\Capabilities\Home\Format;

use App\Services\Agent\Capabilities\Home\Alerts\Alert;
use App\Services\Agent\Capabilities\Home\Camera\SettleResult;
use App\Services\Agent\Capabilities\Home\DTO\Ack;
use App\Services\Agent\Capabilities\Home\DTO\AlertReport;
use App\Services\Agent\Capabilities\Home\DTO\CamerasReport;
use App\Services\Agent\Capabilities\Home\DTO\Doubt;
use App\Services\Agent\Capabilities\Home\DTO\FrameCheck;
use App\Services\Agent\Capabilities\Home\DTO\PtzState;
use App\Services\Agent\Capabilities\Home\DTO\Reading;
use App\Services\Agent\Capabilities\Home\DTO\ReadingsReport;
use App\Services\Agent\Capabilities\Home\DTO\TurnCommand;
use App\Services\Agent\Capabilities\Home\DTO\TurnResult;
use App\Services\Agent\Capabilities\Home\Events\HomeEvent;
use App\Services\Agent\Capabilities\Home\History\HistoryReport;
use App\Services\Agent\Capabilities\Home\History\HistorySummary;
use App\Services\Agent\Capabilities\Home\History\Verdict;
use App\Services\Agent\Capabilities\Home\HomeException;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * Every word the agent reads about the house. HomeService returns data; this
 * is the one place that phrases it, so wording changes in one file.
 *
 * Rule: every value comes with its age, and "unknown" is said out loud
 * rather than replaced by the neighbouring value.
 */
class HomeFormatter
{
    public function __construct(
        protected ClockInterface $clock,
        protected string $timezone = 'UTC',
    ) {
    }

    public function error(HomeException $e): string
    {
        return 'Error: ' . $e->getMessage() . '.';
    }

    // ── Overview ─────────────────────────────────────────────────────────────

    public function cameras(CamerasReport $r): string
    {
        $lines = ['Cameras:'];
        if ($r->cameras === []) {
            $lines[] = '  (none)';
        }

        foreach ($r->cameras as $cam) {
            $line = '  ' . $cam->ref->alias;
            if ($cam->ref->covers !== null) {
                $line .= " (sees: {$cam->ref->covers})";
            }
            if ($cam->ptz !== null) {
                if ($cam->ptz->hasPosition()) {
                    $line .= ' — ' . $this->position($cam->ptz) . ' (position sensor, polled by HA)';
                }
                $line .= ' — positions: home' . ($cam->ptz->presets ? ', ' . implode(', ', $cam->ptz->presets) : '');
            }
            $lines[] = $line;
        }

        if ($r->error !== null) {
            $lines[] = "  (turning details unavailable: {$r->error})";
        }

        $lines[] = 'Sensors: ' . ($r->sensors ? implode(', ', $r->sensors) : '(none)');

        return implode("\n", $lines);
    }

    // ── Sensors ──────────────────────────────────────────────────────────────

    public function readings(ReadingsReport $r): string
    {
        if ($r->readings === [] && $r->unknown === []) {
            return 'No sensors configured.';
        }

        $lines = [];
        foreach ($r->readings as $reading) {
            $lines[] = $reading->ref->alias . ': ' . $this->reading($reading);
        }
        foreach ($r->unknown as $alias) {
            $lines[] = "{$alias}: unknown sensor";
        }

        return implode("\n", $lines);
    }

    public function reading(Reading $r): string
    {
        $state = $r->state;
        if ($state === null) {
            return 'not found in Home Assistant';
        }

        $value = $state->domain() === 'binary_sensor'
            ? BinaryLabels::label($r->ref, $state->deviceClass(), $state->state)
            : $state->state;

        $since = $state->lastChanged !== null ? 'changed ' . $this->ago($state->lastChanged) : '';
        $name  = $state->friendlyName();
        $text  = trim($value . ' ' . ($state->unit() ?? ''))
            . match (true) {
                $name !== null && $since !== '' => " ({$name}, {$since})",
                $name !== null                  => " ({$name})",
                $since !== ''                   => ", {$since}",
                default                         => '',
            };

        if ($state->isUnknown()) {
            return "{$text} — ⚠ no data";
        }

        return $r->doubt !== null ? $text . ' — ' . $this->doubt($r->doubt) : $text;
    }

    public function doubt(Doubt $d): string
    {
        if ($d->kind === Doubt::STALE) {
            return '⚠ STALE: no report for ' . $this->hours($d->hours) . ' — this is the last value before it went silent';
        }

        $note = $d->source === 'ha' ? ' (held time from HA, which resets on reconnects — may be longer)' : '';

        return '? SUSPECT: same value for ' . $this->hours($d->hours) . $note
            . ' while reports keep coming — a very stable room, or an old value being re-sent; unknown which';
    }

    // ── Alerts ───────────────────────────────────────────────────────────────

    public function alerts(AlertReport $r): string
    {
        if ($r->isQuiet()) {
            return 'All quiet: every sensor reports, nothing left open, batteries fine.';
        }

        $out = $r->active === [] ? ['Nothing new.'] : array_map(fn (Alert $a) => $this->alertLine($a), $r->active);

        if ($r->acknowledged !== []) {
            $out[] = 'Acknowledged (still true, quiet until the date):';
            foreach ($r->acknowledged as ['alert' => $alert, 'ack' => $ack]) {
                $out[] = '  ' . $this->alertLine($alert) . ' (' . $this->ackTerms($ack) . ')';
            }
        }

        return implode("\n", $out);
    }

    /**
     * For [[home_alerts]]: EMPTY when all is well — empty means exactly one
     * thing, checked and nothing to report. Acknowledged items stay on one
     * quiet line, so the agent keeps the agreement in mind.
     */
    public function alertsBlock(AlertReport $r): string
    {
        $lines = array_map(fn (Alert $a) => $this->alertLine($a), $r->active);

        if ($r->acknowledged !== []) {
            $lines[] = 'acknowledged, quiet for now: ' . implode('; ', array_map(
                fn ($x) => $this->alertLine($x['alert']) . ' (' . $this->ackTerms($x['ack']) . ')',
                $r->acknowledged,
            ));
        }

        if ($lines === []) {
            // Never empty: an empty block can't be told apart from a missing
            // placeholder or a check that never ran. Quiet says so, with when.
            return 'Home: checked ' . $this->local($r->checkedAt)->format('H:i') . ' — all quiet.';
        }

        return "Home:\n- " . implode("\n- ", $lines);
    }

    /** What [[home_alerts]] says when the house could not be checked. Never empty. */
    public function alertsUnchecked(): string
    {
        return 'Home: alerts unavailable — Home Assistant unreachable, the house was NOT checked.';
    }

    /** [[home_alerts]] for an agent whose house is not wired up. Never empty. */
    public function alertsNotConfigured(bool $pluginEnabled): string
    {
        return $pluginEnabled
            ? 'Home: NOT checked — Home Assistant is not configured (Capabilities → Home).'
            : 'Home: NOT checked — the home plugin is off for this agent.';
    }

    public function alertLine(Alert $a): string
    {
        return $a->alias . ': ' . $this->alert($a);
    }

    public function alert(Alert $a): string
    {
        return match ($a->kind) {
            Alert::MISSING         => $a->get('group') === 'battery'
                ? 'battery sensor not found in Home Assistant'
                : 'not found in Home Assistant',
            Alert::UNAVAILABLE     => (string) $a->get('state'),
            Alert::STALE,
            Alert::SUSPECT         => $this->doubt($a->get('doubt'))
                . ' (last value ' . trim($a->get('value') . ' ' . ($a->get('unit') ?? '')) . ')',
            Alert::OPEN            => $a->get('label') . ' for ' . $this->hours((float) $a->get('hours'))
                . ' (since HA last saw it change)',
            Alert::BATTERY_LOW     => 'battery ' . round((float) $a->get('level')) . '%',
            Alert::BATTERY_UNKNOWN => 'battery level ' . $a->get('level') . ' — unknown, not fine',
            default                => $a->kind,
        };
    }

    public function ack(Ack $ack): string
    {
        return $ack->alias . ': acknowledged — ' . $this->ackTerms($ack)
            . '. Still shown, quietly; loud again when the time is up. Cleared by itself once the problem is gone.';
    }

    /** @param array<string, Ack> $acks */
    public function acknowledgements(array $acks): string
    {
        if ($acks === []) {
            return 'No acknowledgements.';
        }

        return implode("\n", array_map(fn (Ack $a) => "{$a->alias}: " . $this->ackTerms($a), $acks));
    }

    public function ackRemoved(string $alias, bool $existed): string
    {
        return $existed
            ? "{$alias}: acknowledgement removed — alerts are loud again."
            : "{$alias}: there was no acknowledgement.";
    }

    public function ackTerms(Ack $ack): string
    {
        $text = 'until ' . $this->local($ack->until)->format('D d.m H:i');

        return $ack->note !== '' ? "{$text} — \"{$ack->note}\"" : $text;
    }

    // ── History ──────────────────────────────────────────────────────────────

    public function history(HistoryReport $r): string
    {
        $now = [];
        foreach ($r->now->readings as $reading) {
            $now[$reading->ref->alias] = $this->reading($reading);
        }

        return implode("\n\n", array_map(
            fn (HistorySummary $s) => $this->summary($s, $now[$s->ref->alias] ?? null),
            $r->summaries,
        ));
    }

    public function summary(HistorySummary $s, ?string $now = null): string
    {
        $lines = [$s->ref->alias . ' — last ' . $this->hours($s->hours()) . ' (HA history):'];
        if ($now !== null) {
            $lines[] = '  now: ' . $now;
        }

        if ($s->status === HistorySummary::EMPTY) {
            $lines[] = '  UNKNOWN — no history in this window (recorder excludes it, or it never reported).';
            return implode("\n", $lines);
        }
        if ($s->status === HistorySummary::UNREADABLE) {
            $lines[] = '  UNKNOWN — history came back unreadable.';
            return implode("\n", $lines);
        }

        if ($s->beginsAt !== null) {
            $lines[] = '  history begins only at ' . $this->clock($s->beginsAt)
                . ' — nothing is known before that (purged, or the sensor is newer)';
        }

        $lines = array_merge($lines, $s->binary !== null ? $this->binary($s->binary, $s->end) : $this->numeric($s->numeric));

        if ($s->gaps !== []) {
            $shown = array_map(
                fn ($g) => "{$g[0]} " . $this->clock($g[1]) . '–' . ($g[2] >= $s->end ? 'now' : $this->clock($g[2]))
                    . ' (' . $this->hours(($g[2] - $g[1]) / 3600) . ')',
                array_slice($s->gaps, -5),
            );
            $lines[] = '  no data: ' . implode('; ', $shown)
                . (count($s->gaps) > 5 ? ' (+' . (count($s->gaps) - 5) . ' earlier)' : '')
                . ' — UNKNOWN for those stretches, not the neighbouring value';
        }

        return implode("\n", $lines);
    }

    /** @return string[] */
    protected function binary(array $b, int $end): array
    {
        $ons = $b['ons'];
        if ($ons === []) {
            return ['  ' . (($b['known_off'] ?? false) ? "{$b['off_label']} the whole time it was reporting" : 'no on/off states in this window')];
        }

        [$lFrom, $lTo] = $b['longest'];
        $list = [];
        foreach (array_slice($ons, -8) as [$from, $to]) {
            $list[] = $this->clock($from) . ($to >= $end ? ' (still)' : ' for ' . $this->hours(($to - $from) / 3600));
        }

        return [
            "  {$b['on_label']} " . count($ons) . ' time' . (count($ons) === 1 ? '' : 's') . ', '
                . $this->hours($b['total'] / 3600) . ' in total, longest ' . $this->hours(($lTo - $lFrom) / 3600)
                . ' from ' . $this->clock($lFrom),
            '  ' . (count($ons) > 8 ? 'last 8: ' : '') . implode(', ', $list),
        ];
    }

    /** @return string[] */
    protected function numeric(array $n): array
    {
        $u = ($n['unit'] ?? null) ? ' ' . $n['unit'] : '';

        if (isset($n['states_seen'])) {
            return ['  no numeric values in this window; states seen: ' . implode(', ', array_slice($n['states_seen'], 0, 8))];
        }

        $range   = '  range: ' . $this->num($n['min']) . '–' . $this->num($n['max']) . "{$u}, ";
        $verdict = $n['verdict'];

        if ($verdict->kind === Verdict::FROZEN) {
            $held = $this->hours($verdict->get('span') / 3600);

            return [
                $range . "the number did not change once in {$held} (held at least that long)",
                '  verdict: ' . ($verdict->get('continuous')
                    ? "? SUSPECT — a continuous measurement frozen for {$held}: a very stable room, or an old value being re-sent; unknown which"
                    : 'unchanged'),
            ];
        }

        return [
            $range . "{$n['changes']} change" . ($n['changes'] === 1 ? '' : 's') . ' of the number; last change '
                . $this->clock($n['last_change']) . ' (' . $this->hours($this->since($n['last_change']) / 3600) . ' ago)',
            '  verdict: ' . $this->verdict($verdict, $u),
        ];
    }

    public function verdict(Verdict $v, string $u = ''): string
    {
        return match ($v->kind) {
            Verdict::TOO_FEW    => 'n/a — too few readings',
            Verdict::TOO_SHORT  => 'too short to judge (' . $this->hours($v->get('span')) . ' of data, need 1h)',
            Verdict::FLAT       => 'flat — spread ' . $this->num($v->get('spread')) . "{$u} over " . $this->hours($v->get('span'))
                . ', within sensor noise',
            Verdict::STEP       => 'step ' . sprintf('%+.1f', $v->get('delta')) . "{$u} "
                . ($v->get('at') !== null
                    ? 'at ' . $this->clock($v->get('at'))
                    : 'between ' . $this->clock($v->get('from')) . ' and ' . $this->clock($v->get('to')))
                . ($v->get('lonely') ? ' (only the last reading is at the new level — could be an outlier)' : ''),
            Verdict::TREND      => 'trend ' . sprintf('%+.2f', $v->get('slope')) . "{$u}/h (" . sprintf('%+.1f', $v->get('change'))
                . "{$u} over " . $this->hours($v->get('span')) . ', r² ' . number_format($v->get('r2'), 2) . ')',
            Verdict::UNRESOLVED => 'no clean trend (fit ' . sprintf('%+.1f', $v->get('change')) . "{$u} over "
                . $this->hours($v->get('span')) . ', r² ' . number_format($v->get('r2'), 2)
                . ', spread ' . $this->num($v->get('spread')) . "{$u})",
            default             => $v->kind,
        };
    }

    // ── Cameras ──────────────────────────────────────────────────────────────

    /** "📷 livingroom at 14:03:21" — the head line of any shot. */
    public function shotHeader(string $alias, \DateTimeImmutable $fetchedAt): string
    {
        return "📷 {$alias} at " . $this->local($fetchedAt)->format('H:i:s');
    }

    public function turn(TurnResult $r): string
    {
        $alias = $r->ref->alias;
        $lines = [match ($r->command->kind) {
            TurnCommand::NUDGE => "↻ {$alias}: turned {$r->command->direction} for {$r->command->seconds}s.",
            TurnCommand::HOME  => "↻ {$alias}: going to the home position.",
            default            => "↻ {$alias}: moving to \"{$r->preset}\".",
        }];

        if ($r->warning !== null) {
            $lines[] = 'Warning: ' . $r->warning . '.';
        }

        $lines[] = $this->settle($r->settle);
        $lines[] = $this->frameCheck($r->frames);
        $lines[] = $this->positions($r->before, $r->after);

        return implode("\n", $lines);
    }

    public function settle(SettleResult $s): string
    {
        if ($s->settled) {
            return $s->moved
                ? sprintf('Settled after %.1fs.', $s->elapsed)
                : sprintf('No motion seen in %.1fs: already there, at its limit, or the picture lags. Look again before turning again.', $s->elapsed);
        }

        // Not "still changing": with nothing to compare, moving and still look the same.
        if ($s->blind) {
            return sprintf('⚠ Could not compare frames: they arrive but cannot be decoded here. Waited the full %.0fs — '
                . 'whether the camera has stopped is unknown; look again.', $s->elapsed);
        }
        if ($s->noFrames) {
            return sprintf('⚠ Could not fetch frames while waiting. Waited the full %.0fs — '
                . 'whether the camera has stopped is unknown; look again.', $s->elapsed);
        }

        return sprintf('⚠ Still changing after %.0fs — the picture may be taken mid-move or blurred; look again.', $s->elapsed);
    }

    public function frameCheck(FrameCheck $f): string
    {
        if ($f->diff === null) {
            return $f->reason === 'undecodable'
                ? 'Frame check: unavailable (could not decode the image).'
                : 'Frame check: unavailable (could not fetch a frame).';
        }

        $verdict = match (true) {
            $f->diff < FrameCheck::SAME   => 'view unchanged so far',
            $f->diff >= FrameCheck::MOVED => 'view changed — the camera moved',
            default                       => 'view changed slightly — a small move, or lighting/noise; look to judge',
        };

        return "Frame check: {$verdict} (difference {$f->diff}/255).";
    }

    /** Position numbers with their age, NOT interpreted. */
    public function positions(?PtzState $before, ?PtzState $after): string
    {
        if ($after === null || !$after->hasPosition()) {
            return 'Position sensor: none on this camera.';
        }
        if ($before === null || !$before->hasPosition()) {
            return 'Position sensor now: ' . $this->position($after) . '.';
        }

        return 'Position sensor: pan ' . ($before->pan ?? '?') . ' → ' . ($after->pan ?? '?')
            . ', tilt ' . ($before->tilt ?? '?') . ' → ' . ($after->tilt ?? '?')
            . ' (' . $this->positionAge($after)
            . ' — HA polls it every few minutes, so it may not reflect this move yet).';
    }

    public function position(PtzState $p): string
    {
        return 'pan ' . ($p->pan ?? '?') . ', tilt ' . ($p->tilt ?? '?') . ' (' . $this->positionAge($p) . ')';
    }

    /** One age when both axes share it, otherwise one each. */
    protected function positionAge(PtzState $p): string
    {
        $ages = [];
        foreach (['pan' => [$p->pan, $p->panAge], 'tilt' => [$p->tilt, $p->tiltAge]] as $axis => [$value, $minutes]) {
            if ($value !== null) {
                $ages[$axis] = $minutes === null ? 'age unknown' : $this->hours($minutes / 60) . ' old';
            }
        }

        return count(array_unique($ages)) === 1
            ? (string) reset($ages)
            : implode(', ', array_map(fn ($axis, $age) => "{$axis} {$age}", array_keys($ages), $ages));
    }

    // ── Events ───────────────────────────────────────────────────────────────

    /** @param list<HomeEvent> $events */
    public function wakeMessage(array $events): string
    {
        return "[Home] Needs attention now:\n" . $this->eventLines($events);
    }

    /** @param list<HomeEvent> $events */
    public function ambientMessage(array $events): string
    {
        return "[Home] Background — not addressed to you; act only if it matters:\n" . $this->ambientLines($events);
    }

    /** @param list<HomeEvent> $events */
    public function ambientLines(array $events): string
    {
        return $this->eventLines($events);
    }

    /** @param list<HomeEvent> $events */
    public function events(array $events, string $empty = 'Nothing happened since you last looked.'): string
    {
        return $events === [] ? $empty : $this->eventLines($events);
    }

    /** @param list<HomeEvent> $events */
    protected function eventLines(array $events): string
    {
        return implode("\n", array_map(fn (HomeEvent $e) => '- ' . $this->event($e), $events));
    }

    public function event(HomeEvent $e): string
    {
        $label = fn (string $s) => BinaryLabels::label($e->ref, $e->deviceClass, $s);
        $mark  = $e->route === HomeEvent::WAKE ? '⚠ ' : '';
        $when  = $this->clock($e->at);

        if ($e->bounced) {
            return "{$mark}{$e->ref->alias}: {$label($e->to)} again — it changed and came back (last change {$when})";
        }

        return "{$mark}{$e->ref->alias}: {$label($e->to)} at {$when} (was {$label($e->from)})";
    }

    /** Minutes since local midnight, for quiet hours. */
    public function minuteOfDay(int $ts): int
    {
        $t = $this->local((new \DateTimeImmutable())->setTimestamp($ts));

        return (int) $t->format('G') * 60 + (int) $t->format('i');
    }

    // ── Units ────────────────────────────────────────────────────────────────

    public function hours(float $hours): string
    {
        return $hours < 1 ? round($hours * 60) . ' min' : round($hours) . 'h';
    }

    /** Wall-clock time; the date is added when it is not today. */
    public function clock(int $ts): string
    {
        $t = $this->local((new \DateTimeImmutable())->setTimestamp($ts));

        return $t->format('Y-m-d') === $this->local($this->now())->format('Y-m-d') ? $t->format('H:i') : $t->format('d.m H:i');
    }

    public function num(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
    }

    protected function ago(\DateTimeInterface $t): string
    {
        // English like the rest of the text, whatever the app locale is.
        return CarbonImmutable::instance($t)->locale('en')
            ->diffForHumans(CarbonImmutable::instance($this->now()), ['syntax' => CarbonImmutable::DIFF_RELATIVE_TO_NOW]);
    }

    protected function since(int $ts): int
    {
        return max(0, $this->now()->getTimestamp() - $ts);
    }

    protected function local(\DateTimeInterface $t): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($t)->setTimezone(new \DateTimeZone($this->timezone));
    }

    protected function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
