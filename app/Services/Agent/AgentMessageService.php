<?php

namespace App\Services\Agent;

use App\Contracts\Agent\AgentJobServiceFactoryInterface;
use App\Contracts\Agent\AgentMessageServiceInterface;
use App\Contracts\Chat\ChatStatusServiceInterface;
use App\Contracts\Chat\InputPoolServiceInterface;
use App\Models\AiPreset;
use App\Models\Message;
use App\Jobs\HandoffAwaitTimeout;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Support\Str;
use Psr\Log\LoggerInterface;

/**
 * Delivers messages between agent presets.
 *
 * Reply-to tracking uses cache with TTL (default 20 minutes).
 * If the target doesn't respond within TTL, the reply-to expires
 * automatically — no stale state left behind.
 *
 * AgentJobServiceInterface is lazy-loaded via the container to break
 * a circular dependency chain.
 */
class AgentMessageService implements AgentMessageServiceInterface
{
    private const REPLY_TO_PREFIX = 'handoff_reply_to_';

    /** Public so the job service can see an await without a circular dependency. */
    public const AWAIT_PREFIX = 'handoff_await_';

    /** Reply-to TTL in seconds (20 minutes) */
    private const REPLY_TO_TTL = 1200;

    public function __construct(
        protected InputPoolServiceInterface $inputPoolService,
        protected ChatStatusServiceInterface $chatStatusService,
        protected Cache $cache,
        protected AgentJobServiceFactoryInterface $agentJobServiceFactory,
        protected Message $messageModel,
        protected LoggerInterface $logger,
    ) {
    }

    /**
     * @inheritDoc
     */
    public function deliver(
        AiPreset $fromPreset,
        AiPreset $toPreset,
        string $message,
        bool $triggerThinking = true,
        bool $setReplyTo = true
    ): void {
        $targetPresetId = $toPreset->getId();
        $sourceName = $fromPreset->getAvailableName();

        if ($this->inputPoolService->isEnabled($toPreset)) {
            $this->inputPoolService->add($targetPresetId, $sourceName, $message);
            $content = $this->inputPoolService->getAllAsJSON($toPreset);

            $this->messageModel->create([
                'role'               => 'user',
                'content'            => $content,
                'from_user_id'       => null,
                'preset_id'          => $targetPresetId,
                'is_visible_to_user' => true,
                'metadata'           => ['source' => Message::SOURCE_AGENT, 'kind' => Message::KIND_INPUT],
            ]);
        } else {
            $label = "handoff response from {$sourceName}:";
            $content = "{$label}\n{$message}";

            $this->messageModel->create([
                'role'               => 'user',
                'content'            => $content,
                'from_user_id'       => null,
                'preset_id'          => $targetPresetId,
                'is_visible_to_user' => true,
                'metadata'           => ['source' => Message::SOURCE_AGENT, 'kind' => Message::KIND_INPUT],
            ]);
        }

        if ($setReplyTo) {
            $this->cache->put(
                self::REPLY_TO_PREFIX . $targetPresetId,
                $fromPreset->getId(),
                self::REPLY_TO_TTL
            );
        }

        // A preset sleeping on an await is woken by the first delivery to it,
        // whoever sends it: the awaited target's reply, a forward from a third
        // preset, or the target handing off back instead of replying.
        if ($this->getAwait($targetPresetId) !== null) {
            $this->clearAwait($targetPresetId);
            $triggerThinking = true;
        }

        if ($triggerThinking) {
            $isActive = $this->chatStatusService->getPresetStatus($targetPresetId);
            $this->agentJobServiceFactory->make()->start($targetPresetId, !$isActive);
        }

        // Remove the delivered item so it doesn't appear again
        // in the next pool flush (e.g. when user sends a message)
        $this->inputPoolService->removeItem($targetPresetId, $sourceName);

        $this->logger->debug('AgentMessageService: delivered', [
            'from'      => $fromPreset->getId(),
            'to'        => $targetPresetId,
            'mode'      => $this->inputPoolService->isEnabled($toPreset) ? 'pool' : 'plain',
            'reply_to'  => $setReplyTo,
            'trigger'   => $triggerThinking,
        ]);
    }

    /**
     * @inheritDoc
     */
    public function getReplyTo(int $presetId): ?int
    {
        $value = $this->cache->get(self::REPLY_TO_PREFIX . $presetId);

        return $value ? (int) $value : null;
    }

    /**
     * @inheritDoc
     */
    public function clearReplyTo(int $presetId): void
    {
        $this->cache->forget(self::REPLY_TO_PREFIX . $presetId);
    }

    /**
     * @inheritDoc
     */
    public function forwardReplyTo(int $presetId, int $replyToPresetId): void
    {
        $this->cache->put(self::REPLY_TO_PREFIX . $presetId, $replyToPresetId, self::REPLY_TO_TTL);
    }

    /**
     * @inheritDoc
     */
    public function beginAwait(AiPreset $caller, AiPreset $target, int $timeoutSeconds): void
    {
        // The reply-to that routes the answer back must outlive the wait.
        $timeoutSeconds = max(10, min($timeoutSeconds, self::REPLY_TO_TTL - 60));
        $token          = Str::random(16);

        $this->cache->put(self::AWAIT_PREFIX . $caller->getId(), [
            'target_id'   => $target->getId(),
            'target_name' => $target->getAvailableName(),
            'since'       => time(),
            'deadline'    => time() + $timeoutSeconds,
            'token'       => $token,
        ], $timeoutSeconds + 120);

        HandoffAwaitTimeout::dispatch($caller->getId(), $token)
            ->onQueue('ai')
            ->delay($timeoutSeconds);

        $this->logger->info('AgentMessageService: awaiting reply', [
            'caller'  => $caller->getId(),
            'target'  => $target->getId(),
            'timeout' => $timeoutSeconds,
        ]);
    }

    /**
     * @inheritDoc
     */
    public function getAwait(int $presetId): ?array
    {
        $value = $this->cache->get(self::AWAIT_PREFIX . $presetId);

        return is_array($value) ? $value : null;
    }

    /**
     * @inheritDoc
     */
    public function clearAwait(int $presetId): void
    {
        $this->cache->forget(self::AWAIT_PREFIX . $presetId);
    }

    /**
     * @inheritDoc
     */
    public function expireAwait(int $presetId, string $token): void
    {
        $await = $this->getAwait($presetId);
        if ($await === null || ($await['token'] ?? null) !== $token) {
            return; // answered in time, or a newer await replaced this one
        }

        $this->clearAwait($presetId);

        $waited = time() - (int) ($await['since'] ?? time());
        $this->messageModel->create([
            'role'               => 'user',
            'content'            => sprintf(
                "handoff to %s: no reply after %d s — woke up without it. Its answer may still arrive later.",
                $await['target_name'] ?? ('preset #' . ($await['target_id'] ?? '?')),
                $waited
            ),
            'from_user_id'       => null,
            'preset_id'          => $presetId,
            'is_visible_to_user' => true,
            'metadata'           => ['source' => Message::SOURCE_AGENT, 'kind' => Message::KIND_INPUT],
        ]);

        $isActive = $this->chatStatusService->getPresetStatus($presetId);
        $this->agentJobServiceFactory->make()->start($presetId, !$isActive);

        $this->logger->warning('AgentMessageService: await timed out', [
            'caller' => $presetId,
            'target' => $await['target_id'] ?? null,
            'waited' => $waited,
        ]);
    }
}
