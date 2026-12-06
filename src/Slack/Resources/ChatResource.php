<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack\Resources;

use Deinte\SupportChat\Data\SlackMessageRef;
use Deinte\SupportChat\Slack\Data\PostMessageData;
use Deinte\SupportChat\Slack\Requests\Chat\PostMessageRequest;
use Deinte\SupportChat\Slack\SlackConnector;
use Saloon\Http\BaseResource;

/** @property SlackConnector $connector */
class ChatResource extends BaseResource
{
    public function postMessage(PostMessageData $message): SlackMessageRef
    {
        return $this->connector->send(new PostMessageRequest($message))->dto();
    }
}
