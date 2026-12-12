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
    ) {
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
