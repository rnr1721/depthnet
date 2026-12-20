<?php

namespace App\Services\Agent\Browser;

use App\Contracts\Agent\Browser\BrowserServiceInterface;
use App\Services\Agent\Browser\DTO\BrowserResult;
use App\Services\Agent\Browser\DTO\BrowserSnapshot;
use Illuminate\Http\Client\Factory as HttpFactory;
use Psr\Log\LoggerInterface;

/**
 * HTTP transport to the node Playwright browser-service.
 *
 * One instance is configured with a service URL and request timeout (the
 * plugin supplies these from the preset config). All actions funnel through
 * dispatch(), which POSTs to /action and normalises the response into a
 * BrowserResult. Network/transport problems become fail() results — the
 * service never throws at the plugin.
 */
class BrowserService implements BrowserServiceInterface
{
    /**
     * @param array{allowedDomains?: string[], blockedDomains?: string[]} $policy
     *        the preset's domain policy; sent with every action so the
     *        service enforces it on clicks, redirects and popups too
     */
    public function __construct(
        protected HttpFactory $http,
        protected LoggerInterface $logger,
        protected string $serviceUrl,
        protected int $timeout = 60,
        protected array $policy = [],
        protected array $options = [],
    ) {
        $this->serviceUrl = rtrim($this->serviceUrl, '/');
    }

    public function open(string $sessionId, string $url): BrowserResult
    {
        return $this->dispatch($sessionId, 'open', ['url' => $url]);
    }

    public function search(string $sessionId, string $query, string $engine = 'google', ?string $home = null): BrowserResult
    {
        return $this->dispatch($sessionId, 'search', array_filter([
            'query'  => $query,
            'engine' => $engine,
            'home'   => $home,
        ], fn ($v) => $v !== null && $v !== ''));
    }

    public function snapshot(string $sessionId): BrowserResult
    {
        return $this->dispatch($sessionId, 'snapshot');
    }

    public function click(string $sessionId, string $target): BrowserResult
    {
        return $this->dispatch($sessionId, 'click', ['selector' => $target]);
    }

    public function type(string $sessionId, string $target, string $text, bool $submit = false): BrowserResult
    {
        return $this->dispatch($sessionId, 'type', [
            'selector' => $target,
            'text'     => $text,
            'submit'   => $submit,
        ]);
    }

    public function press(string $sessionId, string $key): BrowserResult
    {
        return $this->dispatch($sessionId, 'press', ['key' => $key]);
    }

    public function scroll(string $sessionId, int $pixels): BrowserResult
    {
        return $this->dispatch($sessionId, 'scroll', ['pixels' => $pixels]);
    }

    public function back(string $sessionId): BrowserResult
    {
        return $this->dispatch($sessionId, 'back');
    }

    public function close(string $sessionId): BrowserResult
    {
        return $this->dispatch($sessionId, 'close');
    }

    public function read(string $sessionId, ?int $part = null): BrowserResult
    {
        return $this->dispatch($sessionId, 'read', $part !== null ? ['part' => $part] : []);
    }

    public function find(string $sessionId, string $query, int $nth = 1): BrowserResult
    {
        return $this->dispatch($sessionId, 'find', ['query' => $query, 'nth' => max(1, $nth)]);
    }

    public function select(string $sessionId, string $target, string $option): BrowserResult
    {
        return $this->dispatch($sessionId, 'select', ['selector' => $target, 'value' => $option]);
    }

    public function check(string $sessionId, string $target, bool $checked = true): BrowserResult
    {
        return $this->dispatch($sessionId, 'check', ['selector' => $target, 'checked' => $checked]);
    }

    public function screenshot(string $sessionId, bool $full = false): BrowserResult
    {
        return $this->dispatch($sessionId, 'screenshot', $full ? ['full' => true] : []);
    }

    public function look(string $sessionId, string $target): BrowserResult
    {
        return $this->dispatch($sessionId, 'look', ['selector' => $target]);
    }

    public function source(string $sessionId, int $part = 1): BrowserResult
    {
        return $this->dispatch($sessionId, 'source', ['part' => max(1, $part)]);
    }

    public function html(string $sessionId, string $target): BrowserResult
    {
        return $this->dispatch($sessionId, 'html', ['selector' => $target]);
    }

    public function console(string $sessionId, bool $errorsOnly = false): BrowserResult
    {
        return $this->dispatch($sessionId, 'console', $errorsOnly ? ['errorsOnly' => true] : []);
    }

    public function network(string $sessionId, string $filter = ''): BrowserResult
    {
        return $this->dispatch($sessionId, 'network', $filter !== '' ? ['filter' => $filter] : []);
    }

    public function evaluate(string $sessionId, string $code): BrowserResult
    {
        return $this->dispatch($sessionId, 'eval', ['code' => $code]);
    }

    public function download(string $sessionId, string $targetOrUrl): BrowserResult
    {
        $arg = preg_match('#^https?://#i', $targetOrUrl) ? ['url' => $targetOrUrl] : ['selector' => $targetOrUrl];

        return $this->dispatch($sessionId, 'download', $arg);
    }

    public function upload(string $sessionId, string $target, array $files): BrowserResult
    {
        return $this->dispatch($sessionId, 'upload', [
            'selector' => $target,
            'files'    => array_map(fn (array $f) => [
                'name'   => $f['name'],
                'mime'   => $f['mime'],
                'base64' => base64_encode($f['bytes']),
            ], $files),
        ]);
    }

    public function fetchDownload(string $sessionId, string $id, string $localFile): bool
    {
        try {
            $response = $this->http->timeout(max($this->timeout, 120))
                ->sink($localFile)
                ->get($this->serviceUrl . '/download/' . rawurlencode($sessionId) . '/' . rawurlencode($id));

            return $response->successful();
        } catch (\Throwable $e) {
            $this->logger->warning('BrowserService::fetchDownload failed: ' . $e->getMessage());
            return false;
        }
    }

    public function tabs(string $sessionId): BrowserResult
    {
        return $this->dispatch($sessionId, 'tabs');
    }

    public function tab(string $sessionId, ?int $index, bool $close = false): BrowserResult
    {
        return $this->dispatch($sessionId, 'tab', array_filter([
            'index' => $index,
            'close' => $close ?: null,
        ], fn ($v) => $v !== null));
    }

    public function ping(): bool
    {
        try {
            $response = $this->http->timeout(min($this->timeout, 10))
                ->post($this->serviceUrl . '/action', [
                    'sessionId' => 'healthcheck',
                    'action'    => 'ping',
                    'args'      => [],
                ]);

            $data = $response->json();
            return (bool) ($data['ok'] ?? false) && (bool) ($data['pong'] ?? false);
        } catch (\Throwable $e) {
            $this->logger->warning('BrowserService::ping failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Send an action to the service and normalise the response.
     */
    protected function dispatch(string $sessionId, string $action, array $args = []): BrowserResult
    {
        try {
            $response = $this->http->timeout($this->timeout)
                ->post($this->serviceUrl . '/action', [
                    'sessionId' => $sessionId,
                    'action'    => $action,
                    'args'      => (object) $args,
                    'policy'    => [
                        'allowedDomains' => array_values($this->policy['allowedDomains'] ?? []),
                        'blockedDomains' => array_values($this->policy['blockedDomains'] ?? []),
                    ],
                    'options'   => (object) $this->options,
                ]);

            $data = $response->json();

            if (!is_array($data)) {
                return BrowserResult::fail('Browser service returned an invalid response.');
            }

            if (!($data['ok'] ?? false)) {
                return BrowserResult::fail($data['error'] ?? 'unknown browser error');
            }

            $blocked = array_values(array_filter(
                (array) ($data['blocked'] ?? []),
                fn ($b) => is_array($b) && isset($b['host'], $b['reason'])
            ));
            $image = isset($data['image']['mime']) && is_array($data['image']) ? $data['image'] : null;

            $shot = isset($data['shot']['mime'], $data['shot']['base64']) && is_array($data['shot']) ? $data['shot'] : null;

            $downloads = array_values(array_filter((array) ($data['downloads'] ?? []), 'is_array'));

            return $this->mapResult($action, $data)->withExtras($blocked, $image, $this->notes($data), $shot, $downloads);
        } catch (\Throwable $e) {
            $this->logger->error('BrowserService::dispatch error', [
                'action'  => $action,
                'session' => $sessionId,
                'error'   => $e->getMessage(),
            ]);
            return BrowserResult::fail('Browser service unavailable: ' . $e->getMessage());
        }
    }

    /**
     * Map a successful service payload into a BrowserResult.
     *
     * A payload counts as a snapshot when it carries page structure (we key
     * on the presence of the 'links' array, which every snapshot includes).
     * Otherwise it's a plain confirmation (type-without-submit, close, ping).
     */
    protected function mapResult(string $action, array $data): BrowserResult
    {
        $confirmation = $this->confirmationLine($data);

        if (array_key_exists('links', $data) && isset($data['title'])) {
            return BrowserResult::withSnapshot(
                BrowserSnapshot::fromPayload($data),
                $confirmation,
            );
        }

        return BrowserResult::confirmed($confirmation ?? 'Done.');
    }

    /**
     * Derive a short confirmation line from action-specific payload keys.
     */
    protected function confirmationLine(array $data): ?string
    {
        return match (true) {
            isset($data['clickBlocked']) => "Could not click \"{$data['clickBlocked']}\": "
                                            . ($data['reason'] ?? 'element is covered by something on top.'),
            isset($data['clicked'])   => "Clicked: {$data['clicked']}",
            isset($data['typed'])     => (!empty($data['secret'])
                                            ? "Typed a secret value into {$data['into']}"
                                            : "Typed \"{$data['typed']}\" into {$data['into']}")
                                         . (!empty($data['submitted']) ? ' (submitted)' : ''),
            isset($data['devtools'])  => $this->devtoolsText($data),
            isset($data['uploaded'])  => 'Uploaded ' . implode(', ', (array) $data['uploaded']) . " into {$data['into']}",
            isset($data['downloadRequested']) => "Downloaded {$data['downloadRequested']}",
            isset($data['searchFailed']) => 'Could not search: ' . $data['searchFailed'],
            isset($data['searched'])  => "Searched {$data['engine']} for \"{$data['searched']}\"",
            isset($data['tabs'])      => $this->tabsList((array) $data['tabs']),
            isset($data['looked'])    => "Looked at {$data['looked']}"
                                         . (trim((string) ($data['lookLabel'] ?? '')) !== '' ? ': ' . trim((string) $data['lookLabel']) : ''),
            isset($data['tabSwitched']) => "Switched to tab {$data['tabSwitched']}",
            isset($data['tabClosed']) => "Closed tab {$data['tabClosed']}",
            isset($data['selected'])  => "Selected \"{$data['selected']}\" in {$data['into']}",
            isset($data['toggled'])   => ucfirst($data['toggled']) . ": {$data['into']}",
            isset($data['found'])     => $this->findLine((array) $data['found']),
            isset($data['pressed'])   => "Pressed: {$data['pressed']}",
            isset($data['scrolled'])  => "Scrolled {$data['scrolled']}px",
            isset($data['navigated']) => "Went {$data['navigated']}",
            isset($data['closed'])    => 'Browser session closed.',
            isset($data['pong'])      => 'Browser service is online.',
            default                   => null,
        };
    }

    /**
     * Notices about the session itself, shown above the page.
     *
     * @return string[]
     */
    protected function notes(array $data): array
    {
        $notes = [];

        if (!empty($data['restored']) && is_string($data['restored'])) {
            $notes[] = 'The browser session was reopened since your last step (after a restart or a long pause): '
                . 'logins are kept, other tabs are not. Back on ' . $data['restored'] . '.';
        }

        if (!empty($data['tabOpened'])) {
            $count  = (int) ($data['tabCount'] ?? 0);
            $active = (int) ($data['tabActive'] ?? 0);
            $where  = $count > 1 ? " (tab {$active} of {$count})" : '';
            $notes[] = "A new tab opened and is now active{$where}. Earlier tabs stay open — `tabs` lists them, `tab N` switches.";
        }

        return $notes;
    }

    /**
     * source / html / eval → a fenced block with its part; console / network → lines.
     */
    protected function devtoolsText(array $data): string
    {
        $kind = (string) $data['devtools'];

        if (in_array($kind, ['source', 'html', 'eval'], true)) {
            $part  = (int) ($data['part'] ?? 1);
            $parts = (int) ($data['parts'] ?? 1);
            $head  = match ($kind) {
                'source' => 'Page source' . (isset($data['url']) ? " of {$data['url']}" : ''),
                'html'   => "HTML of {$data['target']}",
                default  => 'Result',
            };
            if ($parts > 1) {
                $head .= $kind === 'source'
                    ? " (part {$part} of {$parts}; source {$this->nextPart($part, $parts)})"
                    : ' (cut — ' . (int) ($data['total'] ?? 0) . ' chars in all)';
            }

            return $head . ":\n```" . ($kind === 'eval' ? 'json' : 'html') . "\n" . ($data['body'] ?? '') . "\n```";
        }

        $entries = (array) ($data['entries'] ?? []);
        $total   = (int) ($data['total'] ?? count($entries));

        if ($kind === 'console') {
            if (empty($entries)) {
                return 'Console: no messages.';
            }
            $lines = ['Console (' . count($entries) . ($total > count($entries) ? " latest of {$total}" : '') . '):'];
            foreach ($entries as $e) {
                $type = (string) ($e['type'] ?? 'log');
                $mark = in_array($type, ['error', 'pageerror'], true) ? '✖' : ($type === 'warning' ? '⚠' : '·');
                $where = !empty($e['where']) ? '  (' . $e['where'] . ')' : '';
                $lines[] = "  {$mark} {$type}: " . ($e['text'] ?? '') . $where;
            }
            return implode("\n", $lines);
        }

        if (empty($entries)) {
            return 'Network: no matching requests.';
        }
        $lines = ['Network (' . count($entries) . ($total > count($entries) ? " latest of {$total}" : '') . '):'];
        foreach ($entries as $e) {
            $status = !empty($e['failed']) ? '✖ ' . $e['failed'] : (string) ($e['status'] ?? '—');
            $url = (string) ($e['url'] ?? '');
            if (mb_strlen($url) > 160) {
                $url = mb_substr($url, 0, 157) . '…';
            }
            $lines[] = '  ' . ($e['method'] ?? 'GET') . ' ' . str_pad($status, 4) . ' ' . ($e['type'] ?? '') . '  ' . $url;
        }

        return implode("\n", $lines);
    }

    private function nextPart(int $part, int $parts): string
    {
        return $part < $parts ? (string) ($part + 1) . ' continues' : '1 starts over';
    }

    protected function tabsList(array $tabs): string
    {
        $lines = ['Open tabs:'];
        foreach ($tabs as $t) {
            if (!is_array($t)) {
                continue;
            }
            $title = trim((string) ($t['title'] ?? '')) ?: '(no title)';
            $lines[] = '  [' . (int) ($t['index'] ?? 0) . '] ' . $title . '  →  ' . ($t['url'] ?? '')
                . (!empty($t['active']) ? '   ← active' : '');
        }

        return implode("\n", $lines);
    }

    /**
     * "Found 3 × "query" — showing match 1:" plus where else it occurs.
     */
    protected function findLine(array $found): string
    {
        $query = (string) ($found['query'] ?? '');
        $total = (int) ($found['total'] ?? 0);

        if ($total === 0) {
            return "Not found on this page: \"{$query}\"";
        }

        $nth = (int) ($found['nth'] ?? 1);
        $line = $nth > $total
            ? "Found {$total} × \"{$query}\" — there is no match {$nth}"
            : "Found {$total} × \"{$query}\" — scrolled to match {$nth}";

        $snippets = array_slice((array) ($found['snippets'] ?? []), 0, 5);
        foreach ($snippets as $i => $snippet) {
            $line .= "\n   " . ($i + 1) . '. ' . $snippet;
        }
        if ($total > count($snippets)) {
            $line .= "\n   …";
        }

        return $line;
    }
}
