<?php

namespace Tests\Unit\Services\Agent\Capabilities\Home;

use App\Services\Agent\Capabilities\Home\DTO\EntityState;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;
use App\Services\Agent\Capabilities\Home\Events\EventDetector;
use PHPUnit\Framework\TestCase;

class EventDetectorTest extends TestCase
{
    private HomeSettings $settings;

    protected function setUp(): void
    {
        $this->settings = HomeSettings::fromConfig(['sensors' => "door=binary_sensor.door | closed/open\ntemp=sensor.temp"]);
    }

    public function test_first_sight_is_a_baseline(): void
    {
        $r = (new EventDetector())->detect($this->settings, [], ['binary_sensor.door' => $this->s('binary_sensor.door', 'off', 100)]);

        $this->assertSame([], $r['events']);
        $this->assertSame(['binary_sensor.door' => ['off', 100]], $r['snapshot']);
    }

    public function test_a_change_is_an_event_at_the_hubs_time(): void
    {
        $r = (new EventDetector())->detect($this->settings, ['binary_sensor.door' => ['off', 100]],
            ['binary_sensor.door' => $this->s('binary_sensor.door', 'on', 160)]);

        $this->assertCount(1, $r['events']);
        $e = $r['events'][0];
        $this->assertSame(['door', 'off', 'on', 160, false], [$e->ref->alias, $e->from, $e->to, $e->at, $e->bounced]);
    }

    public function test_open_and_closed_between_two_polls_is_not_swallowed(): void
    {
        $r = (new EventDetector())->detect($this->settings, ['binary_sensor.door' => ['off', 100]],
            ['binary_sensor.door' => $this->s('binary_sensor.door', 'off', 170)]);

        $this->assertTrue($r['events'][0]->bounced);
    }

    public function test_nothing_new_is_nothing(): void
    {
        $r = (new EventDetector())->detect($this->settings, ['binary_sensor.door' => ['off', 100]],
            ['binary_sensor.door' => $this->s('binary_sensor.door', 'off', 100)]);

        $this->assertSame([], $r['events']);
    }

    public function test_a_sensor_added_later_is_baselined_alone(): void
    {
        $r = (new EventDetector())->detect($this->settings, ['binary_sensor.door' => ['off', 100]], [
            'binary_sensor.door' => $this->s('binary_sensor.door', 'on', 150),
            'sensor.temp'        => $this->s('sensor.temp', '21', 150),
        ]);

        $this->assertSame(['door'], array_map(fn ($e) => $e->ref->alias, $r['events']));
        $this->assertArrayHasKey('sensor.temp', $r['snapshot']);
    }

    public function test_missing_entity_is_left_to_alerts(): void
    {
        $r = (new EventDetector())->detect($this->settings, ['binary_sensor.door' => ['off', 100]], []);

        $this->assertSame([], $r['events']);
    }

    private function s(string $id, string $state, int $changedAt): EntityState
    {
        return new EntityState($id, $state, [], (new \DateTimeImmutable())->setTimestamp($changedAt));
    }
}
