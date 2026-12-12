<?php

namespace App\Services\Agent\Capabilities\Vision;

/**
 * The text an image leaves behind.
 *
 * A natively seen image is two things in a message: the picture (metadata
 * reference) and a marker in the text ("```photo\n[cat.jpg]\n```"). While the
 * image is visible, the model gets both. Once it ages out — or when something
 * text-only reads the message (compaction) — the marker is replaced by a trace:
 * the name, a note, and the cached description if there is one.
 *
 * One place builds both forms, so the attachment service, the context
 * preparer and the compressor can never drift apart.
 */
final class ImageTrace
{
    public const NOTE_SEEN_EARLIER = 'shown earlier, no longer attached';
    public const NOTE_UNAVAILABLE  = 'image no longer available';

    /** The marker written into the message text when the image is attached. */
    public static function marker(array $ref): string
    {
        return "```photo\n[" . self::name($ref) . "]\n```";
    }

    /** The trace that replaces the marker once the image itself is not sent. */
    public static function trace(array $ref, string $note = self::NOTE_SEEN_EARLIER): string
    {
        $description = trim((string) ($ref['description'] ?? ''));

        return "```photo\n[" . self::name($ref) . " — {$note}]"
            . ($description !== '' ? "\n{$description}" : '')
            . "\n```";
    }

    /**
     * Replace each image's marker in $content with its trace. A marker that is
     * not found (e.g. inside a pool JSON payload, where newlines are escaped)
     * gets the trace appended instead, so nothing is ever silently lost.
     *
     * @param array<int, array> $refs
     */
    public static function withTraces(string $content, array $refs, string $note = self::NOTE_SEEN_EARLIER): string
    {
        foreach ($refs as $ref) {
            if (!is_array($ref)) {
                continue;
            }

            $marker = self::marker($ref);
            $trace  = self::trace($ref, $note);
            $pos    = strpos($content, $marker);

            $content = $pos !== false
                ? substr_replace($content, $trace, $pos, strlen($marker))
                : rtrim($content) . "\n\n" . $trace;
        }

        return $content;
    }

    private static function name(array $ref): string
    {
        $name = trim((string) ($ref['name'] ?? ''));

        return $name !== '' ? $name : 'image';
    }
}
