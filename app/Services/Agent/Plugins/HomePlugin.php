<?php

namespace App\Services\Agent\Plugins;

use App\Contracts\Agent\Capabilities\HomeServiceInterface;
use App\Contracts\Agent\Capabilities\VisionServiceInterface;
use App\Contracts\Agent\CommandPluginInterface;
use App\Contracts\Agent\PlaceholderServiceInterface;
use App\Contracts\Agent\ShortcodeScopeResolverServiceInterface;
use App\Services\Agent\Capabilities\Home\DTO\CameraFrame;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;
use App\Services\Agent\Capabilities\Home\Events\EventLog;
use App\Services\Agent\Capabilities\Home\Format\HomeFormatter;
use App\Services\Agent\Capabilities\Home\HomeException;
use App\Services\Agent\Capabilities\Home\Memory\AckStore;
use App\Services\Agent\Capabilities\Vision\DTO\ImageData;
use App\Services\Agent\Capabilities\Vision\NativeImageIntake;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Services\Agent\Plugins\Traits\PluginConfigTrait;
use App\Services\Agent\Plugins\Traits\PluginExecutionMetaTrait;
use App\Services\Agent\Plugins\Traits\PluginMethodTrait;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * HomePlugin — the agent's eyes and senses in the house, over the preset's
 * Home capability. Replaces the local HomePlugin: same name, same commands.
 *
 *   [home list][/home]                            cameras (with PTZ position), sensors
 *   [home look]livingroom[/home]                  camera snapshot
 *   [home look]livingroom | is it raining?[/home] question for the describer (ignored with native vision)
 *   [home state]front_door[/home]                 sensor(s); empty = all
 *   [home history]temp | 24h[/home]               what changed, with verdicts
 *   [home alerts][/home]                          what needs attention
 *   [home ack]mom_motion | 3d | note[/home]       the human already knows
 *   [home turn]livingroom | left 0.5[/home]       nudge a PTZ camera, then look
 *
 * [[home_alerts]]: the same alerts, cached a minute. Never empty: all quiet
 * says "checked HH:MM — all quiet", and a house that was not checked (hub
 * unreachable, not configured, plugin off) says so out loud.
 *
 * The plugin only parses what the agent wrote and delivers pictures. What the
 * house is like is HomeService; how it is said is HomeFormatter. Entities,
 * the hub address and the token live in Capabilities → Home.
 */
class HomePlugin implements CommandPluginInterface
{
    use PluginMethodTrait;
    use PluginConfigTrait;
    use PluginExecutionMetaTrait;

    public const PLUGIN_NAME = 'home';

    /** [[home_alerts]] is cached this long per preset (seconds). */
    private const ALERTS_TTL = 60;
    private const ALERTS_KEY = 'home_alerts_';

    private const DEFAULT_HISTORY = '24h';
    private const DEFAULT_ACK     = '24h';

    public function __construct(
        protected HomeServiceInterface $home,
        protected HomeFormatter $formatter,
        protected VisionServiceInterface $vision,
        protected NativeImageIntake $nativeImages,
        protected PlaceholderServiceInterface $placeholderService,
        protected ShortcodeScopeResolverServiceInterface $scopeResolver,
        protected Cache $cache,
        protected LoggerInterface $logger,
        protected EventLog $events,
        protected ClockInterface $clock,
    ) {
    }

    // ── Identity ─────────────────────────────────────────────────────────────

    public function getName(): string
    {
        return self::PLUGIN_NAME;
    }

    public function getDescription(array $config = []): string
    {
        return 'Your senses in the house: look through the home cameras, turn them, and read the sensors.';
    }

    /** Without a preset: the names come from [home list]. */
    public function getInstructions(array $config = []): array
    {
        return $this->instructions(null);
    }

    public function getInstructionsForContext(PluginExecutionContext $context): array
    {
        return $this->instructions($this->home->settings($context->preset));
    }

    public function getToolSchema(array $config = []): array
    {
        return $this->schema(null);
    }

    public function getToolSchemaForContext(PluginExecutionContext $context): array
    {
        return $this->schema($this->home->settings($context->preset));
    }

    public function getSelfClosingTags(): array
    {
        return ['list', 'alerts', 'events'];
    }

    public function canBeMerged(): bool
    {
        return false;
    }

    public function getMergeSeparator(): ?string
    {
        return null;
    }

    public function getCustomSuccessMessage(): ?string
    {
        return null;
    }

    public function getCustomErrorMessage(): ?string
    {
        return null;
    }

    // ── Config ───────────────────────────────────────────────────────────────

    public function getConfigFields(): array
    {
        return [
            'enabled' => [
                'type'        => 'checkbox',
                'label'       => 'Enable Home Plugin',
                'description' => 'Lets the agent use the cameras and sensors configured in Capabilities → Home.',
                'required'    => false,
            ],
        ];
    }

    public function getDefaultConfig(): array
    {
        return ['enabled' => false];
    }

    public function validateConfig(array $config): array
    {
        return [];
    }

    // ── Placeholder ──────────────────────────────────────────────────────────

    /**
     * [[home_alerts]] — never empty, so "nothing to report" can't be confused
     * with "never checked" or with a prompt that lacks the placeholder. Quiet
     * carries the time of the check; a failed check is never cached.
     */
    public function registerShortcodes(PluginExecutionContext $context): void
    {
        $this->placeholderService->registerDynamic(
            'home_alerts',
            'Home: dead sensors, low batteries, doors/windows left open ("checked HH:MM — all quiet" when fine)',
            fn () => $this->alertsBlock($context),
            $this->scopeResolver->preset($context->preset->getId()),
            false,
            $this->getName()
        );
    }

    protected function alertsBlock(PluginExecutionContext $context): string
    {
        $preset = $context->preset;
        if (!$context->enabled || !$this->home->isAvailable($preset)) {
            return $this->formatter->alertsNotConfigured($context->enabled);
        }

        $key = self::ALERTS_KEY . $preset->getId();

        try {
            $cached = $this->cache->get($key);
            if (is_string($cached)) {
                return $cached;
            }

            $text = $this->formatter->alertsBlock($this->home->alerts($preset));
            $this->cache->put($key, $text, self::ALERTS_TTL);

            return $text;
        } catch (\Throwable $e) {
            $this->logger->warning('HomePlugin: [[home_alerts]] failed — ' . $e->getMessage());
            return $this->formatter->alertsUnchecked();
        }
    }

    // ── Commands ─────────────────────────────────────────────────────────────

    public function execute(string $content, PluginExecutionContext $context): string
    {
        return $this->list($content, $context);
    }

    public function list(string $content, PluginExecutionContext $context): string
    {
        return $this->run($context, fn () => $this->formatter->cameras($this->home->cameras($context->preset)));
    }

    public function look(string $content, PluginExecutionContext $context): string
    {
        [$alias, $query] = $this->split($content, 2);

        return $this->run($context, function () use ($alias, $query, $context) {
            $shot = $this->home->snapshot($context->preset, $alias);

            return $this->deliver($shot->ref->alias, $shot->frame, $query !== '' ? $query : null, $context);
        });
    }

    public function state(string $content, PluginExecutionContext $context): string
    {
        return $this->run($context, fn () => $this->formatter->readings(
            $this->home->readings($context->preset, $this->aliases($content)),
        ));
    }

    public function history(string $content, PluginExecutionContext $context): string
    {
        [$names, $span] = $this->split($content, 2);

        return $this->run($context, function () use ($names, $span, $context) {
            $seconds = $this->span($span !== '' ? $span : self::DEFAULT_HISTORY);
            if ($seconds === null) {
                throw new HomeException(HomeException::USAGE, 'window like "temp | 12h" or "| 3d"');
            }

            return $this->formatter->history($this->home->history($context->preset, $this->aliases($names), $seconds / 3600));
        });
    }

    public function alerts(string $content, PluginExecutionContext $context): string
    {
        return $this->run($context, function () use ($context) {
            $report = $this->home->alerts($context->preset);
            // A fresh look replaces what the placeholder cached.
            $this->cache->forget(self::ALERTS_KEY . $context->preset->getId());

            return $this->formatter->alerts($report);
        });
    }

    /**
     * [home events][/home]       what happened since you last asked (marks it seen)
     * [home events]6h[/home]     everything in the last 6 hours
     *
     * Includes changes that were not written into the conversation (quiet
     * hours, "wake only" mode).
     */
    public function events(string $content, PluginExecutionContext $context): string
    {
        return $this->run($context, function () use ($content, $context) {
            $presetId = (int) $context->preset->getId();
            $now      = $this->clock->now()->getTimestamp();
            $span     = trim($content);

            if ($span !== '') {
                $seconds = $this->span($span);
                if ($seconds === null) {
                    throw new HomeException(HomeException::USAGE, 'a window like "6h" or "2d", or empty for "since I last looked"');
                }
                return $this->formatter->events($this->events->since($presetId, $now - $seconds), 'Nothing happened in that window.');
            }

            $events = $this->events->since($presetId, $this->events->seenUntil($presetId));
            if ($events !== []) {
                $this->events->markSeen($presetId, max(array_map(fn ($e) => $e->at, $events)));
            }

            return $this->formatter->events($events);
        });
    }

    /**
     * [home ack]mom_motion | 3d[/home]
     * [home ack]mom_motion | 2d | will change the battery on Saturday[/home]
     * [home ack]mom_motion | off[/home]   — remove
     * [home ack][/home]                   — list
     */
    public function ack(string $content, PluginExecutionContext $context): string
    {
        return $this->run($context, function () use ($content, $context) {
            $preset = $context->preset;

            if (trim($content) === '') {
                return $this->formatter->acknowledgements($this->home->acknowledgements($preset));
            }

            [$alias, $span, $note] = $this->split($content, 3);
            $alias = mb_strtolower($alias);

            if (in_array(mb_strtolower($span), ['off', 'clear', 'remove', 'cancel'], true)) {
                $existed = $this->home->unacknowledge($preset, $alias);
                $this->cache->forget(self::ALERTS_KEY . $preset->getId());

                return $this->formatter->ackRemoved($alias, $existed);
            }

            $seconds = $this->span($span !== '' ? $span : self::DEFAULT_ACK);
            if ($seconds === null) {
                throw new HomeException(HomeException::USAGE, "say for how long, e.g. \"{$alias} | 12h\" or \"{$alias} | 3d\" "
                    . '(up to ' . AckStore::MAX_DAYS . "d), or \"{$alias} | off\"");
            }

            $ack = $this->home->acknowledge($preset, $alias, $seconds, $note);
            $this->cache->forget(self::ALERTS_KEY . $preset->getId());

            return $this->formatter->ack($ack);
        });
    }

    /**
     * [home turn]livingroom | left 0.5[/home]
     * [home turn]livingroom | home[/home]
     * [home turn]livingroom | door[/home]   (saved position)
     */
    public function turn(string $content, PluginExecutionContext $context): string
    {
        [$alias, $where] = $this->split($content, 2);

        return $this->run($context, function () use ($alias, $where, $context) {
            $result = $this->home->turn($context->preset, $alias, $where);
            $text   = $this->formatter->turn($result);
            $after  = $this->home->settings($context->preset)?->snapshotAfterTurn ?? true;

            if (!$after || $result->frame() === null) {
                return $text;
            }

            return $text . "\n" . $this->deliver($result->ref->alias, $result->frame(), null, $context);
        });
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * Run a command; a HomeException becomes an error the executor reports as
     * ERROR (the signal the model reacts to), with the reason in plain words.
     *
     * @param callable(): string $fn
     */
    protected function run(PluginExecutionContext $context, callable $fn): string
    {
        if (!$context->enabled) {
            throw new \RuntimeException('Home plugin is disabled.');
        }

        try {
            return $fn();
        } catch (HomeException $e) {
            throw new \RuntimeException(ucfirst($e->getMessage()) . '.', 0, $e);
        }
    }

    /** Hand a frame to the model: native image, or a description. */
    protected function deliver(string $alias, CameraFrame $frame, ?string $query, PluginExecutionContext $context): string
    {
        $preset = $context->preset;
        $header = $this->formatter->shotHeader($alias, $frame->fetchedAt);
        $image  = ImageData::fromBinary($frame->bytes, $frame->mimeType, "home:{$alias}");
        $name   = $alias . ' ' . $frame->fetchedAt->format('H:i:s') . '.jpg';

        $ref = $this->nativeImages->capture($image, $name, $preset);
        if ($ref !== null) {
            $this->setPluginExecutionMeta(NativeImageIntake::META_KEY, [$ref]);

            return "{$header} — attached to your next input as \"{$ref['name']}\".";
        }

        if (!$this->vision->isAvailable($preset)) {
            return "{$header}: snapshot taken, but Vision is not configured for this preset.";
        }

        $result = $this->vision->describeResult($image, $query, $preset);

        return $result->success
            ? "{$header}: {$result->text}"
            : "{$header}: vision error — " . ($result->error ?? 'unknown error');
    }

    /** @return string[] */
    protected function aliases(string $content): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $content))));
    }

    /** "a | b | c" → exactly $n trimmed parts, the last one keeping any further "|". */
    protected function split(string $content, int $n): array
    {
        return array_pad(array_map('trim', explode('|', $content, $n)), $n, '');
    }

    /** "30m", "12h", "3d", "1.5d" → seconds; null when unreadable. Bare number = hours. */
    protected function span(string $span): ?int
    {
        if (!preg_match('/^(\d+(?:[.,]\d+)?)\s*(m|min|h|d)?$/', mb_strtolower(trim($span)), $m)) {
            return null;
        }

        return (int) round((float) str_replace(',', '.', $m[1]) * match ($m[2] ?? 'h') {
            'm', 'min' => 60,
            'd'        => 86400,
            default    => 3600,
        });
    }

    /** @return string[] */
    protected function instructions(?HomeSettings $s): array
    {
        $turn = $s?->allowTurn ?? true;
        $max  = $s?->maxTurnSeconds ?? 3.0;

        $lines = [
            'Cameras: ' . $this->names($s?->cameras, $s),
            'Sensors: ' . $this->names($s?->sensors, $s),
            'Look through a camera:   [home look]livingroom[/home]',
            'Look with a question:    [home look]livingroom | is it raining?[/home]',
            'Read a sensor:           [home state]front_door[/home]',
            'Read several / all:      [home state]front_door, livingroom_temp[/home]  ·  [home state][/home]',
            'What changed:            [home history]livingroom_temp | 24h[/home]   (1h–10d; range, flat/step/trend, gaps; up to 5 sensors)',
            'What needs attention:    [home alerts][/home]   (dead sensors, low batteries, things left open)',
            'What happened:           [home events][/home]   (changes since you last asked)  ·  [home events]6h[/home]',
            'The human already knows: [home ack]mom_motion | 3d | will change the battery on Saturday[/home]',
            '                         (the alert stays visible but quiet; loud again when time is up; "| off" undoes)',
            'What is available:       [home list][/home]   (cameras with what they see, PTZ position and saved positions)',
        ];

        if ($turn) {
            $lines[] = "Turn a camera a little:  [home turn]livingroom | left 0.5[/home]   (left/right/up/down, seconds 0.2–{$max}; short moves, then look again)";
            $lines[] = 'Back to home position:   [home turn]livingroom | home[/home]';
            $lines[] = 'Go to a saved position:  [home turn]livingroom | door[/home]   (names from [home list])';
            $lines[] = 'Turning reports the PTZ position (pan/tilt) before and after the move.';
        }

        $lines[] = 'A value marked STALE is the last thing a sensor said before it went silent, not the current state.';
        $lines[] = 'A camera that sees no one says nothing about the rooms it does not see.';

        return $lines;
    }

    protected function schema(?HomeSettings $s): array
    {
        $turn    = $s?->allowTurn ?? true;
        $max     = $s?->maxTurnSeconds ?? 3.0;
        $methods = $turn
            ? ['look', 'turn', 'state', 'history', 'alerts', 'events', 'ack', 'list']
            : ['look', 'state', 'history', 'alerts', 'events', 'ack', 'list'];

        $content = 'look: camera name, optionally "| question" (e.g. "livingroom | is anyone there?"). '
            . 'state: sensor name(s), comma-separated, or empty for all; a value marked STALE is the last '
            . 'report of a silent sensor, not the current state. alerts, list: leave empty. '
            . 'history: "sensor[, sensor] | 24h" (1h–10d) — what changed: range, flat/step/trend against '
            . 'the sensor noise, gaps with no data. '
            . 'events: empty for what happened since you last asked, or a window like "6h". '
            . 'ack: "alias | 3d | note" when the human already knows about an alert (quiet, not hidden; '
            . 'loud again when time is up), "alias | off" to undo, empty to list.';
        if ($turn) {
            $content .= ' turn: "camera | direction seconds" with direction left/right/up/down and '
                . "seconds 0.2–{$max} (e.g. \"livingroom | left 0.5\"; short moves, look, repeat), "
                . '"camera | home" for the home position, or "camera | <saved position>" (names from list). '
                . 'Reports pan/tilt before and after; a snapshot is taken after turning. '
                . 'The picture can lag: after "No motion seen" look again before turning again.';
        }

        return [
            'name'        => self::PLUGIN_NAME,
            'description' => 'Your senses in the house: home cameras and sensors. '
                . 'Cameras: ' . $this->names($s?->cameras, $s) . '. Sensors: ' . $this->names($s?->sensors, $s) . '.',
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'method'  => ['type' => 'string', 'description' => 'Operation to perform', 'enum' => $methods],
                    'content' => ['type' => 'string', 'description' => $content],
                ],
                'required'   => ['method'],
            ],
        ];
    }

    protected function names(?array $refs, ?HomeSettings $s): string
    {
        if ($s === null) {
            return 'see [home list]';
        }

        return $refs ? implode(', ', array_keys($refs)) : '(none)';
    }
}
