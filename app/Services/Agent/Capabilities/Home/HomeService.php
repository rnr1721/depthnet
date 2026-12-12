<?php

namespace App\Services\Agent\Capabilities\Home;

use App\Contracts\Agent\Capabilities\FrameSignatureInterface;
use App\Contracts\Agent\Capabilities\HomeProviderInterface;
use App\Contracts\Agent\Capabilities\HomeServiceInterface;
use App\Models\AiPreset;
use App\Services\Agent\Capabilities\Home\Alerts\AlertDetectorInterface;
use App\Services\Agent\Capabilities\Home\Alerts\AlertSubject;
use App\Services\Agent\Capabilities\Home\Camera\SettleWaiter;
use App\Services\Agent\Capabilities\Home\Camera\SleeperInterface;
use App\Services\Agent\Capabilities\Home\DTO\Ack;
use App\Services\Agent\Capabilities\Home\DTO\AlertReport;
use App\Services\Agent\Capabilities\Home\DTO\CameraFrame;
use App\Services\Agent\Capabilities\Home\DTO\CameraInfo;
use App\Services\Agent\Capabilities\Home\DTO\CameraShot;
use App\Services\Agent\Capabilities\Home\DTO\CamerasReport;
use App\Services\Agent\Capabilities\Home\DTO\EntityRef;
use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use App\Services\Agent\Capabilities\Home\DTO\FrameCheck;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;
use App\Services\Agent\Capabilities\Home\DTO\PtzState;
use App\Services\Agent\Capabilities\Home\DTO\Reading;
use App\Services\Agent\Capabilities\Home\DTO\ReadingsReport;
use App\Services\Agent\Capabilities\Home\DTO\TurnCommand;
use App\Services\Agent\Capabilities\Home\DTO\TurnResult;
use App\Services\Agent\Capabilities\Home\History\HistoryAnalyzer;
use App\Services\Agent\Capabilities\Home\History\HistoryReport;
use App\Services\Agent\Capabilities\Home\Memory\AckStore;
use App\Services\Agent\Capabilities\Home\Memory\DoubtEvaluator;
use App\Services\Agent\Capabilities\Home\Ptz\PtzControls;
use App\Services\Agent\Capabilities\Home\Ptz\PtzResolverInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The house, for one preset. See HomeServiceInterface.
 *
 * Logic moved from the local HomePlugin; behaviour is the same except where
 * a comment says otherwise.
 */
class HomeService implements HomeServiceInterface
{
    public const MAX_HISTORY_ALIASES = 5;
    public const MAX_HISTORY_HOURS   = 240;   // HA's default purge_keep_days = 10
    public const MIN_HISTORY_HOURS   = 1;
    public const NUDGE_SETTLE        = 4.0;   // a nudge is already stopped; wait at most this
    public const STOP_RETRY_DELAY    = 0.2;

    /** @var list<AlertDetectorInterface> */
    protected array $detectors;

    /**
     * @param iterable<AlertDetectorInterface> $detectors in order of precedence
     */
    public function __construct(
        protected HomeRegistry $registry,
        protected DoubtEvaluator $doubts,
        protected AckStore $acks,
        protected HistoryAnalyzer $analyzer,
        protected PtzResolverInterface $ptz,
        protected SettleWaiter $settler,
        protected FrameSignatureInterface $frames,
        protected SleeperInterface $sleeper,
        protected ClockInterface $clock,
        protected LoggerInterface $logger,
        iterable $detectors = [],
    ) {
        $this->detectors = is_array($detectors) ? array_values($detectors) : iterator_to_array($detectors, false);
    }

    public function isAvailable(AiPreset $preset): bool
    {
        return $this->registry->isAvailableForPreset($preset);
    }

    public function settings(AiPreset $preset): ?HomeSettings
    {
        try {
            return $this->provider($preset)->settings();
        } catch (\Throwable) {
            return null;
        }
    }

    public function states(AiPreset $preset): array
    {
        return $this->provider($preset)->states();
    }

    // ── Overview ─────────────────────────────────────────────────────────────

    public function cameras(AiPreset $preset): CamerasReport
    {
        $home     = $this->provider($preset);
        $settings = $home->settings();
        $states   = [];
        $error    = null;

        if ($settings->allowTurn && $settings->cameras !== []) {
            try {
                $states = $home->states();
            } catch (HomeException $e) {
                $error = $e->getMessage();
            }
        }

        $cameras = [];
        foreach ($settings->cameras as $ref) {
            $ptz       = $settings->allowTurn && $states !== [] ? $this->ptzState($ref, $states) : null;
            $cameras[] = new CameraInfo($ref, $ptz);
        }

        return new CamerasReport($cameras, array_keys($settings->sensors), $error);
    }

    // ── Sensors ──────────────────────────────────────────────────────────────

    public function readings(AiPreset $preset, array $aliases = []): ReadingsReport
    {
        $home     = $this->provider($preset);
        $settings = $home->settings();
        $known    = $settings->sensors + $settings->batteries;
        $wanted   = $this->normalizeAliases($aliases) ?: array_keys($settings->sensors);

        $refs    = [];
        $unknown = [];
        foreach ($wanted as $alias) {
            if (isset($known[$alias])) {
                $refs[] = $known[$alias];
            } else {
                $unknown[] = $alias;
            }
        }

        $states   = $refs === [] ? [] : $home->states();
        $readings = [];
        foreach ($refs as $ref) {
            $state      = $states[$ref->entityId] ?? null;
            $doubt      = $state !== null && !$state->isUnknown()
                ? $this->doubts->evaluate($home->hubKey(), $state, $settings->staleHours)
                : null;
            $readings[] = new Reading($ref, $state, $doubt);
        }

        return new ReadingsReport($readings, $unknown, $this->now());
    }

    // ── Alerts ───────────────────────────────────────────────────────────────

    public function alerts(AiPreset $preset): AlertReport
    {
        $home     = $this->provider($preset);
        $settings = $home->settings();
        $states   = $home->states();
        $now      = $this->now()->getTimestamp();

        $found = [];
        foreach ([AlertSubject::SENSOR => $settings->sensors, AlertSubject::BATTERY => $settings->batteries] as $group => $refs) {
            foreach ($refs as $ref) {
                $state = $states[$ref->entityId] ?? null;
                $doubt = $group === AlertSubject::SENSOR && $state !== null && !$state->isUnknown()
                    ? $this->doubts->evaluate($home->hubKey(), $state, $settings->staleHours)
                    : null;

                $subject = new AlertSubject($ref, $group, $state, $doubt, $settings, $now);
                foreach ($this->detectors as $detector) {
                    if ($alert = $detector->detect($subject)) {
                        $found[] = $alert;
                        break;
                    }
                }
            }
        }

        $presetId = (int) $preset->getId();
        $acks     = $this->acks->all($presetId);
        $active   = [];
        $acked    = [];
        foreach ($found as $alert) {
            if (isset($acks[$alert->alias])) {
                $acked[] = ['alert' => $alert, 'ack' => $acks[$alert->alias]];
            } else {
                $active[] = $alert;
            }
        }

        // The problem is gone → so is its acknowledgement: a NEW problem on
        // the same alias must not arrive pre-silenced.
        $this->acks->retain($presetId, array_map(fn ($a) => $a->alias, $found));

        return new AlertReport($active, $acked, $this->now());
    }

    public function acknowledge(AiPreset $preset, string $alias, int $seconds, string $note = ''): Ack
    {
        $alias = $this->requireAckable($preset, $alias);

        if ($seconds < 60 || $seconds > AckStore::MAX_DAYS * 86400) {
            throw new HomeException(HomeException::USAGE, 'acknowledge for 1 minute to ' . AckStore::MAX_DAYS . ' days');
        }

        return $this->acks->put((int) $preset->getId(), $alias, $seconds, $note);
    }

    public function unacknowledge(AiPreset $preset, string $alias): bool
    {
        return $this->acks->forget((int) $preset->getId(), $this->requireAckable($preset, $alias));
    }

    public function acknowledgements(AiPreset $preset): array
    {
        return $this->acks->all((int) $preset->getId());
    }

    // ── History ──────────────────────────────────────────────────────────────

    public function history(AiPreset $preset, array $aliases, float $hours): HistoryReport
    {
        $home     = $this->provider($preset);
        $settings = $home->settings();
        $known    = $settings->sensors + $settings->batteries;
        $wanted   = $this->normalizeAliases($aliases);

        if ($wanted === []) {
            throw new HomeException(HomeException::USAGE, 'say which sensor(s). Known: ' . $this->list(array_keys($known)));
        }
        if (count($wanted) > self::MAX_HISTORY_ALIASES) {
            throw new HomeException(HomeException::USAGE, 'at most ' . self::MAX_HISTORY_ALIASES . ' sensors per call');
        }
        if ($hours < self::MIN_HISTORY_HOURS || $hours > self::MAX_HISTORY_HOURS) {
            throw new HomeException(HomeException::USAGE, 'window from 1h to ' . (self::MAX_HISTORY_HOURS / 24) . 'd');
        }
        foreach ($wanted as $alias) {
            if (!isset($known[$alias])) {
                throw new HomeException(HomeException::USAGE, "unknown sensor \"{$alias}\". Known: " . $this->list(array_keys($known)));
            }
        }

        $end   = $this->now();
        $start = $end->modify('-' . (int) round($hours * 3600) . ' seconds');
        $refs  = array_map(fn ($a) => $known[$a], $wanted);
        $rows  = $home->history(array_map(fn (EntityRef $r) => $r->entityId, $refs), $start, $end);

        $summaries = [];
        foreach ($refs as $ref) {
            $summaries[] = $this->analyzer->analyze($ref, $rows[$ref->entityId] ?? [], $start->getTimestamp(), $end->getTimestamp());
        }

        return new HistoryReport($summaries, $this->readings($preset, $wanted));
    }

    // ── Cameras ──────────────────────────────────────────────────────────────

    public function snapshot(AiPreset $preset, string $alias): CameraShot
    {
        $home = $this->provider($preset);
        $ref  = $this->requireCamera($home->settings(), $alias);

        return new CameraShot($ref, $home->cameraImage($ref->entityId));
    }

    /**
     * PTZ (Reolink in HA): direction buttons start CONTINUOUS movement that
     * lasts until stop — pressing "left" alone runs the camera to its end
     * stop. A nudge therefore always presses stop after a bounded time, even
     * when something fails in between.
     */
    public function turn(AiPreset $preset, string $alias, string $where): TurnResult
    {
        $home     = $this->provider($preset);
        $settings = $home->settings();

        if (!$settings->allowTurn) {
            throw new HomeException(HomeException::USAGE, 'turning cameras is disabled');
        }

        $ref      = $this->requireCamera($settings, $alias);
        $controls = $this->ptz->resolve($ref);
        $command  = TurnCommand::parse($where, $settings->maxTurnSeconds);

        if ($controls === null) {
            throw new HomeException(HomeException::USAGE, "{$ref->alias} cannot turn");
        }
        if ($command === null) {
            throw new HomeException(HomeException::USAGE, "say where to turn, e.g. \"{$ref->alias} | left 0.5\", \"{$ref->alias} | home\"");
        }

        $states  = $home->states();
        $before  = $this->ptzState($ref, $states);
        $matched = null;
        $warning = null;
        $maxWait = self::NUDGE_SETTLE;

        if ($command->kind === TurnCommand::PRESET) {
            $presets = $before?->presets ?? [];
            foreach ($presets as $p) {
                if (mb_strtolower($p) === mb_strtolower((string) $command->preset)) {
                    $matched = $p;
                    break;
                }
            }
            if ($matched === null) {
                throw new HomeException(HomeException::USAGE, "unknown position \"{$command->preset}\" for {$ref->alias}. "
                    . 'Use left/right/up/down with seconds, "home"'
                    . ($presets ? ', or: ' . implode(', ', $presets) : ' (no saved positions on this camera)'));
            }
        }

        // The position sensor is polled by the hub every few minutes, so right
        // after a move it says nothing. The picture is the honest witness.
        $frameBefore = $this->tryFrame($home, $ref->entityId);

        switch ($command->kind) {
            case TurnCommand::NUDGE:
                $warning = $this->nudge($home, $controls, (string) $command->direction, $command->seconds);
                break;

            case TurnCommand::HOME:
                $home->callService('button', 'press', ['entity_id' => $controls->home]);
                $maxWait = $settings->maxSettleSeconds;
                break;

            default:
                $home->callService('select', 'select_option', ['entity_id' => $controls->presetSelect, 'option' => $matched]);
                $maxWait = $settings->maxSettleSeconds;
        }

        $settle = $this->settler->wait($home, $ref->entityId, $frameBefore, min(30.0, max(1.0, $maxWait)));

        try {
            $after = $this->ptzState($ref, $home->states());
        } catch (HomeException) {
            $after = null;
        }

        return new TurnResult($ref, $command, $matched, $settle, $this->frameCheck($frameBefore, $settle->frame),
            $before, $after, $warning);
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * Start a direction, wait, ALWAYS stop. Throws if the start failed (after
     * still trying to stop); returns a warning if the stop failed twice.
     */
    protected function nudge(HomeProviderInterface $home, PtzControls $c, string $direction, float $seconds): ?string
    {
        try {
            $home->callService('button', 'press', ['entity_id' => $c->directions[$direction]]);
        } catch (HomeException $e) {
            // Nothing started, or we can't know: still try to stop, harmless.
            $this->tryStop($home, $c);
            throw new HomeException($e->reason, "could not turn the camera {$direction}: {$e->getMessage()}", $e->status, $e);
        }

        try {
            $this->sleeper->sleep($seconds);
        } finally {
            if (!$this->tryStop($home, $c)) {
                // One retry: a camera left moving runs to its end stop.
                $this->sleeper->sleep(self::STOP_RETRY_DELAY);
                if (!$this->tryStop($home, $c)) {
                    $this->logger->warning("Home: could not stop PTZ ({$c->stop})");
                    return 'the camera may still be moving — the stop request failed';
                }
            }
        }

        return null;
    }

    protected function tryStop(HomeProviderInterface $home, PtzControls $c): bool
    {
        try {
            $home->callService('button', 'press', ['entity_id' => $c->stop]);
            return true;
        } catch (HomeException) {
            return false;
        }
    }

    protected function tryFrame(HomeProviderInterface $home, string $entityId): ?CameraFrame
    {
        try {
            return $home->cameraImage($entityId);
        } catch (HomeException) {
            return null;
        }
    }

    protected function frameCheck(?CameraFrame $before, ?CameraFrame $after): FrameCheck
    {
        if ($before === null || $after === null) {
            return new FrameCheck(null, 'no_frame');
        }

        $a = $this->frames->signature($before->bytes);
        $b = $this->frames->signature($after->bytes);

        return $a === null || $b === null
            ? new FrameCheck(null, 'undecodable')
            : new FrameCheck(round($this->frames->diff($a, $b), 1));
    }

    /** @param array<string, EntityState> $states */
    protected function ptzState(EntityRef $camera, array $states): ?PtzState
    {
        $c = $this->ptz->resolve($camera);
        if ($c === null || !isset($states[$c->stop])) {
            return null;
        }

        $options = $c->presetSelect !== null ? ($states[$c->presetSelect]->attributes['options'] ?? []) : [];
        $presets = is_array($options) ? array_values(array_filter(array_map('strval', $options), fn ($o) => $o !== '')) : [];

        $pan  = $c->pan !== null ? ($states[$c->pan] ?? null) : null;
        $tilt = $c->tilt !== null ? ($states[$c->tilt] ?? null) : null;
        $now  = $this->now()->getTimestamp();
        $ages = [];
        // Age of the last REPORT, not of the last change: last_updated moves only
        // when the value changes, so a camera that has not turned for a day
        // looked "23h old" while HA polled it every few minutes.
        foreach ([$pan, $tilt] as $s) {
            if ($s?->numeric() !== null && $s->lastSeen() !== null) {
                $ages[] = max(0, $now - $s->lastSeen()->getTimestamp()) / 60;
            }
        }

        return new PtzState(
            presets:    $presets,
            pan:        $pan?->numeric() !== null ? (int) round($pan->numeric()) : null,
            tilt:       $tilt?->numeric() !== null ? (int) round($tilt->numeric()) : null,
            ageMinutes: $ages ? max($ages) : null,
            hasHome:    $c->home !== null && isset($states[$c->home]),
        );
    }

    protected function provider(AiPreset $preset): HomeProviderInterface
    {
        if (!$this->registry->isAvailableForPreset($preset)) {
            throw new HomeException(HomeException::NOT_CONFIGURED, 'the Home capability is not configured for this preset');
        }

        /** @var HomeProviderInterface */
        return $this->registry->makeForPreset($preset);
    }

    protected function requireCamera(HomeSettings $settings, string $alias): EntityRef
    {
        $alias = mb_strtolower(trim($alias));
        if (!isset($settings->cameras[$alias])) {
            throw new HomeException(HomeException::USAGE, "unknown camera \"{$alias}\". Cameras: " . $this->list(array_keys($settings->cameras)));
        }

        return $settings->cameras[$alias];
    }

    protected function requireAckable(AiPreset $preset, string $alias): string
    {
        $settings = $this->provider($preset)->settings();
        $alias    = mb_strtolower(trim($alias));
        $known    = array_keys($settings->sensors + $settings->batteries);

        if (!in_array($alias, $known, true)) {
            throw new HomeException(HomeException::USAGE, "unknown alias \"{$alias}\". Sensors and batteries: " . $this->list($known));
        }

        return $alias;
    }

    /** @return list<string> */
    protected function normalizeAliases(array $aliases): array
    {
        return array_values(array_unique(array_filter(array_map(fn ($a) => mb_strtolower(trim((string) $a)), $aliases))));
    }

    protected function list(array $names): string
    {
        return $names === [] ? '(none)' : implode(', ', $names);
    }

    protected function now(): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
