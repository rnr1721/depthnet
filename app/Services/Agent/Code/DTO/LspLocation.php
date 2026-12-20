<?php

namespace App\Services\Agent\Code\DTO;

/**
 * A location in source code (file + position).
 *
 * Used for references, definitions, symbols, etc.
 */
final readonly class LspLocation
{
    /**
     * @param  string $file    Absolute path to the file
     * @param  int    $line    Line number (0-based from LSP, 1-based displayed)
     * @param  int    $col     Column number (0-based)
     * @param  string $context Optional surrounding code for context
     */
    public function __construct(
        public string $file,
        public int $line = 0,
        public int $col = 0,
        public string $context = '',
        public int $kind = 0,
        public int $containerKind = 0,
    ) {
    }

    /** LSP SymbolKind values worth naming in an outline. */
    private const KINDS = [
        2 => 'module', 3 => 'namespace', 4 => 'package', 5 => 'class', 6 => 'method',
        7 => 'property', 8 => 'field', 9 => 'constructor', 10 => 'enum', 11 => 'interface',
        12 => 'function', 13 => 'variable', 14 => 'constant', 22 => 'enum member',
        23 => 'struct', 26 => 'type parameter',
    ];

    public function kindName(): string
    {
        return self::KINDS[$this->kind] ?? '';
    }

    /**
     * A parameter or local: a variable/constant whose container is a
     * function, method or constructor. Needs a runner that reports
     * containers; with an older one nothing counts as local.
     */
    public function isLocal(): bool
    {
        return in_array($this->kind, [13, 14], true)
            && in_array($this->containerKind, [6, 9, 12], true);
    }

    /**
     * Human-readable position string.
     */
    public function position(): string
    {
        if ($this->line === 0) {
            return $this->file;
        }

        $pos = $this->file . ':' . $this->line;
        if ($this->col > 0) {
            $pos .= ':' . $this->col;
        }

        return $pos;
    }
}
