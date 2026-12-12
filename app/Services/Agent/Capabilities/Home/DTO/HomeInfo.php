<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

/**
 * Who answered a ping.
 */
final class HomeInfo
{
    /**
     * @param string[] $components loaded integrations ('recorder', 'history', ...)
     */
    public function __construct(
        public readonly string $version,
        public readonly ?string $locationName,
        public readonly array $components = [],
    ) {
    }

    public function has(string $component): bool
    {
        return in_array($component, $this->components, true);
    }
}
