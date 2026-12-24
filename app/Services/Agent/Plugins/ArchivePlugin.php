<?php

namespace App\Services\Agent\Plugins;

use App\Contracts\Agent\CommandPluginInterface;
use App\Services\Agent\Archive\DialogueArchive;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Services\Agent\Plugins\Traits\PluginConfigTrait;
use App\Services\Agent\Plugins\Traits\PluginExecutionMetaTrait;
use App\Services\Agent\Plugins\Traits\PluginMethodTrait;

/**
 * ArchivePlugin — read the conversation behind a memory.
 *
 * Meant to be carried by the direct-memory skill rather than shown all the time:
 * it is needed rarely, to check a memory against what was really said.
 *
 *   [archive]note:123[/archive]              — the place a note came from
 *   [archive]episode:45 | 10[/archive]       — a journal entry, 10 messages each side
 *   [archive before]message:9870[/archive]   — read on, earlier
 *   [archive after]message:9880[/archive]    — read on, later
 *
 * Read-only.
 */
class ArchivePlugin implements CommandPluginInterface
{
    use PluginMethodTrait;
    use PluginConfigTrait;
    use PluginExecutionMetaTrait;

    public const PLUGIN_NAME = 'archive';

    public function __construct(
        protected DialogueArchive $archive,
    ) {
    }

    public function getName(): string
    {
        return self::PLUGIN_NAME;
    }

    public function getDescription(array $config = []): string
    {
        return 'Read the original conversation behind a memory: what was really said when a note, '
            . 'a journal entry or a fact about a person was written. Read-only.';
    }

    public function getInstructions(array $config = []): array
    {
        return [
            'Conversation behind a note:      [archive]note:123[/archive]',
            'Behind a journal entry:          [archive]episode:45[/archive]',
            'Behind a fact about a person:    [archive]person:7[/archive]',
            'What was said at a time:         [archive]time:2026-12-09 14:30[/archive], [archive]time:2026-12-09[/archive]',
            'More messages on each side:      [archive]note:123 | 10[/archive]',
            'Read on, earlier or later:       [archive before]message:9870[/archive], [archive after]message:9880[/archive]',
        ];
    }

    public function getToolSchema(array $config = []): array
    {
        return [
            'name'        => self::PLUGIN_NAME,
            'description' => $this->getDescription($config),
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'method' => [
                        'type'        => 'string',
                        'description' => 'execute (default): the place and what was around it. '
                            . 'before / after: read on from a message in that direction.',
                        'enum'        => ['execute', 'before', 'after'],
                    ],
                    'content' => [
                        'type'        => 'string',
                        'description' => 'What to look behind: note:ID, episode:ID (journal entry), person:ID (a fact), '
                            . 'message:ID, or time:YYYY-MM-DD HH:MM. Add " | N" for the number of messages, up to ' . DialogueArchive::MAX_RADIUS
                            . ' (default ' . DialogueArchive::DEFAULT_RADIUS . '); fewer messages are shown more fully. Example: "note:123 | 10".',
                    ],
                ],
                'required'   => ['content'],
            ],
        ];
    }

    public function execute(string $content, PluginExecutionContext $context): string
    {
        return $this->read($content, $context, true, true);
    }

    /** [archive before]message:9870 | 10[/archive] */
    public function before(string $content, PluginExecutionContext $context): string
    {
        return $this->read($content, $context, true, false);
    }

    /** [archive after]message:9880 | 10[/archive] */
    public function after(string $content, PluginExecutionContext $context): string
    {
        return $this->read($content, $context, false, true);
    }

    private function read(string $content, PluginExecutionContext $context, bool $before, bool $after): string
    {
        if (!$context->enabled) {
            return 'Error: Archive plugin is disabled.';
        }

        [$target, $count] = array_pad(array_map('trim', explode('|', $content, 2)), 2, '');
        $count = $count === '' ? DialogueArchive::DEFAULT_RADIUS : (int) $count;
        $count = max(1, min(DialogueArchive::MAX_RADIUS, $count));

        return $this->archive->read($context->preset, $target, $before ? $count : 0, $after ? $count : 0);
    }

    // ── Config ────────────────────────────────────────────────────────────────

    public function getConfigFields(): array
    {
        return [
            'enabled' => [
                'type'        => 'checkbox',
                'label'       => 'Enable Archive Plugin',
                'description' => 'Lets the agent read the original conversation behind a memory. '
                    . 'Best left to the direct-memory skill, so that it takes no context until needed.',
                'required'    => false,
            ],
        ];
    }

    public function getDefaultConfig(): array
    {
        return ['enabled' => false];
    }

    // ── Boilerplate ───────────────────────────────────────────────────────────

    public function getCustomSuccessMessage(): ?string
    {
        return null;
    }

    public function getCustomErrorMessage(): ?string
    {
        return null;
    }

    public function canBeMerged(): bool
    {
        return false;
    }

    public function getMergeSeparator(): ?string
    {
        return null;
    }

    public function getSelfClosingTags(): array
    {
        return [];
    }

    /** Sharing a memory does not mean sharing the conversations behind it. */
    public function allowsCrossPresetExecution(): bool
    {
        return false;
    }
}
