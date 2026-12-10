<?php

namespace App\Contracts\Agent\Capabilities;

/**
 * Marker + settings for the "native" vision mode.
 *
 * A native provider does not turn images into text on the way IN. Images travel
 * into the preset's own conversation as content blocks and the chat model looks
 * at them itself. describeResult() still works — it asks the preset's own model —
 * so every text-only consumer (documents/RAG, browser, messenger, aged images,
 * the capability Test button) keeps functioning unchanged.
 *
 * Callers that CAN pass an image through (chat upload) check
 * VisionServiceInterface::isNative(); everyone else just calls describeResult().
 */
interface NativeVisionProviderInterface extends VisionProviderInterface
{
    /** Aged-image modes: what replaces an image that left the visible range. */
    public const AGED_PLACEHOLDER = 'placeholder';
    public const AGED_DESCRIBE    = 'describe';

    /**
     * How many of the most recent user turns that carry images keep them as
     * real image blocks. Older ones are replaced (see agedImagesMode()).
     */
    public function visibleTurns(): int;

    /**
     * AGED_PLACEHOLDER — "[cat.jpg — shown earlier, no longer attached]", no extra calls.
     * AGED_DESCRIBE    — a description from the preset's own model, generated
     *                    once and cached on the message.
     */
    public function agedImagesMode(): string;
}
