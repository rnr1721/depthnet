<?php

namespace App\Contracts\Agent\Browser;

use App\Services\Agent\Browser\DTO\BrowserResult;

/**
 * Transport layer to the Playwright browser-service.
 *
 * Knows nothing about presets, plugins, or domain policy. It speaks HTTP to
 * the node service, maps responses into BrowserResult DTOs, and turns
 * transport failures into fail() results rather than throwing. The session is
 * identified by an opaque string the caller chooses (the plugin uses
 * "preset_<id>"), so sessions persist across thinking cycles.
 */
interface BrowserServiceInterface
{
    /**
     * Navigate to a URL. Returns a snapshot of the loaded page.
     */
    public function open(string $sessionId, string $url): BrowserResult;

    /**
     * Snapshot the current page without navigating.
     */
    public function snapshot(string $sessionId): BrowserResult;

    /**
     * Search like a person: open the engine (or $home, a custom page with a
     * search box), type the query, press Enter.
     */
    public function search(string $sessionId, string $query, string $engine = 'google', ?string $home = null): BrowserResult;

    /**
     * Click an element by numbered handle, CSS selector, or visible text.
     * Returns a snapshot of the resulting page state.
     */
    public function click(string $sessionId, string $target): BrowserResult;

    /**
     * Type text into a field (by handle/selector/text). When $submit is true,
     * presses Enter afterwards and returns a snapshot; otherwise returns a
     * plain confirmation.
     */
    public function type(string $sessionId, string $target, string $text, bool $submit = false): BrowserResult;

    /**
     * Press a keyboard key (Enter, Tab, Escape, ...). Returns a snapshot.
     */
    public function press(string $sessionId, string $key): BrowserResult;

    /**
     * Scroll the page by a pixel amount. Returns a snapshot.
     */
    public function scroll(string $sessionId, int $pixels): BrowserResult;

    /**
     * Go back in history. Returns a snapshot.
     */
    public function back(string $sessionId): BrowserResult;

    /**
     * Close and free the session's browser.
     */
    public function close(string $sessionId): BrowserResult;

    /**
     * Page text without element lists: part N, or (null) the text right
     * after what was shown last.
     */
    public function read(string $sessionId, ?int $part = null): BrowserResult;

    /**
     * Find text like Ctrl+F: scroll the nth match into view.
     */
    public function find(string $sessionId, string $query, int $nth = 1): BrowserResult;

    /**
     * Choose a <select> option by visible text (several: "a; b").
     */
    public function select(string $sessionId, string $target, string $option): BrowserResult;

    /**
     * Tick (true) or untick (false) a checkbox, switch or radio.
     */
    public function check(string $sessionId, string $target, bool $checked = true): BrowserResult;

    /**
     * Screenshot of what is on screen ($full: the whole page, cut at a
     * maximum height), with the snapshot's numbers drawn on; the snapshot
     * comes with it.
     */
    public function screenshot(string $sessionId, bool $full = false): BrowserResult;

    /**
     * Picture of one element: an image's original file, or a screenshot of
     * the element.
     */
    public function look(string $sessionId, string $target): BrowserResult;

    /** The page's current HTML, part N. */
    public function source(string $sessionId, int $part = 1): BrowserResult;

    /** outerHTML of one element. */
    public function html(string $sessionId, string $target): BrowserResult;

    /** Console messages and uncaught errors of the active tab. */
    public function console(string $sessionId, bool $errorsOnly = false): BrowserResult;

    /** Requests of the active tab; filter = URL substring, "failed", "xhr" or "doc". */
    public function network(string $sessionId, string $filter = ''): BrowserResult;

    /** Run JavaScript in the page (only when the preset allows it). */
    public function evaluate(string $sessionId, string $code): BrowserResult;

    /** Download a link/image by number, or a URL. */
    public function download(string $sessionId, string $targetOrUrl): BrowserResult;

    /**
     * Put files into a file field / the file dialog an element opens.
     *
     * @param array<int, array{name: string, mime: string, bytes: string}> $files
     */
    public function upload(string $sessionId, string $target, array $files): BrowserResult;

    /** Fetch a finished download into $localFile (removes it from the service). */
    public function fetchDownload(string $sessionId, string $id, string $localFile): bool;

    /**
     * List the session's open tabs.
     */
    public function tabs(string $sessionId): BrowserResult;

    /**
     * Switch to tab N, or close it ($close; null index = the active tab).
     */
    public function tab(string $sessionId, ?int $index, bool $close = false): BrowserResult;

    /**
     * Liveness check against the service.
     */
    public function ping(): bool;
}
