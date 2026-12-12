<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

/**
 * One entity's state as the hub reported it.
 *
 * Times are what the hub knows, not what we observed:
 *   lastChanged  — the value last changed
 *   lastUpdated  — the value or an attribute last changed
 *   lastReported — the device last reported at all, even the same value
 *                  (HA 2024.3+). The only honest "is it alive?" signal.
 * Any of them may be null (older hubs, minimal history rows).
 */
final class EntityState
{
    /**
     * @param array<string, mixed> $attributes
     */
    public function __construct(
        public readonly string $entityId,
        public readonly string $state,
        public readonly array $attributes = [],
        public readonly ?\DateTimeImmutable $lastChanged = null,
        public readonly ?\DateTimeImmutable $lastUpdated = null,
        public readonly ?\DateTimeImmutable $lastReported = null,
    ) {
    }

    public function domain(): string
    {
        return strstr($this->entityId, '.', true) ?: $this->entityId;
    }

    /** The hub has no value: device gone, integration down, never reported. */
    public function isUnknown(): bool
    {
        return in_array($this->state, ['unavailable', 'unknown', ''], true);
    }

    public function deviceClass(): ?string
    {
        $v = $this->attributes['device_class'] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    public function unit(): ?string
    {
        $v = $this->attributes['unit_of_measurement'] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    public function friendlyName(): ?string
    {
        $v = $this->attributes['friendly_name'] ?? null;
        return is_string($v) && $v !== '' ? $v : null;
    }

    public function numeric(): ?float
    {
        return is_numeric($this->state) ? (float) $this->state : null;
    }

    /** Latest moment the device is known to have been alive. */
    public function lastSeen(): ?\DateTimeImmutable
    {
        return $this->lastReported ?? $this->lastUpdated ?? $this->lastChanged;
    }
}
