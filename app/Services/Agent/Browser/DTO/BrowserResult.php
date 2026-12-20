<?php

namespace App\Services\Agent\Browser\DTO;

/**
 * Result of a single browser operation.
 *
 * Follows the same ok/fail shape as VisionResult so the codebase has one
 * consistent result idiom. A result may carry:
 *   - a snapshot   (open / snapshot / click / press / back / scroll / type+submit)
 *   - an action confirmation line ("Clicked: 3", "Typed ... (submitted)")
 *   - an error     (fail branch)
 *
 * The plugin decides how to render these into agent-facing text.
 */
final class BrowserResult
{
    /**
     * @param array<int, array{host: string, reason: string}> $blocked
     *        hosts the network guard or the domain policy refused during the action
     * @param array{mime: string, base64?: string, bytes: int, tooLarge?: bool}|null $image
     *        the body of a directly opened image, as the browser received it
     */
    private function __construct(
        public readonly bool $ok,
        public readonly ?BrowserSnapshot $snapshot = null,
        public readonly ?string $confirmation = null,
        public readonly ?string $error = null,
        public readonly array $blocked = [],
        public readonly ?array $image = null,
        public readonly array $notes = [],
        public readonly ?array $shot = null,
        public readonly array $downloads = [],
    ) {
    }

    /**
     * Same result with guard/policy blocks, an opened image and notices
     * about the session (restored, new tab) attached.
     *
     * @param string[] $notes
     */
    /**
     * @param array<int, array{id?: string, name?: string, size?: int, error?: string}> $downloads
     *        files the action downloaded (waiting in the browser-service to be fetched)
     */
    public function withExtras(array $blocked, ?array $image, array $notes = [], ?array $shot = null, array $downloads = []): self
    {
        return new self($this->ok, $this->snapshot, $this->confirmation, $this->error, $blocked, $image, $notes, $shot, $downloads);
    }

    /**
     * Raw bytes of a screenshot / looked-at element, or null.
     */
    public function shotBytes(): ?string
    {
        if (empty($this->shot['base64'])) {
            return null;
        }
        $bytes = base64_decode($this->shot['base64'], true);

        return $bytes === false || $bytes === '' ? null : $bytes;
    }

    /**
     * Raw bytes of a directly opened image, or null.
     */
    public function imageBytes(): ?string
    {
        if (empty($this->image['base64'])) {
            return null;
        }
        $bytes = base64_decode($this->image['base64'], true);

        return $bytes === false || $bytes === '' ? null : $bytes;
    }

    /**
     * Success carrying a page snapshot, optionally preceded by an action
     * confirmation line (e.g. the click that produced this page).
     */
    public static function withSnapshot(BrowserSnapshot $snapshot, ?string $confirmation = null): self
    {
        return new self(ok: true, snapshot: $snapshot, confirmation: $confirmation);
    }

    /**
     * Success carrying only a confirmation line (no snapshot) —
     * e.g. type without submit, session close, ping.
     */
    public static function confirmed(string $confirmation): self
    {
        return new self(ok: true, confirmation: $confirmation);
    }

    /**
     * Failure. $error is a human-readable reason surfaced to the agent.
     */
    public static function fail(string $error): self
    {
        return new self(ok: false, error: $error);
    }

    public function hasSnapshot(): bool
    {
        return $this->snapshot !== null;
    }
}
