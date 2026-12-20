<?php

namespace App\Services\Agent\Capabilities\Draw;

use App\Services\Agent\Capabilities\AbstractCapabilityRegistry;

class DrawRegistry extends AbstractCapabilityRegistry
{
    public const CAPABILITY = 'draw';

    public function getCapability(): string
    {
        return self::CAPABILITY;
    }

    public function getLabel(): string
    {
        return 'Draw';
    }

    public function getDescription(): string
    {
        return 'Lets the agent make pictures with an image generation model and see the result '
            . '(the draw tool). Drawing with code (SVG) works without this.';
    }
}
