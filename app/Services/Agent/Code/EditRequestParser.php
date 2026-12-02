<?php

namespace App\Services\Agent\Code;

/**
 * Parses the text formats an agent uses for code edits:
 *   - key-value blocks ("path: ...\nsearch: ...\nreplace: ...")
 *   - unified diffs
 *   - numbered batch lines ("1. path: a.php | search: x | replace: y")
 *
 * Pure PHP, no sandbox access — covered by unit tests.
 *
 * Rules that keep code inside values intact:
 *   - A key is recognised only at column 0 and only from KEYS, so code lines
 *     like "    else:", "default:" or "data: () => ({})" stay part of the value.
 *   - Each key is taken once; a later line with the same key name is content
 *     (e.g. a YAML "path:" inside a replacement).
 *   - Order matters: after "search:" only replace/limit/create can start;
 *     after a body ("replace:" / "content:") only limit/create can.
 *   - "limit" / "create" are keys only when their value is valid (int / bool).
 *   - " | " is a field separator ONLY in batch lines, and only when the next
 *     token is a known key. Elsewhere it is code (TS unions, pipes, bit-or).
 */
class EditRequestParser
{
    /** @var list<string> */
    public const KEYS = ['path', 'search', 'replace', 'limit', 'create', 'content', 'text', 'code', 'data'];

    /** @var list<string> */
    private const BATCH_KEYS = ['path', 'search', 'replace', 'limit', 'create'];

    public function isUnifiedDiff(string $content): bool
    {
        return (bool) preg_match('/^--- .+\n\+\+\+ .+\n@@/m', $this->normalizeNewlines($content));
    }

    /**
     * Looser check used as a fallback: hunk header plus +/- lines, no key-value keys.
     */
    public function looksLikeDiff(string $content): bool
    {
        $content = $this->normalizeNewlines($content);

        return preg_match('/^@@ /m', $content) === 1
            && preg_match('/^[+-]/m', $content) === 1
            && !isset($this->parseKeyValue($content)['path']);
    }

    /**
     * @return array<string, string>
     */
    public function parseKeyValue(string $content): array
    {
        $pattern = '/^(' . implode('|', self::KEYS) . '):[ \t]?(.*)$/';

        $result     = [];
        $currentKey = null;
        $buffer     = [];

        foreach (explode("\n", $this->normalizeNewlines($content)) as $line) {
            if (preg_match($pattern, $line, $m) && $this->acceptsKey($m[1], $m[2], $result, $currentKey)) {
                if ($currentKey !== null) {
                    $result[$currentKey] = implode("\n", $buffer);
                }
                $currentKey = $m[1];
                $buffer     = [$m[2]];
                continue;
            }

            if ($currentKey !== null) {
                $buffer[] = $line;
            }
        }

        if ($currentKey !== null) {
            $result[$currentKey] = implode("\n", $buffer);
        }

        return array_map('trim', $result);
    }

    /**
     * @return list<array{index: int, path: string, search: ?string, replace: string, limit?: int, create?: bool}>
     */
    public function parseBatch(string $content): array
    {
        $operations = [];
        $splitter   = '/\s+\|\s+(?=(?:' . implode('|', self::BATCH_KEYS) . '):)/';

        foreach (explode("\n", trim($this->normalizeNewlines($content))) as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            // Strip numbering: "1." / "1)" / "[1]"
            $line = preg_replace('/^(\d+[.)]\s*|\[\d+\]\s*)/', '', $line);

            $params = $this->parseKeyValue(implode("\n", preg_split($splitter, $line)));

            if (!isset($params['path'], $params['replace']) || $params['path'] === '') {
                continue;
            }

            $op = [
                'index'   => count($operations) + 1,
                'path'    => $params['path'],
                'search'  => ($params['search'] ?? '') === '' ? null : $params['search'],
                'replace' => $params['replace'],
            ];

            if (isset($params['limit'])) {
                $op['limit'] = (int) $params['limit'];
            }

            if (isset($params['create'])) {
                $op['create'] = filter_var($params['create'], FILTER_VALIDATE_BOOLEAN);
            }

            $operations[] = $op;
        }

        return $operations;
    }

    /**
     * @param array<string, string> $seen
     */
    private function acceptsKey(string $key, string $value, array $seen, ?string $currentKey): bool
    {
        if (isset($seen[$key]) || $key === $currentKey) {
            return false;
        }

        // Once a body has started, only keys that may legally follow it are keys;
        // anything else ("data:", "content:", "path:" ...) is part of the body.
        $started = array_keys($seen);
        if ($currentKey !== null) {
            $started[] = $currentKey;
        }

        $inBody   = (bool) array_intersect($started, ['replace', 'content', 'text', 'code', 'data']);
        $inSearch = in_array('search', $started, true);

        if ($inBody && !in_array($key, ['limit', 'create'], true)) {
            return false;
        }

        if ($inSearch && !in_array($key, ['replace', 'limit', 'create'], true)) {
            return false;
        }

        return match ($key) {
            'limit'  => preg_match('/^\s*\d+\s*$/', $value) === 1,
            'create' => filter_var(trim($value), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== null,
            default  => true,
        };
    }

    private function normalizeNewlines(string $content): string
    {
        return str_replace("\r\n", "\n", $content);
    }
}
