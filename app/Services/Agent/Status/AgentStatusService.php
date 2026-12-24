<?php

namespace App\Services\Agent\Status;

use App\Contracts\Agent\Status\AgentStatusServiceInterface;
use App\Contracts\Agent\Telemetry\AgentTelemetryInterface;
use App\Services\Agent\Telemetry\NullAgentTelemetry;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

/**
 * Cache-backed agent status with an in-process phase stack.
 *
 * Bind as a SINGLETON: the stack lives in this object for the duration of the
 * cycle running in the current worker process.
 *
 * Published snapshot (cache key agent_status_{presetId}):
 *   state        working | queued | sleeping | waiting | error | idle
 *   stack        [{phase, label, since_ms}]  — current nesting, outermost first
 *   steps        timeline of the running cycle (depth 1–2, ms = null while running)
 *   cycle_since  ms
 *   next_at      ms (sleeping)
 *   queued_at    ms (queued)
 *   error        string (error)
 *   last         {outcome, total_ms, ended_at, steps} — previous finished cycle
 *   updated_at   ms
 */
class AgentStatusService implements AgentStatusServiceInterface
{
    private const KEY          = 'agent_status_';
    private const STOP_KEY     = 'agent_status_stopping_';
    private const STORE_TTL    = 86400 * 7;
    private const RECORD_DEPTH = 2;
    private const MAX_STEPS    = 80;

    private ?int $presetId = null;
    private string $cycleId = '';

    /** @var array<int, array{phase: string, label: ?string, started: float, step: ?int}> */
    private array $stack = [];

    /** @var array<int, array{phase: string, label: ?string, depth: int, ms: ?int}> */
    private array $steps = [];

    private float $cycleStarted = 0.0;
    private bool $pendingNext = false;

    /** Token totals of the running cycle (for the status bar and the "last" summary). */
    private array $cycleTokens = ['input' => 0, 'output' => 0, 'reasoning' => 0];

    private AgentTelemetryInterface $telemetry;

    public function __construct(
        private readonly Cache $cache,
        private readonly LoggerInterface $logger,
        // Optional: no-op when TelemetryServiceProvider isn't registered
        ?AgentTelemetryInterface $telemetry = null,
    ) {
        $this->telemetry = $telemetry ?? new NullAgentTelemetry();
    }

    // ── Cycle lifecycle ─────────────────────────────────────────────────────

    public function beginCycle(int $presetId): void
    {
        $this->safe(function () use ($presetId) {
            $this->presetId     = $presetId;
            $this->cycleId      = (string) Str::ulid();
            $this->stack        = [];
            $this->steps        = [];
            $this->cycleStarted = microtime(true);
            $this->pendingNext  = false;
            $this->cycleTokens  = ['input' => 0, 'output' => 0, 'reasoning' => 0];
            $this->telemetry->cycleStarted($presetId);
            $this->publish();
        });
    }

    public function describeCycle(array $attributes): void
    {
        if ($this->presetId !== null) {
            $this->telemetry->cycleAttributes($attributes);
        }
    }

    public function endCycle(string $outcome, array $extra = []): void
    {
        $this->safe(function () use ($outcome, $extra) {
            if ($this->presetId === null) {
                return;
            }

            $now = microtime(true);

            // Close whatever is still open (exception paths).
            while ($this->stack) {
                $this->closeTop($now);
            }

            $presetId = $this->presetId;
            $totalMs  = (int) round(($now - $this->cycleStarted) * 1000);

            $last = [
                'outcome'  => $outcome,
                'total_ms' => $totalMs,
                'ended_at' => $this->ms($now),
                'steps'    => $this->steps,
                'tokens'   => $this->cycleTokens,
            ];

            $this->telemetry->cycleEnded($outcome, $extra, $totalMs);

            // A continuation was requested during this cycle -> it's queued now.
            $state = $this->pendingNext ? 'queued' : $outcome;

            $snapshot = [
                'state'      => $state,
                'last'       => $last,
                'updated_at' => $this->ms($now),
            ];

            if ($state === 'queued') {
                $snapshot['queued_at'] = $this->ms($now);
            }
            if (in_array($outcome, ['sleeping', 'retrying'], true) && isset($extra['next_at'])) {
                $snapshot['next_at'] = (int) $extra['next_at'] * 1000;
            }
            if (in_array($outcome, ['error', 'retrying'], true) && isset($extra['error'])) {
                $snapshot['error'] = mb_strimwidth((string) $extra['error'], 0, 300, '…');
            }
            foreach (['attempt', 'max_attempts', 'retryable', 'kind', 'gave_up'] as $key) {
                if (array_key_exists($key, $extra)) {
                    $snapshot[$key] = $extra[$key];
                }
            }

            $this->cache->put(self::KEY . $presetId, $snapshot, self::STORE_TTL);
            $this->cache->forget(self::STOP_KEY . $presetId);

            $this->presetId    = null;
            $this->stack       = [];
            $this->steps       = [];
            $this->pendingNext = false;
        });
    }

    // ── Phases ──────────────────────────────────────────────────────────────

    public function track(string $phase, ?string $label, callable $fn): mixed
    {
        $entered = $this->enter($phase, $label);
        $error   = null;

        try {
            return $fn();
        } catch (\Throwable $e) {
            $error = $e;
            throw $e;
        } finally {
            if ($entered) {
                $this->leave($error);
            }
        }
    }

    public function usage(string $provider, ?string $model, array $tokens): void
    {
        $this->safe(function () use ($provider, $model, $tokens) {
            if ($this->presetId === null) {
                return;
            }
            $in  = (int) ($tokens['input'] ?? 0);
            $out = (int) ($tokens['output'] ?? 0);
            // Part of output: shows whether a "thinking off" flag actually worked
            $rsn = (int) ($tokens['reasoning'] ?? 0);

            $this->cycleTokens['input']     += $in;
            $this->cycleTokens['output']    += $out;
            $this->cycleTokens['reasoning'] += $rsn;

            // Attribute to the nearest phase that is shown in the timeline
            for ($i = count($this->stack) - 1; $i >= 0; $i--) {
                $step = $this->stack[$i]['step'];
                if ($step !== null && isset($this->steps[$step])) {
                    $this->steps[$step]['tokens_in']  = ($this->steps[$step]['tokens_in'] ?? 0) + $in;
                    $this->steps[$step]['tokens_out'] = ($this->steps[$step]['tokens_out'] ?? 0) + $out;
                    if ($rsn > 0) {
                        $this->steps[$step]['tokens_reasoning'] = ($this->steps[$step]['tokens_reasoning'] ?? 0) + $rsn;
                    }
                    break;
                }
            }

            $this->telemetry->modelUsage($provider, $model, $tokens);
            $this->publish();
        });
    }

    public function currentCycle(): ?array
    {
        if ($this->presetId === null) {
            return null;
        }

        $top = $this->stack[array_key_last($this->stack) ?? -1] ?? null;

        return [
            'preset_id' => $this->presetId,
            'cycle_id'  => $this->cycleId,
            'phase'     => $top['phase'] ?? null,
        ];
    }

    public function event(string $name, array $attributes = []): void
    {
        if ($this->presetId !== null) {
            $this->telemetry->event($name, $attributes);
        }
    }

    public function annotate(string $label): void
    {
        $this->safe(function () use ($label) {
            if ($this->presetId === null || !$this->stack) {
                return;
            }
            $i = array_key_last($this->stack);
            $this->stack[$i]['label'] = $label;
            if ($this->stack[$i]['step'] !== null) {
                $this->steps[$this->stack[$i]['step']]['label'] = $label;
            }
            $this->telemetry->phaseLabel($label);
            $this->publish();
        });
    }

    private function enter(string $phase, ?string $label): bool
    {
        if ($this->presetId === null) {
            return false;
        }

        $ok = false;
        $this->safe(function () use ($phase, $label, &$ok) {
            $depth = count($this->stack) + 1;
            $entry = [
                'phase'   => $phase,
                'label'   => $label !== null ? mb_strimwidth($label, 0, 80, '…') : null,
                'started' => microtime(true),
                'step'    => null,
            ];

            if ($depth <= self::RECORD_DEPTH && count($this->steps) < self::MAX_STEPS) {
                $this->steps[] = ['phase' => $phase, 'label' => $entry['label'], 'depth' => $depth, 'ms' => null];
                $entry['step'] = array_key_last($this->steps);
            }

            $this->stack[] = $entry;
            $this->telemetry->phaseStarted($phase, $entry['label'], $depth);
            $this->publish();
            $ok = true;
        });

        return $ok;
    }

    private function leave(?\Throwable $error = null): void
    {
        $this->safe(function () use ($error) {
            if ($this->presetId === null || !$this->stack) {
                return;
            }
            $this->closeTop(microtime(true), $error);
            $this->publish();
        });
    }

    private function closeTop(float $now, ?\Throwable $error = null): void
    {
        $entry = array_pop($this->stack);
        if (!$entry) {
            return;
        }
        $ms = (int) round(($now - $entry['started']) * 1000);
        if ($entry['step'] !== null && isset($this->steps[$entry['step']])) {
            $this->steps[$entry['step']]['ms'] = $ms;
        }
        $this->telemetry->phaseEnded($ms, $error);
    }

    // ── Outside-of-cycle signals ────────────────────────────────────────────

    public function queued(int $presetId): void
    {
        $this->safe(function () use ($presetId) {
            // Our own cycle asked for a continuation: becomes "queued" at endCycle.
            if ($this->presetId === $presetId) {
                $this->pendingNext = true;
                return;
            }

            $snapshot = $this->read($presetId) ?? [];

            // Another worker is mid-cycle for this preset: don't clobber "working".
            if (($snapshot['state'] ?? null) === 'working' && !$this->isStale($snapshot)) {
                return;
            }

            $now = $this->ms(microtime(true));
            $this->cache->put(self::KEY . $presetId, array_merge($snapshot, [
                'state'      => 'queued',
                'queued_at'  => $now,
                'updated_at' => $now,
            ]), self::STORE_TTL);
        });
    }

    public function markStopping(int $presetId): void
    {
        $this->safe(fn () => $this->cache->put(self::STOP_KEY . $presetId, true, $this->staleAfterSeconds()));
    }

    // ── Read ────────────────────────────────────────────────────────────────

    public function get(int $presetId, bool $detailed = true): array
    {
        $now      = $this->ms(microtime(true));
        $snapshot = null;

        try {
            $snapshot = $this->read($presetId);
            $stopping = (bool) $this->cache->get(self::STOP_KEY . $presetId, false);
        } catch (\Throwable) {
            $stopping = false;
        }

        if (!$snapshot) {
            return ['state' => 'idle', 'now' => $now];
        }

        // Worker died mid-cycle: the snapshot is frozen in "working".
        if (($snapshot['state'] ?? null) === 'working' && $this->isStale($snapshot)) {
            $snapshot['state'] = 'unknown';
        } elseif ($stopping && ($snapshot['state'] ?? null) === 'working') {
            $snapshot['state'] = 'stopping';
        }

        $snapshot['now'] = $now;

        if (!$detailed) {
            $top = $snapshot['stack'][0] ?? null;
            return array_filter([
                'state'       => $snapshot['state'],
                'stack'       => $top ? [['phase' => $top['phase'], 'label' => null, 'since_ms' => $top['since_ms']]] : null,
                'cycle_since' => $snapshot['cycle_since'] ?? null,
                'queued_at'   => $snapshot['queued_at'] ?? null,
                'next_at'     => $snapshot['next_at'] ?? null,
                'attempt'     => $snapshot['attempt'] ?? null,
                'max_attempts' => $snapshot['max_attempts'] ?? null,
                'now'         => $now,
            ], fn ($v) => $v !== null);
        }

        return $snapshot;
    }

    // ── Internals ───────────────────────────────────────────────────────────

    private function publish(): void
    {
        if ($this->presetId === null) {
            return;
        }

        $previous = $this->read($this->presetId) ?? [];

        $this->cache->put(self::KEY . $this->presetId, [
            'state'       => 'working',
            'cycle_since' => $this->ms($this->cycleStarted),
            'stack'       => array_map(fn ($e) => [
                'phase'    => $e['phase'],
                'label'    => $e['label'],
                'since_ms' => $this->ms($e['started']),
            ], $this->stack),
            'steps'       => $this->steps,
            'tokens'      => $this->cycleTokens,
            'last'        => $previous['last'] ?? null,
            'updated_at'  => $this->ms(microtime(true)),
        ], self::STORE_TTL);
    }

    private function read(int $presetId): ?array
    {
        $value = $this->cache->get(self::KEY . $presetId);
        return is_array($value) ? $value : null;
    }

    private function isStale(array $snapshot): bool
    {
        $updated = (int) ($snapshot['updated_at'] ?? 0);
        return $updated > 0 && ($this->ms(microtime(true)) - $updated) > $this->staleAfterSeconds() * 1000;
    }

    /** Same horizon as the cycle lock: past it, the cycle is certainly dead. */
    private function staleAfterSeconds(): int
    {
        return max(60, (int) config('ai.cycle_lock_ttl', 900));
    }

    private function ms(float $seconds): int
    {
        return (int) round($seconds * 1000);
    }

    private function safe(callable $fn): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            $this->logger->debug('AgentStatusService: ' . $e->getMessage());
        }
    }
}
