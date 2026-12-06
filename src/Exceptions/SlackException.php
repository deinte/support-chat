<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Exceptions;

use RuntimeException;

final class SlackException extends RuntimeException
{
    /** @param  string  $error  Slack's error code, or `timeout` / `http_{status}` / `invalid_response` */
    public function __construct(public readonly string $error)
    {
        parent::__construct("Slack API error: {$error}");
    }

    public static function timeout(): self
    {
        return new self('timeout');
    }

    public static function httpStatus(int $status): self
    {
        return new self("http_{$status}");
    }
}
