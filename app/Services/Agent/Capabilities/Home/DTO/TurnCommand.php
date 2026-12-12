<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

/**
 * Where to turn a camera:
 *   "left 0.5" / "right" / "up 1s"   a bounded nudge (default 0.5 s)
 *   "home"                            the guard position
 *   anything else                     a saved position, by name
 */
final class TurnCommand
{
    public const NUDGE  = 'nudge';
    public const HOME   = 'home';
    public const PRESET = 'preset';

    public const DEFAULT_SECONDS = 0.5;
    public const MIN_SECONDS     = 0.2;

    private function __construct(
        public readonly string $kind,
        public readonly ?string $direction = null,
        public readonly float $seconds = 0.0,
        public readonly ?string $preset = null,
    ) {
    }

    public static function parse(string $text, float $maxSeconds): ?self
    {
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        if (preg_match('/^(left|right|up|down)(?:\s+([\d.,]+)\s*s?)?$/i', $text, $m)) {
            $seconds = isset($m[2]) ? (float) str_replace(',', '.', $m[2]) : self::DEFAULT_SECONDS;

            return new self(self::NUDGE, strtolower($m[1]), max(self::MIN_SECONDS, min($maxSeconds, $seconds)));
        }

        if (mb_strtolower($text) === 'home') {
            return new self(self::HOME);
        }

        return new self(self::PRESET, preset: $text);
    }
}
