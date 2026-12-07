<?php

namespace App\Services\Agent\Providers\Traits;

use App\Services\Agent\Capabilities\Vision\Drivers\NativeVisionProvider;

/**
 * Renders a user turn with native-vision images as a provider content array.
 *
 * Images arrive in the context entry's runtime metadata (NativeVisionProvider::
 * RESOLVED_KEY), put there by NativeImageContextPreparer for the visible turns,
 * or by NativeVisionProvider::describeResult() for a single describe call:
 *
 *   'metadata' => ['images_resolved' => [['base64' => '...', 'mime' => 'image/jpeg'], ...]]
 *
 * No images → the plain string, exactly as before. Engines therefore behave
 * identically for every preset that doesn't use native vision.
 *
 * Images go BEFORE the text: Anthropic recommends it, OpenAI-compatible APIs
 * accept either order.
 */
trait RendersImageContent
{
    protected const IMAGE_FORMAT_OPENAI    = 'openai';
    protected const IMAGE_FORMAT_ANTHROPIC = 'anthropic';

    /**
     * @return string|array  plain text, or a content-part array when images are present
     */
    protected function userContent(string $text, array $metadata, string $format): string|array
    {
        $images = $this->resolvedImages($metadata);
        if (empty($images)) {
            return $text;
        }

        $parts = [];

        foreach ($images as $img) {
            $parts[] = $format === self::IMAGE_FORMAT_ANTHROPIC
                ? [
                    'type'   => 'image',
                    'source' => [
                        'type'       => 'base64',
                        'media_type' => $img['mime'],
                        'data'       => $img['base64'],
                    ],
                ]
                : [
                    'type'      => 'image_url',
                    'image_url' => ['url' => "data:{$img['mime']};base64,{$img['base64']}"],
                ];
        }

        if (trim($text) !== '') {
            $parts[] = ['type' => 'text', 'text' => $text];
        }

        return $parts;
    }

    /**
     * Whether this context entry carries images — so a turn with an image but
     * no text is not skipped as "empty".
     */
    protected function hasImageContent(array $metadata): bool
    {
        return !empty($this->resolvedImages($metadata));
    }

    /**
     * Well-formed image blocks only; anything malformed is dropped rather than
     * sent to the provider as a broken part.
     *
     * @return array<int, array{base64: string, mime: string}>
     */
    private function resolvedImages(array $metadata): array
    {
        $raw = $metadata[NativeVisionProvider::RESOLVED_KEY] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $images = [];
        foreach ($raw as $img) {
            if (is_array($img)
                && is_string($img['base64'] ?? null) && $img['base64'] !== ''
                && is_string($img['mime'] ?? null) && str_starts_with($img['mime'], 'image/')) {
                $images[] = ['base64' => $img['base64'], 'mime' => $img['mime']];
            }
        }

        return $images;
    }
}
