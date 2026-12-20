<?php

namespace App\Contracts\Agent\Capabilities;

use App\Services\Agent\Capabilities\Draw\DTO\DrawRequest;
use App\Services\Agent\Capabilities\Draw\DTO\DrawResult;

/**
 * Contract for draw capability providers: an image generation model behind
 * an API. One prompt in, one picture out.
 *
 * Implementations MUST NOT throw for ordinary API failures (bad key, model
 * refused, timeout) — they return DrawResult::fail() with a concise,
 * human-facing reason. DrawService catches anything else.
 *
 * Drawing with code (SVG) is not a provider: it needs no model and no
 * account, so the draw tool does it itself through SvgRasterizerInterface.
 */
interface DrawProviderInterface extends CapabilityProviderInterface
{
    public const CAPABILITY = 'draw';

    public function draw(DrawRequest $request): DrawResult;
}
