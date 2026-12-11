<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Contracts;

use Deinte\SupportChat\Data\SlackMessageRef;
use Deinte\SupportChat\Enums\SlackPresence;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Slack\Data\SlackIdentity;
use Deinte\SupportChat\Slack\Data\SlackUser;

interface SlackClient
{
    /**
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  SlackIdentity|null  $as  post under this name and icon instead of the bot's
     *
     * @throws SlackException
     */
    public function postMessage(string $channel, string $text, array $blocks = [], ?string $threadTs = null, ?SlackIdentity $as = null): SlackMessageRef;

    /**
     * React on a message (needs the reactions:write bot scope); reacting twice
     * with the same emoji is not an error.
     *
     * @throws SlackException
     */
    public function addReaction(string $channel, string $timestamp, string $emoji): void;

    /**
     * Take the bot's own reaction off a message (reactions:write); removing one
     * that is not there is not an error.
     *
     * @throws SlackException
     */
    public function removeReaction(string $channel, string $timestamp, string $emoji): void;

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
