<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

use App\Services\Agent\Capabilities\Home\Config\EntityMapParser;

/**
 * The operator's choices for one preset, parsed and clamped. Built from the
 * capability config by any home driver (see ProvidesHomeFields).
 */
final class HomeSettings
{
    /**
     * @param array<string, EntityRef> $cameras   keyed by alias
     * @param array<string, EntityRef> $sensors   keyed by alias
     * @param array<string, EntityRef> $batteries keyed by alias
     */
    public function __construct(
        public readonly array $cameras = [],
        public readonly array $sensors = [],
        public readonly array $batteries = [],
        public readonly float $staleHours = 6.0,
        public readonly float $lowBattery = 15.0,
        public readonly float $openAlertHours = 1.0,
        public readonly bool $allowTurn = true,
        public readonly float $maxTurnSeconds = 3.0,
        public readonly float $maxSettleSeconds = 15.0,
        public readonly bool $snapshotAfterTurn = true,
        public readonly string $eventsMode = self::EVENTS_WAKE,
        public readonly array $wakeOn = self::DEFAULT_WAKE_ON,
        public readonly ?array $quietHours = null,
        public readonly bool $motionEvents = false,
        public readonly float $motionWaitSeconds = 6.0,
    ) {
    }

    /** No events at all. */
    public const EVENTS_OFF  = 'off';
    /** Only what should wake the agent (smoke, leak, …). The default. */
    public const EVENTS_WAKE = 'wake';
    /** Also background changes (doors, windows) as ambient rows. */
    public const EVENTS_ALL  = 'all';

    public const DEFAULT_WAKE_ON = ['smoke', 'gas', 'moisture', 'carbon_monoxide', 'safety'];

    /** Whether a time (minutes since local midnight) falls into the quiet hours. */
    public function isQuiet(int $minuteOfDay): bool
    {
        if ($this->quietHours === null) {
            return false;
        }
        [$from, $to] = $this->quietHours;

        return $from <= $to
            ? $minuteOfDay >= $from && $minuteOfDay < $to
            : $minuteOfDay >= $from || $minuteOfDay < $to;   // over midnight
    }

    /** "23:00-07:00" → [1380, 420]; null when empty or unreadable. */
    public static function parseQuietHours(string $raw): ?array
    {
        if (!preg_match('/^\s*(\d{1,2}):(\d{2})\s*[-–]\s*(\d{1,2}):(\d{2})\s*$/u', $raw, $m)) {
            return null;
        }
        $from = (int) $m[1] * 60 + (int) $m[2];
        $to   = (int) $m[3] * 60 + (int) $m[4];

        return $from < 1440 && $to < 1440 && $from !== $to ? [$from, $to] : null;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function fromConfig(array $config, EntityMapParser $parser = new EntityMapParser()): self
    {
        $num = fn (string $key, float $default, float $min, float $max): float
            => max($min, min($max, is_numeric($config[$key] ?? null) ? (float) $config[$key] : $default));

        return new self(
            cameras:           $parser->parse((string) ($config['cameras'] ?? ''))->refs,
            sensors:           $parser->parse((string) ($config['sensors'] ?? ''))->refs,
            batteries:         $parser->parse((string) ($config['batteries'] ?? ''))->refs,
            staleHours:        $num('stale_hours', 6, 0, 168),
            lowBattery:        $num('low_battery', 15, 0, 100),
            openAlertHours:    $num('open_alert_hours', 1, 0, 168),
            allowTurn:         (bool) ($config['allow_turn'] ?? true),
            maxTurnSeconds:    $num('max_turn_seconds', 3, 0.2, 5),
            maxSettleSeconds:  $num('max_settle_seconds', 15, 2, 30),
            snapshotAfterTurn: (bool) ($config['snapshot_after_turn'] ?? true),
            eventsMode:        in_array($config['events_mode'] ?? null, [self::EVENTS_OFF, self::EVENTS_WAKE, self::EVENTS_ALL], true)
                ? $config['events_mode'] : self::EVENTS_WAKE,
            wakeOn:            isset($config['wake_on'])
                ? array_values(array_filter(array_map(fn ($x) => mb_strtolower(trim($x)), preg_split('/[\s,]+/', (string) $config['wake_on']) ?: [])))
                : self::DEFAULT_WAKE_ON,
            quietHours:        self::parseQuietHours((string) ($config['quiet_hours'] ?? '')),
            motionEvents:      (bool) ($config['motion_events'] ?? false),
            motionWaitSeconds: $num('motion_wait_seconds', 6, 2, 30),
        );
    }

    /**
     * Every entity id the agent can be shown, once.
     *
     * @return string[]
     */
    public function entityIds(): array
    {
        $ids = [];
        foreach ([$this->cameras, $this->sensors, $this->batteries] as $refs) {
            foreach ($refs as $ref) {
                $ids[$ref->entityId] = true;
            }
        }

        return array_keys($ids);
    }

    public function isEmpty(): bool
    {
        return $this->cameras === [] && $this->sensors === [] && $this->batteries === [];
    }
}
