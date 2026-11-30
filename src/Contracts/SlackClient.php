<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Contracts;

use Deinte\SupportChat\Data\SlackMessageRef;
use Deinte\SupportChat\Exceptions\SlackException;

interface SlackClient
{
    /**
     * @param  array<int, array<string, mixed>>  $blocks
     *
     * @throws SlackException
     */
    public function postMessage(string $channel, string $text, array $blocks = [], ?string $threadTs = null): SlackMessageRef;

    /**
     * @return string 'active' | 'away'
     *
     * @throws SlackException
     */
    public function presence(string $userId): string;

    /**
     * The `user` object of users.info (needs the users:read bot scope).
     *
     * @return array<string, mixed>
     *
     * @throws SlackException
     */
    public function userInfo(string $userId): array;
}
