<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Contracts;

interface StaffNameResolver
{
    /**
     * Display name of the Slack user who wrote a staff reply, or null when it
     * is unknown. Must not throw: a reply is stored whether or not this works.
     */
    public function name(string $slackUserId): ?string;

    /**
     * Profile picture URL of that Slack user, or null when it is unknown.
     * Must not throw either.
     */
    public function avatar(string $slackUserId): ?string;
}
