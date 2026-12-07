<?php

namespace App\Services\Agent\Capabilities\Messenger\Inbound;

use App\Services\Agent\Capabilities\Messenger\DTO\MediaInfo;
use App\Services\Agent\Capabilities\Vision\ImageTrace;

/**
 * What the agent gets instead of a raw media file: a transcript, an image
 * description, or a plain explanation of why there is neither.
 */
final class MediaInterpretation
{
    public const KIND_TRANSCRIPT   = 'transcript';
    public const KIND_DESCRIPTION  = 'description';
    public const KIND_UNAVAILABLE  = 'unavailable';

    /**
     * Native vision: the image itself was kept for the model to see.
     * $imageRef holds the VisionImageStore reference; $text is a short note
     * (the question, if any). The caller decides how the image reaches the
     * model: on the inbound user message, or via plugin execution meta.
     */
    public const KIND_ATTACHED     = 'attached';

    public function __construct(
        public readonly string $kind,
        public readonly string $text,
        public readonly ?MediaInfo $media = null,
        public readonly ?array $imageRef = null,
    ) {
    }

    public function isAttachedImage(): bool
    {
        return $this->kind === self::KIND_ATTACHED && $this->imageRef !== null;
    }

    public function succeeded(): bool
    {
        return $this->kind !== self::KIND_UNAVAILABLE;
    }

    /** "transcript: …" / "image description: …" / "(could not transcribe: …)" */
    public function render(): string
    {
        return match ($this->kind) {
            self::KIND_TRANSCRIPT  => 'transcript: ' . $this->text,
            self::KIND_DESCRIPTION => 'image description: ' . $this->text,
            self::KIND_ATTACHED    => ImageTrace::marker($this->imageRef ?? [])
                . ($this->text !== '' ? "\n" . $this->text : ''),
            default                => '(' . $this->text . ')',
        };
    }
}
