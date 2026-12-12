<?php

namespace App\Contracts\Agent\Wake;

/**
 * Wake a preset for something that just arrived.
 *
 *   loop running        → nothing to do, the next cycle sees it
 *   idle                → start a single-mode cycle
 *   mid-cycle (locked)  → remember the wake; retryPending() starts it later
 *
 * Without the last case, something arriving while the agent thinks would sit
 * until something else woke it.
 */
interface PresetWakerInterface
{
    /** @return bool whether a cycle was started now */
    public function wake(int $presetId): bool;

    /** Start a wake that failed because the agent was busy. */
    public function retryPending(int $presetId): bool;
}
