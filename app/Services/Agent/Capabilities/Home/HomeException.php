<?php

namespace App\Services\Agent\Capabilities\Home;

/**
 * A home hub call that did not give an answer. The message is safe to show:
 * no address, no token.
 */
class HomeException extends \RuntimeException
{
    /** Not configured: no URL or token. */
    public const NOT_CONFIGURED = 'not_configured';
    /** Network: refused, timed out, DNS. */
    public const UNREACHABLE    = 'unreachable';
    /** The hub refused the token. */
    public const AUTH           = 'auth';
    /** No such entity (or the endpoint is missing, e.g. no recorder). */
    public const NOT_FOUND      = 'not_found';
    /** Any other HTTP error. */
    public const HTTP           = 'http';
    /** The hub answered, but not with what was asked for. */
    public const BAD_RESPONSE   = 'bad_response';
    /** The request itself is wrong: unknown alias, turning disabled, bad span. */
    public const USAGE          = 'usage';

    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?int $status = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
