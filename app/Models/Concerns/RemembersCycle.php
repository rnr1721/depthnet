<?php

namespace App\Models\Concerns;

use App\Contracts\Agent\Status\AgentStatusServiceInterface;

/**
 * Writes down in which thinking cycle a record was made (cycle_id, a ULID).
 *
 * Messages and memories carry the same id, so a note can be traced back to the
 * conversation it came from. The id of a message would not do: clearing the whole
 * history restarts the counter, and an old link would point at a stranger.
 *
 * Done on the model, so no plugin can forget it. Outside a cycle — what people
 * write, imports, maintenance — it stays NULL: "unknown", not "no origin".
 */
trait RemembersCycle
{
    protected static function bootRemembersCycle(): void
    {
        static::creating(function (self $model): void {
            if ($model->cycle_id !== null) {
                return;
            }

            try {
                $cycle = app(AgentStatusServiceInterface::class)->currentCycle()['cycle_id'] ?? null;
            } catch (\Throwable) {
                return; // a missing link must never cost the record itself
            }

            if ($cycle !== null && $cycle !== '') {
                $model->cycle_id = $cycle;
            }
        });
    }
}
