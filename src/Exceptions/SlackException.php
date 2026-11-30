<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Exceptions;

use RuntimeException;

final class SlackException extends RuntimeException
{
    /** @param  string  $error  Slack's error code, or `timeout` / `connection_failed` / `http_{status}` */
    public function __construct(public readonly string $error)
    {
        parent::__construct("Slack API error: {$error}");
    }
}
