<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack\Resources;

use Deinte\SupportChat\Slack\Requests\Reactions\AddReactionRequest;
use Deinte\SupportChat\Slack\Requests\Reactions\RemoveReactionRequest;
use Deinte\SupportChat\Slack\SlackConnector;
use Saloon\Http\BaseResource;

/** @property SlackConnector $connector */
class ReactionsResource extends BaseResource
{
    /** Needs the reactions:write bot scope. `name` is an emoji name without colons. */
    public function add(string $channel, string $timestamp, string $name): void
    {
        $this->connector->send(new AddReactionRequest($channel, $timestamp, $name));
    }

    /** Needs the reactions:write bot scope. Only removes the bot's own reaction. */
    public function remove(string $channel, string $timestamp, string $name): void
    {
        $this->connector->send(new RemoveReactionRequest($channel, $timestamp, $name));
    }
}
