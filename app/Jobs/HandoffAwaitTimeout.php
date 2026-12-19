<?php

namespace App\Jobs;

use App\Contracts\Agent\AgentMessageServiceInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Wakes a preset that awaited a handoff reply which never came.
 * A stale token (answered in time, or a newer await) makes it a no-op.
 */
class HandoffAwaitTimeout implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(
        public int $presetId,
        public string $token,
    ) {
    }

    public function handle(AgentMessageServiceInterface $messages): void
    {
        $messages->expireAwait($this->presetId, $this->token);
    }
}
