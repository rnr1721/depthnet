<?php

namespace Tests\Unit\Services\Agent\Capabilities\Home\Support;

use App\Contracts\Agent\Capabilities\HomeProviderInterface;
use App\Services\Agent\Capabilities\Home\DTO\CameraFrame;
use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use App\Services\Agent\Capabilities\Home\DTO\HomeInfo;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;
use App\Services\Agent\Capabilities\Home\HomeException;
use Carbon\CarbonImmutable;

/**
 * An in-memory hub. States, history and frames are set by the test; every
 * service call is recorded. Frames are scripted: each cameraImage() call takes
 * the next one (the last repeats).
 */
class FakeHub implements HomeProviderInterface
{
    /** @var array<string, EntityState> */
    public array $states = [];
    /** @var array<string, list<EntityState>> */
    public array $history = [];
    /** @var list<string|HomeException> bytes, or an exception to throw */
    public array $frames = ['frame'];
    /** @var list<array{0: string, 1: string, 2: array}> */
    public array $calls = [];
    /** @var array<string, int> entity => how many times a press of it fails */
    public array $failPress = [];
    public ?HomeException $statesError = null;
    private int $frameIndex = 0;

    public function __construct(public array $config = [])
    {
    }

    public function set(string $id, string $state, array $attrs = [], ?string $changed = null, ?string $reported = null, ?string $updated = null): self
    {
        $t = fn (?string $v) => $v === null ? null : new \DateTimeImmutable($v);
        $this->states[$id] = new EntityState($id, $state, $attrs, $t($changed), $t($updated ?? $reported), $t($reported));

        return $this;
    }

    public function settings(): HomeSettings { return HomeSettings::fromConfig($this->config); }
    public function hubKey(): string { return 'http://fake'; }
    public function ping(): HomeInfo { return new HomeInfo('test', 'Home', ['recorder']); }

    public function states(): array
    {
        if ($this->statesError) { throw $this->statesError; }
        return $this->states;
    }

    public function history(array $entityIds, \DateTimeInterface $start, \DateTimeInterface $end): array
    {
        return array_intersect_key($this->history, array_flip($entityIds));
    }

    public function cameraImage(string $entityId): CameraFrame
    {
        $f = $this->frames[min($this->frameIndex++, count($this->frames) - 1)];
        if ($f instanceof HomeException) { throw $f; }
        return new CameraFrame($f, 'image/jpeg', CarbonImmutable::now());
    }

    public function callService(string $domain, string $service, array $data): void
    {
        $this->calls[] = [$domain, $service, $data];
        $id = $data['entity_id'] ?? '';
        if (($this->failPress[$id] ?? 0) > 0) {
            $this->failPress[$id]--;
            throw new HomeException(HomeException::HTTP, "press {$id} failed");
        }
    }

    /** @return list<string> entity ids pressed/selected, in order */
    public function touched(): array
    {
        return array_map(fn ($c) => $c[2]['entity_id'] ?? '?', $this->calls);
    }

    public function getDriverName(): string { return 'fake'; }
    public function getDisplayName(): string { return 'Fake'; }
    public function getConfigFields(): array { return []; }
    public function getDefaultConfig(): array { return []; }
    public function validateConfig(array $config): array { return []; }
}
