<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Contracts;

use Deinte\SupportChat\Data\SlackMessageRef;
use Deinte\SupportChat\Enums\SlackPresence;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Slack\Data\SlackUser;

interface SlackClient
{
    /**
     * @param  array<int, array<string, mixed>>  $blocks
     *
     * @throws SlackException
     */
    public function postMessage(string $channel, string $text, array $blocks = [], ?string $threadTs = null): SlackMessageRef;

    /**
     * Needs the users:read bot scope.
     *
     * @throws SlackException
     */
    public function presence(string $userId): SlackPresence;

    /**
     * Name and profile picture from users.info (needs the users:read bot scope).
     *
     * @throws SlackException
     */
    public function userInfo(string $userId): SlackUser;
}
