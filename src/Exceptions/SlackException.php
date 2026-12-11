<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Exceptions;

use RuntimeException;

use function in_array;

final class SlackException extends RuntimeException
{
    /** @param  string  $error  Slack's error code, or `timeout` / `http_{status}` / `invalid_response` */
    public function __construct(public readonly string $error)
    {
        parent::__construct("Slack API error: {$error}");
    }

    /**
     * Errors only a change to the Slack app, its token or the channel fixes: retrying
     * cannot help, so they are reported instead of only logged.
     */
    public function isSetupProblem(): bool
    {
        return in_array($this->error, [
            'not_in_channel',
            'channel_not_found',
            'is_archived',
            'invalid_auth',
            'not_authed',
            'account_inactive',
            'token_revoked',
            'token_expired',
            'missing_scope',
            'no_permission',
            'not_allowed_token_type',
            'team_access_not_granted',
            'ekm_access_denied',
            'org_login_required',
            'restricted_action',
        ], true);
    }

    /** @return array{slack_error: string} */
    public function context(): array
    {
        return ['slack_error' => $this->error];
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
