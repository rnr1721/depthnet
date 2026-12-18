<?php

namespace App\Services\Agent\Providers\Support;

/**
 * A short, scoped time budget for model calls made inside a callback.
 *
 * Providers set their own long timeouts (minutes, plus retries) because a
 * thinking cycle may legitimately wait. A helper call — like RAG query
 * formulation — must not: if its model stalls, the whole cycle stalls with it.
 * Inside within(), RetriesTransientErrors caps the HTTP timeout to the budget
 * and skips retries, so a stalled provider fails fast and the caller's own
 * fallback takes over.
 *
 * Static on purpose: providers are resolved deep inside registries, and the
 * budget belongs to the call site, not to the provider. Always restored in
 * finally, so a queue worker never carries it into the next job.
 */
final class ModelCallLimit
{
    private static ?int $seconds = null;

    /**
     * @template T
     * @param  callable(): T $fn
     * @return T
     */
    public static function within(int $seconds, callable $fn): mixed
    {
        $previous      = self::$seconds;
        self::$seconds = max(1, $seconds);

        try {
            return $fn();
        } finally {
            self::$seconds = $previous;
        }
    }

    /** Current budget in seconds, or null when calls run unrestricted. */
    public static function current(): ?int
    {
        return self::$seconds;
    }
}
