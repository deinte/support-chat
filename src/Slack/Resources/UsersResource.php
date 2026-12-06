<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack\Resources;

use Deinte\SupportChat\Enums\SlackPresence;
use Deinte\SupportChat\Slack\Data\SlackUser;
use Deinte\SupportChat\Slack\Requests\Users\GetUserInfoRequest;
use Deinte\SupportChat\Slack\Requests\Users\GetUserPresenceRequest;
use Deinte\SupportChat\Slack\SlackConnector;
use Saloon\Http\BaseResource;

/** @property SlackConnector $connector */
class UsersResource extends BaseResource
{
    /** Needs the users:read bot scope. */
    public function presence(string $userId): SlackPresence
    {
        return $this->connector->send(new GetUserPresenceRequest($userId))->dto();
    }

    /** Needs the users:read bot scope. */
    public function info(string $userId): SlackUser
    {
        return $this->connector->send(new GetUserInfoRequest($userId))->dto();
    }
}
