<?php

namespace App\Services\Agent\Capabilities\Home\DTO;

/**
 * "The human knows." An alert stays true and visible, only quieter, until
 * $until — and is cleared by itself as soon as the problem is gone, so a new
 * problem on the same alias is never pre-silenced.
 */
final class Ack
{
    public function __construct(
        public readonly string $alias,
        public readonly \DateTimeImmutable $until,
        public readonly string $note = '',
        public readonly ?\DateTimeImmutable $at = null,
    ) {
    }
}
