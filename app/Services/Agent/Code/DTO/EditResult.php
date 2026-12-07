<?php

namespace App\Services\Agent\Code\DTO;

/**
 * Outcome of a file-changing operation in the sandbox.
 */
final class EditResult
{
    public const UPDATED   = 'updated';
    public const CREATED   = 'created';
    public const NO_CHANGE = 'no_change';
    public const AMBIGUOUS = 'ambiguous';
    public const ERROR     = 'error';

    public function __construct(
        public readonly string $status,
        public readonly string $message,
        public readonly ?string $diff = null,
    ) {
    }

    public static function updated(string $message, ?string $diff = null): self
    {
        return new self(self::UPDATED, $message, $diff);
    }

    public static function created(string $message): self
    {
        return new self(self::CREATED, $message);
    }

    public static function noChange(string $message = 'No changes (content identical after replace).'): self
    {
        return new self(self::NO_CHANGE, $message);
    }

    public static function ambiguous(string $message): self
    {
        return new self(self::AMBIGUOUS, $message);
    }

    public static function error(string $message): self
    {
        return new self(self::ERROR, $message);
    }

    public function isSuccess(): bool
    {
        return $this->status === self::UPDATED || $this->status === self::CREATED;
    }

    /**
     * Text shown to the agent.
     */
    public function toText(): string
    {
        return match ($this->status) {
            self::UPDATED   => $this->diff !== null
                ? $this->message . "\n\nDiff:\n" . $this->diff
                : $this->message,
            self::AMBIGUOUS => 'Warning: ' . $this->message,
            self::ERROR     => 'Error: ' . $this->message,
            default         => $this->message,
        };
    }
}
