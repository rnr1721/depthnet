<?php

namespace App\Services\Agent\Capabilities\Home\Camera;

/**
 * A pause. Injected so that "move for 0.5s, then stop" and "wait until the
 * picture stops changing" can be tested without real time passing.
 */
interface SleeperInterface
{
    public function sleep(float $seconds): void;
}
