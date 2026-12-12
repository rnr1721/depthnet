<?php

namespace App\Services\Agent\Capabilities\Home\Events;

use App\Contracts\Agent\Wake\PresetWakerInterface;
use App\Contracts\Chat\InputPoolServiceInterface;
use App\Models\AiPreset;
use App\Models\Message;
use App\Services\Agent\Capabilities\Home\DTO\HomeSettings;
use App\Services\Agent\Capabilities\Home\Format\HomeFormatter;

/**
 * Puts events where the agent will see them.
 *
 *   wake     a KIND_INPUT row (it is addressed to the agent: "the smoke
 *            detector went off"), then the agent is woken
 *   ambient  a KIND_AMBIENT row: information, not a question. Consecutive
 *            ambient notes are glued into ONE row until the agent's next turn,
 *            so a door opening twelve times is one note, not twelve turns.
 *            Never wakes. Not written in "wake only" mode or quiet hours —
 *            still in the event log.
 *
 * Pool mode: one pool item named "home", appended to while it waits.
 */
class HomeEventRouter
{
    public const POOL_SOURCE = 'home';

    /** @var list<EventClassifierInterface> */
    protected array $classifiers;

    /**
     * @param iterable<EventClassifierInterface> $classifiers in order of precedence
     */
    public function __construct(
        protected Message $messageModel,
        protected InputPoolServiceInterface $pool,
        protected PresetWakerInterface $waker,
        protected EventLog $log,
        protected HomeFormatter $formatter,
        iterable $classifiers = [],
    ) {
        $this->classifiers = is_array($classifiers) ? array_values($classifiers) : iterator_to_array($classifiers, false);
    }

    /** @param list<HomeEvent> $events */
    public function route(AiPreset $preset, HomeSettings $settings, array $events): RouteReport
    {
        $presetId = (int) $preset->getId();
        $wake = $ambient = $kept = [];
        $ignored  = 0;

        foreach ($events as $event) {
            $event = $event->routed($this->classify($event, $settings));
            match ($event->route) {
                HomeEvent::WAKE    => $wake[] = $event,
                HomeEvent::AMBIENT => $ambient[] = $event,
                default            => $ignored++,
            };
            if ($event->route !== HomeEvent::IGNORE) {
                $kept[] = $event;
            }
        }

        $this->log->append($presetId, $kept);

        $held = 0;
        if ($ambient !== []) {
            $writable = $settings->eventsMode === HomeSettings::EVENTS_ALL;
            $ambient  = array_values(array_filter($ambient, function (HomeEvent $e) use ($writable, $settings, &$held) {
                if (!$writable || $settings->isQuiet($this->formatter->minuteOfDay($e->at))) {
                    $held++;
                    return false;
                }
                return true;
            }));
        }

        if ($ambient !== []) {
            $this->writeAmbient($preset, $ambient);
        }

        $woke = false;
        if ($wake !== []) {
            $this->writeWake($preset, $wake);
            $woke = $this->waker->wake($presetId);
        }

        return new RouteReport(count($wake), count($ambient), $held, $ignored, $woke);
    }

    protected function classify(HomeEvent $event, HomeSettings $settings): string
    {
        foreach ($this->classifiers as $c) {
            if (($route = $c->classify($event, $settings)) !== null) {
                return $route;
            }
        }

        return HomeEvent::IGNORE;
    }

    /** @param list<HomeEvent> $events */
    protected function writeWake(AiPreset $preset, array $events): void
    {
        $text = $this->formatter->wakeMessage($events);

        $content = $text;

        // Pool mode: same as the messenger — a call flushes the pool into a
        // turn, so the cycle the wake starts sees everything that waited.
        if ($this->pool->isEnabled($preset)) {
            $this->appendToPool($preset, $text);
            $content = (string) $this->pool->getAllAsJSON($preset);
            $this->pool->clear((int) $preset->getId(), true);
        }

        $this->messageModel->create([
            'role'               => 'user',
            'content'            => $content,
            'from_user_id'       => null,
            'preset_id'          => $preset->getId(),
            'is_visible_to_user' => true,
            'metadata'           => [
                'source'      => Message::SOURCE_HOME,
                'kind'        => Message::KIND_INPUT,
                'wake'        => true,
                'home_events' => array_map(fn (HomeEvent $e) => $e->toArray(), $events),
            ],
        ]);
    }

    /** @param list<HomeEvent> $events */
    protected function writeAmbient(AiPreset $preset, array $events): void
    {
        if ($this->pool->isEnabled($preset)) {
            $this->appendToPool($preset, $this->formatter->ambientLines($events));
            return;
        }

        $last = $this->messageModel->newQuery()
            ->where('preset_id', $preset->getId())
            ->orderByDesc('id')
            ->first();

        // Glue onto the previous note while nothing has happened since.
        if ($last !== null && $last->role === 'user'
            && $last->getSource() === Message::SOURCE_HOME && $last->getKind() === Message::KIND_AMBIENT) {
            $meta                = $last->metadata ?? [];
            $meta['home_events'] = array_merge($meta['home_events'] ?? [], array_map(fn ($e) => $e->toArray(), $events));
            $last->content       = rtrim((string) $last->content) . "\n" . $this->formatter->ambientLines($events);
            $last->metadata      = $meta;
            $last->save();
            return;
        }

        $this->messageModel->create([
            'role'               => 'user',
            'content'            => $this->formatter->ambientMessage($events),
            'from_user_id'       => null,
            'preset_id'          => $preset->getId(),
            'is_visible_to_user' => true,
            'metadata'           => [
                'source'      => Message::SOURCE_HOME,
                'kind'        => Message::KIND_AMBIENT,
                'home_events' => array_map(fn (HomeEvent $e) => $e->toArray(), $events),
            ],
        ]);
    }

    /**
     * The pool overwrites an item by source name, so append to what waits.
     * A real (non-synthetic) item: an ambient-only flush then opens an episode
     * instead of being dropped as an empty continuation — the lossless choice.
     */
    protected function appendToPool(AiPreset $preset, string $text): void
    {
        $presetId = (int) $preset->getId();
        $current  = $this->pool->getItems($presetId)->firstWhere('source_name', self::POOL_SOURCE);
        $content  = $current !== null ? rtrim((string) $current->content) . "\n" . $text : $text;

        $this->pool->add($presetId, self::POOL_SOURCE, $content);
    }
}
