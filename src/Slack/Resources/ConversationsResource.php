<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack\Resources;

use Deinte\SupportChat\Slack\Requests\Conversations\JoinConversationRequest;
use Deinte\SupportChat\Slack\SlackConnector;
use Saloon\Http\BaseResource;

/** @property SlackConnector $connector */
class ConversationsResource extends BaseResource
{
    /** Needs the channels:join bot scope; works for public channels only. */
    public function join(string $channel): void
    {
        $this->connector->send(new JoinConversationRequest($channel));
    }
}
