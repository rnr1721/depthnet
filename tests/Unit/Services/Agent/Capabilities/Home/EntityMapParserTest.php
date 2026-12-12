<?php

namespace Tests\Unit\Services\Agent\Capabilities\Home;

use App\Services\Agent\Capabilities\Home\Config\EntityMapParser;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;
use PHPUnit\Framework\TestCase;

class EntityMapParserTest extends TestCase
{
    public function test_plain_lines_labels_and_covers(): void
    {
        $r = (new EntityMapParser())->parse(<<<TXT
            # comment
            LivingRoom = camera.living_fluent | covers=sofa, desk, the hall door

            front_door=binary_sensor.door_1 | closed/open
            temp=sensor.t1
            TXT);

        $this->assertSame([], $r->errors);
        $this->assertSame(['livingroom', 'front_door', 'temp'], array_keys($r->refs));
        $this->assertSame('camera.living_fluent', $r->refs['livingroom']->entityId);
        $this->assertSame('sofa, desk, the hall door', $r->refs['livingroom']->covers);
        $this->assertSame(['closed', 'open'], [$r->refs['front_door']->offLabel, $r->refs['front_door']->onLabel]);
        $this->assertNull($r->refs['temp']->covers);
    }

    public function test_commas_do_not_split_lines(): void
    {
        // The old plugin split on commas too, which made "covers=a, b" impossible.
        $r = (new EntityMapParser())->parse('cam=camera.x | covers=a, b');

        $this->assertCount(1, $r->refs);
    }

    public function test_bad_lines_are_reported_with_line_numbers(): void
    {
        $r = (new EntityMapParser())->parse("ok=sensor.a\nnot a mapping\nok=sensor.b\nx=sensor.c | ???");

        $this->assertCount(3, $r->errors);
        $this->assertStringContainsString('line 2', $r->errors[0]);
        $this->assertStringContainsString('alias "ok" is used twice', $r->errors[1]);
        $this->assertStringContainsString('unknown hint', $r->errors[2]);
    }

    public function test_settings_are_clamped_and_entities_deduplicated(): void
    {
        $s = HomeSettings::fromConfig([
            'cameras'          => 'a=camera.x',
            'sensors'          => "t=sensor.t\nalso_t=sensor.t",
            'batteries'        => 'b=sensor.bat',
            'max_turn_seconds' => 99,
            'stale_hours'      => 'nonsense',
        ]);

        $this->assertSame(5.0, $s->maxTurnSeconds);
        $this->assertSame(6.0, $s->staleHours);
        $this->assertSame(['camera.x', 'sensor.t', 'sensor.bat'], $s->entityIds());
        $this->assertFalse($s->isEmpty());
        $this->assertTrue(HomeSettings::fromConfig([])->isEmpty());
    }
}
