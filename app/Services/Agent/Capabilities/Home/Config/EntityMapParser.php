<?php

namespace App\Services\Agent\Capabilities\Home\Config;

use App\Services\Agent\Capabilities\Home\DTO\EntityRef;

/**
 * Parses the operator's mapping, one entity per line:
 *
 *   alias=domain.object_id
 *   alias=domain.object_id | off_label/on_label
 *   alias=domain.object_id | covers=what this camera sees, comma-separated
 *
 * Lines starting with # and blank lines are ignored. Aliases are lowercased.
 * Pure: no framework, no I/O.
 */
final class EntityMapParser
{
    private const LINE   = '#^(?<alias>[^=,|\#][^=,|]*?)\s*=\s*(?<entity>[a-z_]+\.[a-z0-9_]+)\s*(?<hints>\|.*)?$#i';
    private const LABELS = '#^(?<off>[^/=]+?)\s*/\s*(?<on>[^/=]+)$#';
    private const COVERS = '#^covers\s*=\s*(?<covers>.+)$#i';

    public function parse(string $raw): EntityMapResult
    {
        $refs   = [];
        $errors = [];

        foreach (preg_split('/\r\n|\r|\n/', $raw) ?: [] as $n => $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (!preg_match(self::LINE, $line, $m)) {
                $errors[] = sprintf('line %d: expected alias=domain.entity, got "%s"', $n + 1, $line);
                continue;
            }

            $alias = mb_strtolower(trim($m['alias']));
            if (isset($refs[$alias])) {
                $errors[] = sprintf('line %d: alias "%s" is used twice', $n + 1, $alias);
                continue;
            }

            $off = $on = $covers = null;
            foreach (array_filter(array_map('trim', explode('|', $m['hints'] ?? ''))) as $hint) {
                if (preg_match(self::COVERS, $hint, $h)) {
                    $covers = trim($h['covers']);
                } elseif (preg_match(self::LABELS, $hint, $h)) {
                    [$off, $on] = [trim($h['off']), trim($h['on'])];
                } else {
                    $errors[] = sprintf('line %d: unknown hint "%s" (expected off/on or covers=…)', $n + 1, $hint);
                }
            }

            $refs[$alias] = new EntityRef($alias, strtolower($m['entity']), $off, $on, $covers);
        }

        return new EntityMapResult($refs, $errors);
    }
}
