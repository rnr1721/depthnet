<?php

namespace App\Services\Agent\Plugins;

use App\Contracts\Agent\Browser\BrowserServiceInterface;
use App\Contracts\Agent\CommandPluginInterface;
use App\Services\Agent\Browser\BrowserFileBridge;
use App\Services\Agent\Browser\BrowserServiceFactory;
use App\Services\Agent\Browser\DomainList;
use App\Services\Agent\Browser\DTO\BrowserResult;
use App\Services\Agent\Browser\DTO\BrowserSnapshot;
use App\Services\Agent\Plugins\DTO\PluginExecutionContext;
use App\Services\Agent\Plugins\Traits\PluginConfigTrait;
use App\Services\Agent\Plugins\Traits\PluginExecutionMetaTrait;
use App\Services\Agent\Plugins\Traits\PluginMethodTrait;
use App\Contracts\Agent\Capabilities\VisionServiceInterface;
use App\Services\Agent\Capabilities\Vision\DTO\ImageData;
use App\Services\Agent\Capabilities\Vision\NativeImageIntake;
use Psr\Log\LoggerInterface;

/**
 * PlaywrightBrowserPlugin
 *
 * Thin command-layer over the browser-service. Responsibilities kept here:
 *   - plugin identity, config fields, instructions, tool schema
 *   - domain allow/block policy (a per-preset config concern)
 *   - rendering a BrowserSnapshot into agent-facing text
 *
 * All browser mechanics live in BrowserService. The plugin stays stateless;
 * a per-preset service is built on demand from the execution context.
 */
class PlaywrightBrowserPlugin implements CommandPluginInterface
{
    use PluginExecutionMetaTrait;
    use PluginMethodTrait;
    use PluginConfigTrait;

    /** Engines the service knows how to search on (it holds their pages and search boxes). */
    private const SEARCH_ENGINES = [
        'google'     => ['label' => 'Google'],
        'bing'       => ['label' => 'Bing'],
        'duckduckgo' => ['label' => 'DuckDuckGo'],
        'brave'      => ['label' => 'Brave'],
        'custom'     => ['label' => 'Custom search page (below)'],
    ];

    /** Upload limit for one call (all files together). */
    private const UPLOAD_MAX_BYTES = 25 * 1024 * 1024;

    private const DOWNLOAD_TARGETS = [
        'sandbox'   => 'Sandbox (~/downloads) — falls back to documents without a sandbox',
        'documents' => 'Documents (indexed for RAG)',
    ];

    private const VISION_MODES = [
        'off'       => 'Off',
        'on_demand' => 'On demand — screenshot and look commands',
        'auto'      => 'Auto — a screenshot after every page change',
    ];

    /** What a describe-mode vision model is told about a browser screenshot. */
    private const SHOT_QUERY = 'This is a screenshot of a web page seen by an AI agent. Pink outlines with '
        . 'numbered pink labels mark the elements the agent can act on; the numbers match its element list. '
        . 'Describe the layout and what is visible — headings, main content, dialogs, errors, images — and name '
        . 'the numbers of the important controls. Be concise.';

    public function __construct(
        protected LoggerInterface $logger,
        protected BrowserServiceFactory $serviceFactory,
        protected VisionServiceInterface $vision,
        protected NativeImageIntake $nativeImages,
        protected BrowserFileBridge $files,
    ) {
    }

    // ── CommandPluginInterface identity ──────────────────────────────────────

    public function getName(): string
    {
        return 'browser';
    }

    public function getDescription(array $config = []): string
    {
        return 'Persistent web browser with session memory. Open pages, click, type, read structured snapshots. Session survives between thinking cycles.';
    }

    public function getInstructions(array $config = []): array
    {
        $engine = $this->engineLabel($config);

        $instructions = [
            'The browser returns a numbered snapshot. Each input, button, link and image has a number in [brackets].',
            'Act on elements BY THEIR NUMBER — this is the reliable way. Example: [browser click]3[/browser] clicks element [3].',
            'You may also use a CSS selector or text= if you must, but numbers are preferred and survive page changes.',
            '',
            'Open page:          [browser open]https://example.com[/browser]',
            'Search the web:     [browser search]best php frameworks 2026[/browser]   (' . $engine . ', typed in like a person; '
                . 'open with words instead of an address does the same)',
        ];

        return array_merge($instructions, [
            'Page snapshot:      [browser snapshot][/browser]',
            'Click element:      [browser click]3[/browser]   (number from the snapshot)',
            'Type into field:    [browser type]2 | your text here[/browser]   (number | text)',
            'Type and submit:    [browser type]2 | your text | submit[/browser]   (adds Enter)',
            'Choose in dropdown: [browser select]4 | Ukraine[/browser]   (option text)',
            'Tick / untick:      [browser check]5[/browser]   [browser uncheck]5[/browser]',
            'Press key:          [browser press]Enter[/browser]',
            'Scroll down:        [browser scroll]500[/browser]   (snapshot text then starts at what is on screen)',
            'Read text further:  [browser read][/browser]   (next part of the page text, no element lists)   [browser read]3[/browser]   (part 3)',
            'Find on page:       [browser find]delivery terms[/browser]   (like Ctrl+F; "text | 2" for the 2nd match)',
            'Go back:            [browser back][/browser]',
            ...$this->visionInstructions($config),
            'Download:           [browser download]5[/browser]   (link/image 5, or a URL; clicks on download links save too)',
            '                    [browser download]5 | documents[/browser]   [browser download]5 | sandbox:reports/q4.pdf[/browser]',
            'Upload into field:  [browser upload]3 | ~/files/cv.pdf[/browser]   (sandbox path, or doc:12 for a document)',
            ...$this->devtoolsInstructions($config),
            'Tabs:               [browser tabs][/browser]   (list)   [browser tab]1[/browser]   (switch)   [browser tab]close 2[/browser]',
            'Close session:      [browser close][/browser]   (also logs out of every site)',
            '',
            'The session (tabs, logins) persists between cycles and survives browser restarts.',
            'Tip: to log in, type into the email field, then the password field, then add | submit to the last one (or press Enter).',
        ]);
    }

    public function getToolSchema(array $config = []): array
    {
        $engine = $this->engineLabel($config);

        $methods = ['open', 'search', 'snapshot', 'click', 'type', 'select', 'check', 'uncheck', 'press', 'scroll', 'read', 'find', 'back', 'tabs', 'tab', 'close'];
        if ($this->visionMode($config) !== 'off') {
            array_splice($methods, 2, 0, ['screenshot', 'look']);
        }
        array_push($methods, 'download', 'upload');
        if ($this->devtoolsOn($config)) {
            array_push($methods, 'source', 'html', 'console', 'network');
        }
        if ($this->evalOn($config)) {
            $methods[] = 'eval';
        }
        $contentParts = [
            'Argument depends on method.',
            'open: URL, e.g. "https://example.com" (a bare domain like "example.com" gets https://; words that are not an address are searched).',
            'search: what to search for — opens ' . $engine . ', types it into the search box and returns the results page.',
        ];
        $contentParts = array_merge($contentParts, [
            'snapshot: leave empty — returns the numbered page structure.',
            'click: element NUMBER from the snapshot (preferred), e.g. "3". CSS selector or "text=..." also accepted.',
            'type: "NUMBER | text" or "NUMBER | text | submit" to press Enter after. NUMBER is the input number from the snapshot.',
            'select: "NUMBER | option text" for a dropdown; several options "NUMBER | a; b".',
            'check/uncheck: checkbox, switch or radio NUMBER.',
            'press: key name, e.g. "Enter" or "Tab".',
            'scroll: pixels to scroll, e.g. "500"; negative scrolls up. The snapshot text then starts at what is on screen.',
            'read: empty = the page text right after what was shown; a number = that part. Text only, no element lists.',
            'find: text to find on the page (like Ctrl+F); "text | 2" scrolls to the 2nd match.',
            ...($this->visionMode($config) !== 'off' ? [
                'screenshot: empty = what is on screen, "full" = the whole page; element numbers are drawn on the picture.',
                'look: element or image NUMBER — shows you that picture (an image in its original size) or element.',
            ] : []),
            'download: link or image NUMBER, or a URL; optionally "| documents" or "| sandbox:path/in/home". Downloads also happen when a click starts one.',
            'upload: "NUMBER | ~/path/in/sandbox" or "NUMBER | doc:ID" — the file field (or the button that opens a file dialog); several files with ";".',
            ...($this->devtoolsOn($config) ? [
                'source: page HTML as the browser has it now; a number = that part. html: outerHTML of element NUMBER.',
                'console: console messages and JS errors ("errors" for errors only). network: recent requests ("failed", "xhr", "doc" or a URL part).',
            ] : []),
            ...($this->evalOn($config) ? [
                'eval: JavaScript run in the page; an expression returns its value, statements may use return; await works.',
            ] : []),
            'tabs: leave empty — lists open tabs. tab: "2" switches to tab 2, "close" closes the active tab, "close 2" closes tab 2.',
            'back: leave empty. close: leave empty — ends the session and logs out of every site.',
        ]);

        return [
            'name'        => 'browser',
            'description' => 'Persistent Playwright browser with session memory. '
                . 'Sessions survive across thinking cycles. Each preset gets its own session. '
                . 'The page is returned as a numbered snapshot — act on elements by their number. '
                . 'Opening a direct image URL shows you the image.'
                . ($this->visionMode($config) === 'auto' ? ' Each page change comes with a screenshot.' : '')
                . ' search types a query into ' . $engine . ' like a person, which avoids most captchas.',
            'parameters'  => [
                'type'       => 'object',
                'properties' => [
                    'method' => [
                        'type'        => 'string',
                        'description' => 'Browser operation to perform',
                        'enum'        => $methods,
                    ],
                    'content' => [
                        'type'        => 'string',
                        'description' => implode(' ', $contentParts),
                    ],
                ],
                'required'   => ['method'],
            ],
        ];
    }

    public function getCustomSuccessMessage(): ?string
    {
        return null;
    }

    public function getCustomErrorMessage(): ?string
    {
        return null;
    }

    public function getMergeSeparator(): ?string
    {
        return null;
    }

    public function canBeMerged(): bool
    {
        return false;
    }

    public function getSelfClosingTags(): array
    {
        return ['snapshot', 'back', 'close', 'read', 'tabs', 'screenshot'];
    }

    /**
     * Each snapshot already contains the full current page state, so when the
     * agent fires several browser commands in one cycle, only the last result
     * body needs to be shown. Headers still appear so the model sees each ran.
     */
    public function collapseOutput(): bool
    {
        return true;
    }

    // ── Config ───────────────────────────────────────────────────────────────

    public function getConfigFields(): array
    {
        return [
            'enabled' => [
                'type'        => 'checkbox',
                'label'       => 'Enable Browser Plugin',
                'description' => 'Requires browser-service container (Docker profile: browser)',
                'required'    => false,
            ],
            'service_url' => [
                'type'        => 'text',
                'label'       => 'Browser Service URL',
                'description' => 'URL of the Playwright browser-service',
                'value'       => 'http://browser-service:3001',
                'required'    => false,
            ],
            'request_timeout' => [
                'type'        => 'number',
                'label'       => 'Request Timeout (seconds)',
                'description' => 'HTTP timeout for browser actions',
                'min'         => 10,
                'max'         => 120,
                'value'       => 60,
                'required'    => false,
            ],
            'allowed_domains' => [
                'type'        => 'textarea',
                'label'       => 'Allowed Domains',
                'description' => 'Comma-separated whitelist; a domain also covers its subdomains. '
                    . 'Applies to every navigation (links, redirects, popups). Empty = all allowed. '
                    . 'Internal/private networks are always closed — see BROWSER_PRIVATE_ALLOWLIST.',
                'placeholder' => 'example.com, google.com',
                'required'    => false,
            ],
            'blocked_domains' => [
                'type'        => 'textarea',
                'label'       => 'Blocked Domains',
                'description' => 'Comma-separated blacklist; a domain also covers its subdomains.',
                'placeholder' => 'malicious-site.com',
                'required'    => false,
            ],
            'text_limit' => [
                'type'        => 'number',
                'label'       => 'Snapshot text size (characters)',
                'description' => 'How much page text one snapshot or read shows. Larger costs more tokens per step; '
                    . 'smaller means more read steps on long pages.',
                'min'         => 500,
                'max'         => 50000,
                'value'       => 3000,
                'required'    => false,
            ],
            'links_limit' => [
                'type'        => 'number',
                'label'       => 'Links per snapshot',
                'description' => 'How many links get a number. Links in and just below the view come first.',
                'min'         => 5,
                'max'         => 300,
                'value'       => 30,
                'required'    => false,
            ],
            'vision_mode' => [
                'type'        => 'select',
                'label'       => 'Browser vision',
                'description' => 'Needs the vision capability of the preset. On demand: the agent takes screenshots '
                    . 'and looks at images when it wants to. Auto: every page change also sends a screenshot — '
                    . 'the agent sees each page, at the cost of an image per step.',
                'options'     => self::VISION_MODES,
                'value'       => 'on_demand',
                'required'    => false,
            ],
            'download_target' => [
                'type'        => 'select',
                'label'       => 'Downloads go to',
                'description' => 'Where downloaded files are saved. The agent can name another place per download.',
                'options'     => self::DOWNLOAD_TARGETS,
                'value'       => 'sandbox',
                'required'    => false,
            ],
            'devtools' => [
                'type'        => 'checkbox',
                'label'       => 'Developer tools',
                'description' => 'source, html, console and network — read-only views of the page agents reach for '
                    . 'when the snapshot is not enough.',
                'value'       => true,
                'required'    => false,
            ],
            'allow_eval' => [
                'type'        => 'checkbox',
                'label'       => 'Allow JavaScript eval',
                'description' => 'Lets the agent run JavaScript inside pages: powerful for scraping and debugging, '
                    . 'and it acts as the logged-in user (it can read what the page can and click anything). '
                    . 'The network guard still applies. Off by default.',
                'value'       => false,
                'required'    => false,
            ],
            'search_engine' => [
                'type'        => 'select',
                'label'       => 'Search Engine',
                'description' => 'Where search types its queries. The browser opens the engine, types into its '
                    . 'search box and presses Enter, like a person — opening "?q=" result URLs directly trips captchas.',
                'options'     => array_map(fn ($e) => $e['label'], self::SEARCH_ENGINES),
                'value'       => 'google',
                'required'    => false,
            ],
            'search_page' => [
                'type'        => 'text',
                'label'       => 'Custom search page',
                'description' => 'For "Custom": any page with a search box — a site\'s own search, a SearXNG '
                    . 'instance, an intranet search (internal hosts need BROWSER_PRIVATE_ALLOWLIST).',
                'placeholder' => 'https://searx.example.org/',
                'required'    => false,
            ],
            'locale' => [
                'type'        => 'text',
                'label'       => 'Browser language',
                'description' => 'Language the browser reports to sites (Accept-Language, navigator.languages), '
                    . 'e.g. uk-UA, ru-RU, en-US. Sites answer in it. Empty = the service default (BROWSER_LOCALE).',
                'placeholder' => 'uk-UA',
                'required'    => false,
            ],
            'timezone' => [
                'type'        => 'text',
                'label'       => 'Browser time zone',
                'description' => 'IANA time zone the browser reports, e.g. Europe/Kyiv. A time zone that doesn\'t '
                    . 'fit the IP is one more sign of a bot. Empty = the service default (BROWSER_TIMEZONE).',
                'placeholder' => 'Europe/Kyiv',
                'required'    => false,
            ],
        ];
    }

    public function getDefaultConfig(): array
    {
        return [
            'enabled'         => false,
            'service_url'     => env('BROWSER_SERVICE_URL', 'http://browser-service:3001'),
            'request_timeout' => 60,
            'text_limit'      => 3000,
            'links_limit'     => 30,
            'vision_mode'     => 'on_demand',
            'download_target' => 'sandbox',
            'devtools'        => true,
            'allow_eval'      => false,
            'allowed_domains' => '',
            'blocked_domains' => '',
            'search_engine'   => 'google',
            'search_page'     => '',
            'locale'          => '',
            'timezone'        => '',
        ];
    }

    public function validateConfig(array $config): array
    {
        $errors = [];

        if (!empty($config['service_url']) && !filter_var($config['service_url'], FILTER_VALIDATE_URL)) {
            $errors['service_url'] = 'Invalid URL format.';
        }

        if (($config['search_engine'] ?? '') === 'custom') {
            $page = trim((string) ($config['search_page'] ?? ''));
            if ($page === '' || !filter_var($page, FILTER_VALIDATE_URL)
                || !in_array(strtolower((string) parse_url($page, PHP_URL_SCHEME)), ['http', 'https'], true)) {
                $errors['search_page'] = 'A custom search engine needs the http(s) address of a page with a search box.';
            }
        }

        $locale = trim((string) ($config['locale'] ?? ''));
        if ($locale !== '' && !preg_match('/^[a-zA-Z]{2,3}(-[a-zA-Z0-9]{2,8})*$/', $locale)) {
            $errors['locale'] = 'Use a language tag like uk-UA, ru-RU or en-US.';
        }

        $tz = trim((string) ($config['timezone'] ?? ''));
        if ($tz !== '' && !in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
            $errors['timezone'] = 'Unknown time zone. Use an IANA name like Europe/Kyiv.';
        }

        return $errors;
    }

    public function registerShortcodes(PluginExecutionContext $context): void
    {
        // Nothing to prepare — the browser-service manages its own state.
    }

    // ── Command dispatch ─────────────────────────────────────────────────────

    /**
     * Default tag [browser]url[/browser] → treat as "open".
     */
    public function execute(string $content, PluginExecutionContext $context): string
    {
        if (!$context->enabled) {
            return 'Error: Browser plugin is disabled.';
        }

        $content = trim($content);

        if (empty($content)) {
            return $this->helpText($context);
        }

        $url = $this->normaliseUrl($content);
        if (filter_var($url, FILTER_VALIDATE_URL) || $this->looksLikeQuery($url)) {
            return $this->open($url, $context);
        }

        return 'Error: Use correct syntax to navigate. ' . $this->helpText($context);
    }

    // ── Sub-command handlers ─────────────────────────────────────────────────

    public function open(string $content, PluginExecutionContext $context): string
    {
        $url = $this->normaliseUrl($content);

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            // Like an address bar: words that are not an address are a search.
            if ($this->looksLikeQuery($url)) {
                return $this->search($url, $context);
            }
            return 'Error: Invalid URL — ' . $url;
        }

        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            return 'Error: only http:// and https:// pages can be opened.';
        }

        if (!$this->isDomainAllowed($context, $url)) {
            return 'Error: Domain not allowed by security policy.';
        }

        $result = $this->service($context)->open($this->sessionId($context), $url);
        $rendered = $this->out($context, $result);

        // A direct image link: the service hands back the bytes it received
        // (same session, same network guard), and we pass them through vision.
        if ($result->ok && $result->image !== null) {
            $description = $this->describeImage($result, $url, $context);
            if ($description !== '') {
                $rendered .= "\n\n" . $description;
            }
        }

        return $rendered;
    }

    /**
     * Search like a person: the service opens the engine, types the query
     * into its search box and presses Enter.
     */
    public function search(string $content, PluginExecutionContext $context): string
    {
        $query = trim($content);
        if ($query === '') {
            return 'Error: search query cannot be empty.';
        }

        $engine = (string) $context->get('search_engine', 'google');
        $home = null;

        if ($engine === 'custom') {
            $home = trim((string) $context->get('search_page', ''));
            if (!filter_var($home, FILTER_VALIDATE_URL)) {
                return 'Error: the custom search page is not set for this preset.';
            }
            if (!$this->isDomainAllowed($context, $home)) {
                return 'Error: the search page\'s domain is not allowed by security policy.';
            }
        } elseif (!array_key_exists($engine, self::SEARCH_ENGINES)) {
            $engine = 'google';
        }

        return $this->out($context, $this->service($context)->search($this->sessionId($context), $query, $engine, $home));
    }

    public function snapshot(string $content, PluginExecutionContext $context): string
    {
        return $this->out($context, $this->service($context)->snapshot($this->sessionId($context)));
    }

    public function click(string $content, PluginExecutionContext $context): string
    {
        $target = trim($content);
        if (empty($target)) {
            return 'Error: nothing to click. Provide the element number from the snapshot, e.g. 3.';
        }

        return $this->out($context, $this->service($context)->click($this->sessionId($context), $target));
    }

    /**
     * Accepts the model-friendly pipe syntax:
     *   "2 | hello world"            → type into element 2
     *   "2 | hello world | submit"   → type, then press Enter
     * Also tolerates the legacy JSON form {"selector":"...","text":"..."}.
     */
    public function type(string $content, PluginExecutionContext $context): string
    {
        $content = trim($content);

        [$target, $text, $submit] = $this->parseTypeArgs($content);

        if ($target === null || $text === null) {
            return 'Error: expected "NUMBER | text" (optionally "| submit"), e.g. 2 | john@mail.com | submit';
        }

        return $this->out(
            $context,
            $this->service($context)->type($this->sessionId($context), $target, $text, $submit)
        );
    }

    public function press(string $content, PluginExecutionContext $context): string
    {
        $key = trim($content);
        if (empty($key)) {
            return 'Error: key name cannot be empty (e.g. Enter, Tab, Escape).';
        }

        return $this->out($context, $this->service($context)->press($this->sessionId($context), $key));
    }

    public function scroll(string $content, PluginExecutionContext $context): string
    {
        $content = trim($content);
        $pixels = $content === '' ? 500 : (int) $content;

        return $this->out($context, $this->service($context)->scroll($this->sessionId($context), $pixels));
    }

    /**
     * "4 | Ukraine" → choose "Ukraine" in dropdown 4.
     */
    public function select(string $content, PluginExecutionContext $context): string
    {
        $parts = array_map('trim', explode('|', trim($content), 2));
        if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') {
            return 'Error: expected "NUMBER | option text", e.g. 4 | Ukraine';
        }

        return $this->out($context, $this->service($context)->select($this->sessionId($context), $parts[0], $parts[1]));
    }

    public function check(string $content, PluginExecutionContext $context): string
    {
        $target = trim($content);
        if ($target === '') {
            return 'Error: provide the checkbox number from the snapshot, e.g. 5.';
        }

        return $this->out($context, $this->service($context)->check($this->sessionId($context), $target, true));
    }

    public function uncheck(string $content, PluginExecutionContext $context): string
    {
        $target = trim($content);
        if ($target === '') {
            return 'Error: provide the checkbox number from the snapshot, e.g. 5.';
        }

        return $this->out($context, $this->service($context)->check($this->sessionId($context), $target, false));
    }

    /**
     * Empty → the text right after what was shown; "3" → part 3.
     */
    public function read(string $content, PluginExecutionContext $context): string
    {
        $content = trim($content);
        $part = ctype_digit($content) && (int) $content > 0 ? (int) $content : null;

        return $this->out($context, $this->service($context)->read($this->sessionId($context), $part));
    }

    /**
     * "delivery terms" or "delivery terms | 2" (2nd match).
     */
    public function find(string $content, PluginExecutionContext $context): string
    {
        $content = trim($content);
        $nth = 1;
        if (preg_match('/^(.*?)\s*\|\s*(\d+)$/s', $content, $m)) {
            $content = trim($m[1]);
            $nth = max(1, (int) $m[2]);
        }
        if ($content === '') {
            return 'Error: what should I find? e.g. delivery terms';
        }

        return $this->out($context, $this->service($context)->find($this->sessionId($context), $content, $nth));
    }

    /**
     * "" → what is on screen; "full" → the whole page.
     */
    public function screenshot(string $content, PluginExecutionContext $context): string
    {
        if ($this->visionMode($context->config) === 'off') {
            return 'Error: browser vision is off for this preset.';
        }
        $full = strtolower(trim($content)) === 'full';

        return $this->out($context, $this->service($context)->screenshot($this->sessionId($context), $full));
    }

    /**
     * "4" → picture of element / image 4.
     */
    public function look(string $content, PluginExecutionContext $context): string
    {
        if ($this->visionMode($context->config) === 'off') {
            return 'Error: browser vision is off for this preset.';
        }
        $target = trim($content);
        if ($target === '') {
            return 'Error: give the number of the image or element to look at, e.g. 4.';
        }

        return $this->out($context, $this->service($context)->look($this->sessionId($context), $target));
    }

    // ── Files ─────────────────────────────────────────────────────────────

    /**
     * "5" / "https://…" [ "| documents" | "| sandbox" | "| sandbox:path" ]
     */
    public function download(string $content, PluginExecutionContext $context): string
    {
        $parts = array_map('trim', explode('|', trim($content), 2));
        $target = $parts[0] ?? '';
        if ($target === '') {
            return 'Error: give the number of a link or image, or a URL. Optionally "| documents" or "| sandbox:path".';
        }

        $dest = $this->parseDestination($parts[1] ?? '');
        if (is_string($dest)) {
            return 'Error: ' . $dest;
        }

        if (preg_match('#^https?://#i', $target) && !$this->isDomainAllowed($context, $target)) {
            return 'Error: Domain not allowed by security policy.';
        }

        return $this->out($context, $this->service($context)->download($this->sessionId($context), $target), $dest);
    }

    /**
     * "3 | ~/files/cv.pdf" or "3 | doc:12" (several: "a; b").
     */
    public function upload(string $content, PluginExecutionContext $context): string
    {
        $parts = array_map('trim', explode('|', trim($content), 2));
        if (count($parts) < 2 || $parts[0] === '' || $parts[1] === '') {
            return 'Error: expected "NUMBER | ~/path/in/sandbox" or "NUMBER | doc:ID".';
        }

        $files = [];
        $budget = self::UPLOAD_MAX_BYTES;
        try {
            foreach (array_filter(array_map('trim', explode(';', $parts[1]))) as $ref) {
                $file = $this->files->read($context->preset, $ref, $budget);
                $budget -= strlen($file['bytes']);
                $files[] = $file;
            }
        } catch (\Throwable $e) {
            return 'Error: ' . $e->getMessage();
        }

        return $this->out($context, $this->service($context)->upload($this->sessionId($context), $parts[0], $files));
    }

    // ── Developer tools ───────────────────────────────────────────────────

    public function source(string $content, PluginExecutionContext $context): string
    {
        if (!$this->devtoolsOn($context->config)) {
            return 'Error: developer tools are off for this preset.';
        }
        $part = ctype_digit(trim($content)) ? max(1, (int) trim($content)) : 1;

        return $this->out($context, $this->service($context)->source($this->sessionId($context), $part));
    }

    public function html(string $content, PluginExecutionContext $context): string
    {
        if (!$this->devtoolsOn($context->config)) {
            return 'Error: developer tools are off for this preset.';
        }
        $target = trim($content);
        if ($target === '') {
            return 'Error: give the element number (or a CSS selector).';
        }

        return $this->out($context, $this->service($context)->html($this->sessionId($context), $target));
    }

    public function console(string $content, PluginExecutionContext $context): string
    {
        if (!$this->devtoolsOn($context->config)) {
            return 'Error: developer tools are off for this preset.';
        }
        $errors = in_array(strtolower(trim($content)), ['errors', 'error'], true);

        return $this->out($context, $this->service($context)->console($this->sessionId($context), $errors));
    }

    public function network(string $content, PluginExecutionContext $context): string
    {
        if (!$this->devtoolsOn($context->config)) {
            return 'Error: developer tools are off for this preset.';
        }

        return $this->out($context, $this->service($context)->network($this->sessionId($context), trim($content)));
    }

    public function eval(string $content, PluginExecutionContext $context): string
    {
        if (!$this->evalOn($context->config)) {
            return 'Error: JavaScript eval is off for this preset (browser plugin setting "Allow JavaScript eval").';
        }
        $code = trim($content);
        if ($code === '') {
            return 'Error: no code given.';
        }

        return $this->out($context, $this->service($context)->evaluate($this->sessionId($context), $code));
    }

    public function tabs(string $content, PluginExecutionContext $context): string
    {
        return $this->out($context, $this->service($context)->tabs($this->sessionId($context)));
    }

    /**
     * "2" → switch to tab 2; "close" → close the active tab; "close 2" → close tab 2.
     */
    public function tab(string $content, PluginExecutionContext $context): string
    {
        $content = strtolower(trim($content));

        if (preg_match('/^close(?:\s+(\d+))?$/', $content, $m)) {
            $index = isset($m[1]) ? (int) $m[1] : null;

            return $this->out($context, $this->service($context)->tab($this->sessionId($context), $index, true));
        }

        if (ctype_digit($content) && (int) $content > 0) {
            return $this->out($context, $this->service($context)->tab($this->sessionId($context), (int) $content));
        }

        return 'Error: expected a tab number ("2"), "close" or "close 2". `tabs` lists the open tabs.';
    }

    public function back(string $content, PluginExecutionContext $context): string
    {
        return $this->out($context, $this->service($context)->back($this->sessionId($context)));
    }

    public function close(string $content, PluginExecutionContext $context): string
    {
        return $this->out($context, $this->service($context)->close($this->sessionId($context)));
    }

    // ── Type argument parsing ─────────────────────────────────────────────────

    /**
     * Parse the type command argument into [target, text, submit].
     * Returns [null, null, false] when unparseable.
     *
     * @return array{0: ?string, 1: ?string, 2: bool}
     */
    private function parseTypeArgs(string $content): array
    {
        // Legacy JSON form: {"selector":"...","text":"...","submit":true}
        if (str_starts_with($content, '{')) {
            $data = json_decode($content, true);
            if (is_array($data) && isset($data['selector'], $data['text'])) {
                return [(string) $data['selector'], (string) $data['text'], (bool) ($data['submit'] ?? false)];
            }
            return [null, null, false];
        }

        // Pipe form: "NUMBER | text" or "NUMBER | text | submit"
        $parts = array_map('trim', explode('|', $content));
        if (count($parts) < 2) {
            return [null, null, false];
        }

        $target = $parts[0];
        $submit = false;

        // A trailing "submit" flag
        if (count($parts) >= 3 && strtolower(end($parts)) === 'submit') {
            $submit = true;
            array_pop($parts);
        }

        // Everything between the target and the (optional) submit flag is the text.
        // Rejoin with "|" so the user's text may itself contain pipes.
        $text = implode(' | ', array_slice($parts, 1));

        return [$target, $text, $submit];
    }

    // ── Rendering BrowserResult → agent text ──────────────────────────────────

    /**
     * Render a result for the agent and hand any screenshot / looked-at
     * picture to vision.
     */
    /**
     * @param array{target: string, path: ?string}|null $dest where this call's downloads go
     *        (null = the preset's "Downloads go to")
     */
    private function out(PluginExecutionContext $context, BrowserResult $result, ?array $dest = null): string
    {
        $text = $this->render($result);
        $seen = $result->ok ? $this->attachShot($result, $context) : '';
        if ($seen !== '') {
            $text .= "\n\n" . $seen;
        }

        if (!empty($result->downloads)) {
            $text .= "\n\n" . $this->deliverDownloads($result->downloads, $context, $dest);
        }

        return $text;
    }

    /**
     * Fetch each finished download from the service and put it where it
     * belongs; one line per file.
     */
    private function deliverDownloads(array $downloads, PluginExecutionContext $context, ?array $dest): string
    {
        $preset = $context->preset;
        $target = $dest['target'] ?? (string) $context->get('download_target', 'sandbox');
        $path   = $dest['path'] ?? null;
        $lines  = [];

        foreach ($downloads as $i => $d) {
            if (!empty($d['error'])) {
                $lines[] = '📥 Download failed: ' . $d['error'];
                continue;
            }
            $name = (string) ($d['name'] ?? 'download');
            $size = $this->humanSize((int) ($d['size'] ?? 0));

            $tmp = tempnam(sys_get_temp_dir(), 'dndl');
            try {
                if (!$this->service($context)->fetchDownload($this->sessionId($context), (string) ($d['id'] ?? ''), $tmp)) {
                    $lines[] = "📥 {$name}: could not be fetched from the browser.";
                    continue;
                }

                $useSandbox = $target === 'sandbox' && $this->files->hasSandbox($preset);
                if ($useSandbox) {
                    // A named file path applies to the first file; more files go next to it.
                    $p = $path !== null && $i > 0 && !str_ends_with($path, '/') ? dirname($path) . '/' : $path;
                    $where = $this->files->toSandbox($preset, $tmp, $name, $p === './' ? null : $p);
                    $lines[] = "📥 Saved {$name} ({$size}) to the sandbox: {$where}";
                } else {
                    $file = $this->files->toDocuments($preset, $tmp, $name);
                    $note = $target === 'sandbox' ? ' (this preset has no sandbox)' : '';
                    $lines[] = "📥 Saved {$name} ({$size}) to documents{$note}: #{$file->id} — documents show {$file->id}";
                }
            } catch (\Throwable $e) {
                $this->logger->warning('Browser download delivery failed: ' . $e->getMessage());
                $lines[] = "📥 {$name}: could not be saved — " . $e->getMessage();
            } finally {
                @unlink($tmp);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * "" → default; "documents"; "sandbox"; "sandbox:reports/q4.pdf".
     *
     * @return array{target: string, path: ?string}|string|null  string = error
     */
    private function parseDestination(string $raw): array|string|null
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (in_array(strtolower($raw), ['documents', 'docs', 'document'], true)) {
            return ['target' => 'documents', 'path' => null];
        }
        if (preg_match('/^sandbox(?::\s*(.+))?$/i', $raw, $m)) {
            $path = isset($m[1]) ? trim($m[1]) : null;
            if ($path !== null) {
                try {
                    $this->files->relativePath($path);
                } catch (\Throwable $e) {
                    return $e->getMessage();
                }
            }
            return ['target' => 'sandbox', 'path' => $path];
        }

        return 'where to? use "documents", "sandbox" or "sandbox:path/in/home"';
    }

    private function humanSize(int $bytes): string
    {
        return match (true) {
            $bytes >= 1048576 => round($bytes / 1048576, 1) . ' MB',
            $bytes >= 1024    => round($bytes / 1024) . ' KB',
            default           => $bytes . ' B',
        };
    }

    private function devtoolsOn(array $config): bool
    {
        return (bool) ($config['devtools'] ?? true);
    }

    private function evalOn(array $config): bool
    {
        return (bool) ($config['allow_eval'] ?? false);
    }

    /**
     * @return string[]
     */
    private function devtoolsInstructions(array $config): array
    {
        if (!$this->devtoolsOn($config)) {
            return [];
        }
        $lines = [
            'Developer tools:    [browser source][/browser]   [browser html]4[/browser]   [browser console][/browser]   [browser network]failed[/browser]',
        ];
        if ($this->evalOn($config)) {
            $lines[] = 'Run JavaScript:     [browser eval]document.querySelectorAll("table tr").length[/browser]';
        }

        return $lines;
    }

    /**
     * Native vision: the picture goes to the model with its next input,
     * carrying a short description so that, once it ages out of view, it is
     * remembered as "screenshot of …" instead of being sent for description.
     * Otherwise the vision service describes it.
     */
    private function attachShot(BrowserResult $result, PluginExecutionContext $context): string
    {
        $bytes = $result->shotBytes();
        if ($bytes === null) {
            return '';
        }

        $preset = $context->preset;
        if (!$this->vision->isAvailable($preset)) {
            return '👁 Vision: not configured for this preset — picture taken but not analysed.';
        }

        $shot  = $result->shot ?? [];
        $kind  = (string) ($shot['kind'] ?? 'viewport');
        $mime  = (string) ($shot['mime'] ?? 'image/jpeg');
        $ext   = $mime === 'image/png' ? 'png' : ($mime === 'image/webp' ? 'webp' : 'jpg');
        $where = $result->snapshot ? $this->pageLabel($result->snapshot) : '';

        if (in_array($kind, ['element', 'original'], true)) {
            $name  = 'browser-look.' . $ext;
            $desc  = 'Picture of an element of a web page' . ($result->confirmation ? ' (' . $result->confirmation . ')' : '');
            $query = null;
        } else {
            $name  = ($kind === 'full' ? 'page-full.' : 'screenshot.') . $ext;
            $desc  = 'Browser screenshot' . ($where !== '' ? ' of ' . $where : '');
            $query = !empty($shot['marks']) ? self::SHOT_QUERY : null;
        }

        try {
            $image = ImageData::fromBinary($bytes, $mime, 'browser:screenshot');

            $ref = $this->nativeImages->capture($image, $name, $preset);
            if ($ref !== null) {
                $ref['description'] = $desc;
                $this->setPluginExecutionMeta(NativeImageIntake::META_KEY, [$ref]);

                $marks = !empty($shot['marks']) ? ' Pink labels on it are the element numbers.' : '';
                return "👁 Picture attached to your next input as \"{$ref['name']}\".{$marks}";
            }

            $vision = $this->vision->describeResult($image, $query, $preset);

            return $vision->success
                ? '👁 Vision: ' . $vision->text
                : '👁 Vision error: ' . ($vision->error ?? 'unknown error');
        } catch (\Throwable $e) {
            $this->logger->warning('Browser screenshot vision failed: ' . $e->getMessage());
            return '👁 Vision: picture analysis failed.';
        }
    }

    /**
     * "Title — host/path": no query string, which may carry tokens.
     */
    private function pageLabel(BrowserSnapshot $s): string
    {
        $host = (string) parse_url($s->url, PHP_URL_HOST);
        $path = (string) parse_url($s->url, PHP_URL_PATH);
        $where = $host !== '' ? $host . $path : '';
        $title = trim($s->title);

        return trim($title . ($where !== '' ? ' — ' . $where : ''), ' —');
    }

    private function engineLabel(array $config): string
    {
        $engine = (string) ($config['search_engine'] ?? 'google');
        if ($engine === 'custom') {
            $host = (string) parse_url((string) ($config['search_page'] ?? ''), PHP_URL_HOST);
            return $host !== '' ? $host : 'the custom search page';
        }

        return self::SEARCH_ENGINES[$engine]['label'] ?? 'Google';
    }

    /**
     * Not an address: has a space, or no dot and isn't localhost.
     */
    private function looksLikeQuery(string $text): bool
    {
        $text = trim($text);
        if ($text === '' || preg_match('#^[a-z][a-z0-9+.-]*:#i', $text)) {
            return false;
        }

        return preg_match('/\s/u', $text) === 1 || (!str_contains($text, '.') && strtolower($text) !== 'localhost');
    }

    private function visionMode(array $config): string
    {
        $mode = (string) ($config['vision_mode'] ?? 'on_demand');

        return array_key_exists($mode, self::VISION_MODES) ? $mode : 'on_demand';
    }

    /**
     * @return string[]
     */
    private function visionInstructions(array $config): array
    {
        $mode = $this->visionMode($config);
        if ($mode === 'off') {
            return [];
        }

        $lines = [
            'Screenshot:         [browser screenshot][/browser]   (what is on screen, numbers drawn on)   [browser screenshot]full[/browser]',
            'Look at a picture:  [browser look]4[/browser]   (image or element 4 — images come in original size)',
        ];
        if ($mode === 'auto') {
            $lines[] = 'Each page change also brings a screenshot with the element numbers drawn on.';
        }

        return $lines;
    }

    private function render(BrowserResult $result): string
    {
        if (!$result->ok) {
            return 'Browser error: ' . ($result->error ?? 'unknown error');
        }

        $notice = $this->blockedNotice($result);
        foreach ($result->notes as $note) {
            $notice = 'ℹ️ ' . $note . "\n" . $notice;
        }

        if ($result->hasSnapshot()) {
            $snapshot = $this->formatSnapshot($result->snapshot, $this->partSize);
            if (!$result->confirmation) {
                return $notice . $snapshot;
            }
            // A blocked click, a miss of find, a back with no history are
            // non-fatal notices, not successes.
            $prefix = preg_match('/^(Could not|Not found)|there is no match|Went nowhere/', $result->confirmation)
                ? '⚠️ ' : '✓ ';
            return $prefix . $result->confirmation . "\n" . $notice . "\n" . $snapshot;
        }

        return ($result->confirmation ?? 'Done.') . ($notice !== '' ? "\n" . rtrim($notice) : '');
    }

    /**
     * One line naming what the network guard / domain policy refused.
     */
    private function blockedNotice(BrowserResult $result): string
    {
        if (empty($result->blocked)) {
            return '';
        }

        $items = array_map(
            fn (array $b) => $b['host'] . ' (' . $b['reason'] . ')',
            array_slice($result->blocked, 0, 5)
        );
        $more = count($result->blocked) > 5 ? ', …' : '';

        return '⛔ Not loaded by policy: ' . implode(', ', $items) . $more . "\n";
    }

    private function formatSnapshot(BrowserSnapshot $s, int $partSize = 3000): string
    {
        $lines = [];

        $lines[] = '📄 ' . $s->title;
        $lines[] = '🔗 ' . $s->url . ($s->status !== null && $s->status >= 400 ? "  (HTTP {$s->status})" : '');
        if ($s->tabCount > 1) {
            $lines[] = "🗂 Tab {$s->tabActive} of {$s->tabCount}";
        }

        if ($s->modalOpen && !$s->textOnly) {
            $lines[] = '⚠️  A dialog/modal is open. The elements below are inside it — act on them, or close the dialog to return to the page.';
        }

        [$part, $of] = $s->textPart($partSize);

        if ($s->textPastEnd) {
            $lines[] = '';
            $lines[] = "── End of the page text (it has {$of} part" . ($of === 1 ? '' : 's') . ') ──';
        } elseif ($s->text !== '') {
            $lines[] = '';
            $lines[] = $of > 1 ? "── Content (part {$part} of {$of}) ──" : '── Content ──';
            $lines[] = $s->text;
            if ($s->textEnd < $s->textTotal) {
                $lines[] = '… (more text — read continues)';
            }
        }

        if (!$s->textOnly) {
            $this->appendInputs($lines, $s);
            $this->appendList($lines, 'Buttons', $s->buttons, $s->buttonsTotal,
                fn ($b) => "  [{$b->ref}] {$b->label}" . ($b->disabled ? '  (disabled)' : ''));
            $this->appendList($lines, 'Links', $s->links, $s->linksTotal,
                fn ($l) => "  [{$l->ref}] {$l->label}  →  {$l->url}");
            $this->appendList($lines, 'Images', $s->images, $s->imagesTotal,
                fn ($im) => "  [{$im->ref}] {$im->label}" . ($im->size ? "  ({$im->size})" : ''));
        }

        if ($s->isScrollable()) {
            $more = $s->hasMoreBelow() ? ', more below ↓' : ', end of page';
            $lines[] = '';
            $lines[] = "── Scroll: {$s->scrollPercent()}%{$more} ──";
        }

        return implode("\n", $lines);
    }

    private function appendInputs(array &$lines, BrowserSnapshot $s): void
    {
        $this->appendList($lines, 'Inputs', $s->inputs, $s->inputsTotal, function ($input) {
            $name  = $input->label !== '' ? ' ' . $input->label : '';
            $hint  = $input->placeholder ? " ({$input->placeholder})" : '';
            $state = match (true) {
                $input->checked !== null => $input->checked ? '  [x]' : '  [ ]',
                $input->value !== null   => "  = \"{$input->value}\"",
                default                  => '',
            };
            $opts = $input->options ? '  options: ' . implode(' | ', $input->options) : '';
            $off  = $input->disabled ? '  (disabled)' : '';

            return "  [{$input->ref}] {$input->type}{$name}{$hint}{$state}{$opts}{$off}";
        });
    }

    /**
     * "── Links ──" or "── Links (30 of 214, nearest first) ──" + rows.
     */
    private function appendList(array &$lines, string $title, array $items, int $total, callable $row): void
    {
        if (empty($items)) {
            return;
        }

        $lines[] = '';
        $lines[] = $total > count($items)
            ? '── ' . $title . ' (' . count($items) . " of {$total}, nearest to the view first) ──"
            : "── {$title} ──";
        foreach ($items as $item) {
            $lines[] = $row($item);
        }
    }

    // ── Image vision ─────────────────────────────────────────────────────────

    /**
     * Describe (or natively attach) the image the browser just opened.
     * The bytes come from the browser-service, so the image is fetched once,
     * inside the session (cookies apply) and behind the network guard.
     */
    private function describeImage(BrowserResult $result, string $url, PluginExecutionContext $context): string
    {
        $preset = $context->preset;
        $image  = $result->image ?? [];

        if (!empty($image['tooLarge'])) {
            return '👁 Vision: image is too large to analyse.';
        }

        $bytes = $result->imageBytes();
        if ($bytes === null) {
            return '👁 Vision: image is empty.';
        }

        if (!$this->vision->isAvailable($preset)) {
            return '👁 Vision: not configured for this preset — image received but not analysed.';
        }

        try {
            // Normalization (resize/format/quality) happens inside VisionService.
            $data = ImageData::fromBinary($bytes, (string) $image['mime'], 'browser:image');

            // Native vision: keep the picture for the model to look at itself.
            $ref = $this->nativeImages->capture($data, $this->imageNameFromUrl($url), $preset);
            if ($ref !== null) {
                $this->setPluginExecutionMeta(NativeImageIntake::META_KEY, [$ref]);

                return "👁 Image opened — attached to your next input as \"{$ref['name']}\".";
            }

            $vision = $this->vision->describeResult($data, null, $preset);

            return $vision->success
                ? '👁 Vision: ' . $vision->text
                : '👁 Vision error: ' . ($vision->error ?? 'unknown error');
        } catch (\Throwable $e) {
            // Don't log the URL: it may carry an access token.
            $this->logger->warning('Browser image vision failed: ' . $e->getMessage());
            return '👁 Vision: image analysis failed.';
        }
    }

    /**
     * Label for a natively attached image: the file name from the URL path.
     * Path only — query strings may carry tokens and the name reaches the
     * model's context and the chat UI.
     */
    private function imageNameFromUrl(string $url): string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $name = basename($path);

        return $name !== '' && $name !== '/' ? $name : 'browser-image';
    }

    // ── Internal helpers ─────────────────────────────────────────────────────

    /** Text part size of the current call, for "part N of M". */
    private int $partSize = 3000;

    private function service(PluginExecutionContext $context): BrowserServiceInterface
    {
        $this->partSize = max(500, (int) $context->get('text_limit', 3000) ?: 3000);

        return $this->serviceFactory->fromContext($context);
    }

    /**
     * "example.com/page" → "https://example.com/page", like an address bar.
     * Anything else is returned trimmed and left for validation.
     */
    private function normaliseUrl(string $content): string
    {
        $url = trim($content);

        if ($url !== '' && !preg_match('#^[a-z][a-z0-9+.-]*://#i', $url)
            && preg_match('#^(localhost|[\w-]+(\.[\w-]+)+)(:\d+)?([/?\#]\S*)?$#u', $url)) {
            return 'https://' . $url;
        }

        return $url;
    }

    private function sessionId(PluginExecutionContext $context): string
    {
        return 'preset_' . $context->preset->getId();
    }

    /**
     * Fast-fail check before opening a URL. The service enforces the same
     * policy on every navigation (clicks, redirects, popups) — this only
     * saves a round trip and gives a clear message.
     */
    private function isDomainAllowed(PluginExecutionContext $context, string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        if (DomainList::matches($host, DomainList::parse((string) $context->get('blocked_domains', '')))) {
            return false;
        }

        $allowed = DomainList::parse((string) $context->get('allowed_domains', ''));
        if (!empty($allowed)) {
            return DomainList::matches($host, $allowed);
        }

        return true;
    }

    private function helpText(PluginExecutionContext $context): string
    {
        $lines = [
            'Browser commands (act on elements by their snapshot number):',
            '  browser open https://...',
        ];

        $lines[] = '  browser search query       (or open with words)';

        return implode("\n", array_merge($lines, [
            '  browser snapshot',
            '  browser click 3            (number from snapshot)',
            '  browser type 2 | text      (number | text)',
            '  browser type 2 | text | submit',
            '  browser select 4 | option',
            '  browser check 5 / uncheck 5',
            '  browser press Enter',
            '  browser scroll 500',
            '  browser read               (more page text)',
            '  browser screenshot [full]  /  browser look 4',
            '  browser download 5 [| documents | sandbox:path]',
            '  browser upload 3 | ~/files/cv.pdf   (or doc:12)',
            '  browser source / html 4 / console / network',
            '  browser find text',
            '  browser back',
            '  browser tabs / tab 2 / tab close 2',
            '  browser close              (ends the session, logs out)',
        ]));
    }

}
