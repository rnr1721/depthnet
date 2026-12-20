<?php

namespace App\Services\Agent\Capabilities\Draw\Drivers;

/**
 * An expected failure inside a draw driver, with an agent-facing message.
 * Drivers turn it into DrawResult::fail(); it never leaves a driver.
 *
 * @internal
 */
final class DrawFailure extends \RuntimeException
{
}
