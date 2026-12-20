<?php

namespace App\Services\Agent\Browser\DTO;

/**
 * Typed snapshot of a page's state, as perceived by the agent.
 *
 * Built from the browser-service JSON payload. Keeps the structured shape
 * (typed element collections, scroll geometry) so the plugin can render it
 * however it likes without poking at loose array keys.
 */
final class BrowserSnapshot
{
    /**
     * @param BrowserElement[] $links
     * @param BrowserElement[] $inputs
     * @param BrowserElement[] $buttons
     */
    public function __construct(
        public readonly string $title,
        public readonly string $url,
        public readonly string $text,
        public readonly bool $textTruncated,
        public readonly bool $modalOpen,
        public readonly array $links,
        public readonly array $inputs,
        public readonly array $buttons,
        public readonly int $scrollY,
        public readonly int $scrollHeight,
        public readonly int $viewportHeight,
        public readonly ?int $status = null,        // HTTP status of the page, when known
        public readonly int $textStart = 0,         // position of the shown text in the page text
        public readonly int $textEnd = 0,
        public readonly int $textTotal = 0,
        public readonly bool $textPastEnd = false,  // a read went past the last part
        public readonly bool $textOnly = false,     // read: text without element lists
        public readonly int $inputsTotal = 0,       // elements on the page; the lists hold the nearest ones
        public readonly int $buttonsTotal = 0,
        public readonly int $linksTotal = 0,
        public readonly int $tabCount = 1,          // open tabs of the session
        public readonly int $tabActive = 1,         // which of them this page is
        public readonly array $images = [],         // numbered pictures (look N)
        public readonly int $imagesTotal = 0,
    ) {
    }

    /**
     * Construct from the raw browser-service payload.
     *
     * @param array $data Decoded JSON from POST /action
     */
    public static function fromPayload(array $data): self
    {
        return new self(
            title:          (string) ($data['title'] ?? '[no title]'),
            url:            (string) ($data['url'] ?? '[unknown url]'),
            text:           (string) ($data['text'] ?? ''),
            textTruncated:  (bool) ($data['textTruncated'] ?? false),
            modalOpen:      (bool) ($data['modalOpen'] ?? false),
            links:          array_map([BrowserElement::class, 'link'], $data['links'] ?? []),
            inputs:         array_map([BrowserElement::class, 'input'], $data['inputs'] ?? []),
            buttons:        array_map([BrowserElement::class, 'button'], $data['buttons'] ?? []),
            scrollY:        (int) ($data['scrollY'] ?? 0),
            scrollHeight:   (int) ($data['scrollHeight'] ?? 0),
            viewportHeight: (int) ($data['viewportHeight'] ?? 0),
            status:         isset($data['status']) ? (int) $data['status'] : null,
            textStart:      (int) ($data['textStart'] ?? 0),
            textEnd:        (int) ($data['textEnd'] ?? 0),
            textTotal:      (int) ($data['textTotal'] ?? 0),
            textPastEnd:    (bool) ($data['textPastEnd'] ?? false),
            textOnly:       (bool) ($data['textOnly'] ?? false),
            inputsTotal:    (int) ($data['inputsTotal'] ?? count($data['inputs'] ?? [])),
            buttonsTotal:   (int) ($data['buttonsTotal'] ?? count($data['buttons'] ?? [])),
            linksTotal:     (int) ($data['linksTotal'] ?? count($data['links'] ?? [])),
            tabCount:       max(1, (int) ($data['tabCount'] ?? 1)),
            tabActive:      max(1, (int) ($data['tabActive'] ?? 1)),
            images:         array_map([BrowserElement::class, 'image'], $data['images'] ?? []),
            imagesTotal:    (int) ($data['imagesTotal'] ?? count($data['images'] ?? [])),
        );
    }

    /**
     * Which part of the page text is shown, counted in parts of $partSize.
     *
     * @return array{0: int, 1: int} [part, of]
     */
    public function textPart(int $partSize): array
    {
        $size = max(1, $partSize);
        $of = max(1, (int) ceil($this->textTotal / $size));

        // By where the shown text ends: a window that starts mid-part (after
        // a scroll or a continued read) is counted as the part it reaches.
        $part = (int) ceil(max(1, $this->textEnd) / $size);

        return [max(1, min($of, $part)), $of];
    }

    /**
     * True when the page extends meaningfully below the current viewport.
     */
    public function hasMoreBelow(): bool
    {
        return $this->scrollHeight > ($this->scrollY + $this->viewportHeight + 10);
    }

    /**
     * Scroll progress as a 0-100 percentage of the page consumed so far.
     */
    public function scrollPercent(): int
    {
        if ($this->scrollHeight <= 0) {
            return 100;
        }
        $bottom = $this->scrollY + $this->viewportHeight;
        return (int) round(min(1.0, $bottom / $this->scrollHeight) * 100);
    }

    /**
     * Whether the page is tall enough for scroll position to be worth showing.
     */
    public function isScrollable(): bool
    {
        return $this->scrollHeight > ($this->viewportHeight + 50);
    }
}
