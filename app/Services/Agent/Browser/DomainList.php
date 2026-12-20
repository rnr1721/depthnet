<?php

namespace App\Services\Agent\Browser;

/**
 * Domain list as an operator writes it in the preset config.
 *
 * Entries are normalised ("https://*.Example.com/path" → "example.com") and
 * match the domain and its subdomains: "google.com" covers www.google.com
 * but not evilgoogle.com. The browser-service applies the same rules
 * (browser-service/netguard.js) on every navigation; this copy only lets
 * the plugin fail fast with a clear message before a page is opened.
 */
final class DomainList
{
    /**
     * @return string[]
     */
    public static function parse(string $raw): array
    {
        $entries = preg_split('/[\s,;]+/', $raw) ?: [];

        return array_values(array_unique(array_filter(array_map([self::class, 'normalise'], $entries))));
    }

    public static function normalise(string $entry): string
    {
        $d = strtolower(trim($entry));
        $d = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $d);
        $d = (string) preg_replace('#[/?\#].*$#', '', $d);
        $d = (string) preg_replace('#:\d+$#', '', $d);

        return (string) preg_replace('#^\*?\.#', '', $d);
    }

    /**
     * @param string[] $domains already normalised
     */
    public static function matches(string $host, array $domains): bool
    {
        $host = rtrim(strtolower($host), '.');
        if ($host === '') {
            return false;
        }

        foreach ($domains as $d) {
            if ($d !== '' && ($host === $d || str_ends_with($host, '.' . $d))) {
                return true;
            }
        }

        return false;
    }
}
