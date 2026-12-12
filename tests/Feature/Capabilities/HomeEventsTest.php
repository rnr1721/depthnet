<?php

namespace Tests\Feature\Capabilities;

use App\Contracts\Agent\Wake\PresetWakerInterface;
use App\Contracts\Chat\InputPoolServiceInterface;
use App\Models\AiPreset;
use App\Models\Message;
use App\Services\Agent\Capabilities\Home\DTO\EntityRef;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;
use App\Services\Agent\Capabilities\Home\Events\DefaultClassifier;
use App\Services\Agent\Capabilities\Home\Events\EventLog;
use App\Services\Agent\Capabilities\Home\Events\HomeEvent;
use App\Services\Agent\Capabilities\Home\Events\HomeEventRouter;
use App\Services\Agent\Capabilities\Home\Events\MotionClassifier;
use App\Services\Agent\Capabilities\Home\Events\UnavailableClassifier;
use App\Services\Agent\Capabilities\Home\Events\WakeOnClassifier;
use App\Services\Agent\Capabilities\Home\Format\HomeFormatter;
use Carbon\CarbonImmutable;
use Carbon\FactoryImmutable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

/**
 * Events into the conversation, against a real messages table.
 *
 * The table lives on a connection of its own, an in-memory sqlite defined
 * here at runtime. Never the default connection: in Docker the environment
 * says DB_CONNECTION=mysql, which phpunit.xml does not override, and a cached
 * config would ignore phpunit.xml anyway. An earlier version of this test
 * used the default connection and tried to drop the production `messages`
 * table in tearDown — only a foreign key stopped it.
 */
class HomeEventsTest extends TestCase
{
    private const DB = 'home_events_test';

    private AiPreset $preset;
    private $pool;
    private $waker;
    private EventLog $log;
    private bool $poolMode = false;
    private array $poolItems = [];

    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-12T10:00:00+00:00');

        config(['database.connections.' . self::DB => [
            'driver'                  => 'sqlite',
            'database'                => ':memory:',
            'prefix'                  => '',
            'foreign_key_constraints' => false,
        ]]);
        $db = $this->app['db']->connection(self::DB);
        // Refuse to touch anything that is not a throwaway in-memory sqlite.
        if ($db->getDriverName() !== 'sqlite' || $db->getDatabaseName() !== ':memory:') {
            $this->fail('HomeEventsTest must run on an in-memory sqlite connection, got '
                . $db->getDriverName() . ' / ' . $db->getDatabaseName());
        }

        Schema::connection(self::DB)->create('messages', function ($t) {
            $t->id();
            $t->string('role');
            $t->longText('content')->nullable();
            $t->unsignedBigInteger('from_user_id')->nullable();
            $t->unsignedBigInteger('preset_id');
            $t->boolean('is_visible_to_user')->default(true);
            $t->json('metadata')->nullable();
            $t->boolean('compacted')->default(false);
            $t->timestamps();
        });

        $this->preset = new AiPreset();
        $this->preset->forceFill(['id' => 3, 'name' => 'Ada', 'input_mode' => 'single']);

        $this->pool = Mockery::mock(InputPoolServiceInterface::class);
        $this->pool->shouldReceive('isEnabled')->andReturnUsing(fn () => $this->poolMode);
        $this->pool->shouldReceive('getItems')->andReturnUsing(fn () => new \Illuminate\Database\Eloquent\Collection(array_map(
            fn ($k, $v) => (object) ['source_name' => $k, 'content' => $v], array_keys($this->poolItems), $this->poolItems)));
        $this->pool->shouldReceive('add')->andReturnUsing(function ($id, $name, $content) { $this->poolItems[$name] = $content; });
        $this->pool->shouldReceive('getAllAsJSON')->andReturnUsing(fn () => json_encode(['sources' => $this->poolItems]));
        $this->pool->shouldReceive('clear')->andReturnUsing(function () { $this->poolItems = []; });

        $this->waker = Mockery::mock(PresetWakerInterface::class);
        $this->log   = new EventLog(new Repository(new ArrayStore()));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        // No drop: the in-memory database disappears with its connection.
        $this->app['db']->purge(self::DB);
        Mockery::close();
        parent::tearDown();
    }

    public function test_smoke_wakes_with_an_input_row(): void
    {
        $this->waker->shouldReceive('wake')->once()->with(3)->andReturnTrue();

        $r = $this->router()->route($this->preset, $this->settings(), [$this->smoke('off', 'on')]);

        $this->assertTrue($r->woke);
        $row = $this->messages()->sole();
        $this->assertSame(Message::KIND_INPUT, $row->getKind());
        $this->assertSame(Message::SOURCE_HOME, $row->getSource());
        $this->assertTrue($row->isEpisodeHead());
        $this->assertStringContainsString("[Home] Needs attention now:\n- ⚠ kitchen_smoke: detected at 12:00 (was clear)", $row->content);
    }

    public function test_smoke_clearing_is_a_background_note_and_does_not_wake(): void
    {
        $this->waker->shouldNotReceive('wake');

        $r = $this->router()->route($this->preset, $this->settings(HomeSettings::EVENTS_ALL), [$this->smoke('on', 'off')]);

        $this->assertSame(1, $r->ambient);
        $this->assertSame(Message::KIND_AMBIENT, $this->messages()->sole()->getKind());
    }

    public function test_wake_only_mode_holds_doors_but_logs_them(): void
    {
        $r = $this->router()->route($this->preset, $this->settings(), [$this->door('off', 'on')]);

        $this->assertSame(1, $r->held);
        $this->assertSame(0, $this->messages()->count());
        $this->assertCount(1, $this->log->since(3, 0), '[home events] still shows it');
    }

    public function test_ambient_notes_are_glued_until_the_agent_speaks(): void
    {
        $router = $this->router();
        $all    = $this->settings(HomeSettings::EVENTS_ALL);

        $router->route($this->preset, $all, [$this->door('off', 'on')]);
        $router->route($this->preset, $all, [$this->door('on', 'off')]);
        $this->assertSame(1, $this->messages()->count());
        $row = $this->messages()->sole();
        $this->assertSame(2, substr_count($row->content, '- front_door:'));
        $this->assertCount(2, $row->metadata['home_events']);
        $this->assertFalse($row->isEpisodeHead());

        // The agent answered: the next note is a new row.
        $this->messages()->create(['role' => 'assistant', 'content' => 'ok', 'preset_id' => 3, 'metadata' => []]);
        $router->route($this->preset, $all, [$this->door('off', 'on')]);
        $this->assertSame(3, $this->messages()->count());
    }

    public function test_quiet_hours_hold_background_but_not_smoke(): void
    {
        $this->waker->shouldReceive('wake')->once()->andReturnTrue();
        // 12:00 local is inside 11:00-13:00.
        $settings = HomeSettings::fromConfig(['sensors' => $this->sensors(), 'events_mode' => 'all', 'quiet_hours' => '11:00-13:00']);

        $r = $this->router()->route($this->preset, $settings, [$this->door('off', 'on'), $this->smoke('off', 'on')]);

        $this->assertSame([1, 1, 1], [$r->held, $r->wake, $this->messages()->count()]);
    }

    public function test_motion_and_numbers_and_dropouts_are_ignored_by_default(): void
    {
        $motion  = new HomeEvent(new EntityRef('hall_motion', 'binary_sensor.hall_motion'), 'off', 'on', CarbonImmutable::now()->getTimestamp(), 'motion');
        $temp    = new HomeEvent(new EntityRef('temp', 'sensor.temp'), '21', '22', CarbonImmutable::now()->getTimestamp(), 'temperature');
        $dropout = new HomeEvent(new EntityRef('front_door', 'binary_sensor.front_door'), 'off', 'unavailable', CarbonImmutable::now()->getTimestamp(), 'door');

        $r = $this->router()->route($this->preset, $this->settings(HomeSettings::EVENTS_ALL), [$motion, $temp, $dropout]);

        $this->assertSame(3, $r->ignored);
        $this->assertSame(0, $this->messages()->count());
    }

    public function test_pool_mode_appends_and_a_wake_flushes(): void
    {
        $this->poolMode = true;
        $this->waker->shouldReceive('wake')->once()->andReturnTrue();
        $router = $this->router();

        $router->route($this->preset, $this->settings(HomeSettings::EVENTS_ALL), [$this->door('off', 'on')]);
        $router->route($this->preset, $this->settings(HomeSettings::EVENTS_ALL), [$this->door('on', 'off')]);
        $this->assertSame(2, substr_count($this->poolItems['home'], 'front_door'));
        $this->assertSame(0, $this->messages()->count());

        $router->route($this->preset, $this->settings(HomeSettings::EVENTS_ALL), [$this->smoke('off', 'on')]);
        $this->assertSame([], $this->poolItems, 'flushed');
        $this->assertStringContainsString('kitchen_smoke', $this->messages()->sole()->content);
    }

    // -------------------------------------------------------------------------

    private function router(): HomeEventRouter
    {
        return new HomeEventRouter(
            (new Message())->setConnection(self::DB), $this->pool, $this->waker, $this->log,
            new HomeFormatter(FactoryImmutable::getDefaultInstance(), 'Europe/Kyiv'),
            [new UnavailableClassifier(), new WakeOnClassifier(), new MotionClassifier(), new DefaultClassifier()],
        );
    }

    private function messages(): \Illuminate\Database\Eloquent\Builder
    {
        return (new Message())->setConnection(self::DB)->newQuery();
    }

    private function settings(string $mode = HomeSettings::EVENTS_WAKE): HomeSettings
    {
        return HomeSettings::fromConfig(['sensors' => $this->sensors(), 'events_mode' => $mode]);
    }

    private function sensors(): string
    {
        return "front_door=binary_sensor.front_door | closed/open\nkitchen_smoke=binary_sensor.kitchen_smoke";
    }

    private function smoke(string $from, string $to): HomeEvent
    {
        return new HomeEvent(new EntityRef('kitchen_smoke', 'binary_sensor.kitchen_smoke'), $from, $to, CarbonImmutable::now()->getTimestamp(), 'smoke');
    }

    private function door(string $from, string $to): HomeEvent
    {
        return new HomeEvent(new EntityRef('front_door', 'binary_sensor.front_door', 'closed', 'open'), $from, $to, CarbonImmutable::now()->getTimestamp(), 'door');
    }
}
