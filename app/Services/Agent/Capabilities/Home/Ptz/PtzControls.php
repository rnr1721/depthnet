<?php

namespace App\Services\Agent\Capabilities\Home\Ptz;

/**
 * The entities that move one camera. Any of them may not exist in the hub;
 * HomeService checks against the current states.
 */
final class PtzControls
{
    /**
     * @param array<string, string> $directions left|right|up|down → button entity
     */
    public function __construct(
        public readonly array $directions,
        public readonly string $stop,
        public readonly ?string $home,
        public readonly ?string $presetSelect,
        public readonly ?string $pan,
        public readonly ?string $tilt,
    ) {
    }
}
