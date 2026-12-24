<?php

namespace App\Services\Chat;

use App\Models\AiPreset;
use App\Models\Message;
use App\Services\Agent\Capabilities\Vision\VisionImageStore;
use Illuminate\Database\Eloquent\Builder;
use Psr\Log\LoggerInterface;

/**
 * Old messages of a preset, by its own setting:
 *
 *   keep     nothing happens (default)
 *   prompts  the copy of the system prompt stored with every agent message is
 *            dropped; the conversation itself stays whole
 *   delete   the messages are deleted, images they carried included
 *
 * Age alone never deletes what the agent still thinks with. An agent silent for
 * two months would otherwise wake up with an empty context. Kept whatever their
 * age: the newest messages (at least the context window), and, where compaction
 * is on, everything not folded yet.
 */
class MessageCleaner
{
    public const KEEP    = 'keep';
    public const PROMPTS = 'prompts';
    public const DELETE  = 'delete';
    public const MODES   = [self::KEEP, self::PROMPTS, self::DELETE];

    /** Newest messages that are never deleted, even with a tiny context limit. */
    private const MIN_KEPT = 100;

    private const CHUNK = 500;

    public function __construct(
        protected Message $messageModel,
        protected VisionImageStore $visionImages,
        protected LoggerInterface $logger,
    ) {
    }

    /**
     * @return array{mode: string, affected: int}
     */
    public function clean(AiPreset $preset, bool $dryRun = false): array
    {
        $mode  = $preset->getMessageCleanup();
        $query = match ($mode) {
            self::PROMPTS => $this->old($preset)->whereNotNull('system_prompt'),
            self::DELETE  => $this->deletable($preset),
            default       => null,
        };

        if ($query === null) {
            return ['mode' => $mode, 'affected' => 0];
        }

        if ($dryRun) {
            return ['mode' => $mode, 'affected' => $query->count()];
        }

        $affected = 0;

        // Walks by id in small steps: no long locks on a table agents write to.
        $query->select(['id', 'metadata'])->chunkById(self::CHUNK, function ($messages) use ($preset, $mode, &$affected) {
            $rows = $this->messageModel->newQuery()->whereIn('id', $messages->modelKeys());

            if ($mode === self::PROMPTS) {
                // toBase(): the messages themselves did not change, updated_at stays
                $affected += $rows->toBase()->update(['system_prompt' => null]);

                return;
            }

            $affected += $rows->delete();

            // A bulk delete fires no model events, so images are dropped explicitly
            foreach ($messages as $message) {
                $refs = VisionImageStore::refsFromMetadata($message->metadata);
                if ($refs !== []) {
                    $this->visionImages->deleteRefs($preset->getId(), $refs);
                }
            }
        });

        if ($affected > 0) {
            $this->logger->info('MessageCleaner: old messages cleaned', [
                'preset_id' => $preset->getId(),
                'mode'      => $mode,
                'days'      => $preset->getMessageCleanupDays(),
                'affected'  => $affected,
            ]);
        }

        return ['mode' => $mode, 'affected' => $affected];
    }

    private function old(AiPreset $preset): Builder
    {
        return $this->messageModel->newQuery()
            ->where('preset_id', $preset->getId())
            ->where('created_at', '<', now()->subDays($preset->getMessageCleanupDays()));
    }

    private function deletable(AiPreset $preset): Builder
    {
        $kept = max(
            self::MIN_KEPT,
            $preset->getMaxContextLimit() + (int) $preset->getCompactionWatchdogLimit(),
            (int) $preset->getMaxContextLimitExtended() + (int) $preset->getCompactionWatchdogLimit(),
        );

        // role=system rows are not part of the context window, so they don't count
        $oldestKept = $this->messageModel->newQuery()
            ->where('preset_id', $preset->getId())
            ->where('role', '!=', 'system')
            ->orderByDesc('id')
            ->skip($kept - 1)
            ->value('id');

        return $this->old($preset)
            // Fewer messages than that: nothing to delete
            ->where('id', '<', (int) $oldestKept)
            ->when($preset->hasCompaction(), fn (Builder $q) => $q->where('compacted', true));
    }
}
