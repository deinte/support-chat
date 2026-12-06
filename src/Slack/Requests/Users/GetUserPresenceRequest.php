<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack\Requests\Users;

use Deinte\SupportChat\Enums\SlackPresence;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class GetUserPresenceRequest extends Request
{
    protected Method $method = Method::GET;

    public function __construct(protected string $userId) {}

    public function resolveEndpoint(): string
    {
        return '/users.getPresence';
    }

    /** @return array<string, string> */
    protected function defaultQuery(): array
    {
        return ['user' => $this->userId];
    }

    public function createDtoFromResponse(Response $response): SlackPresence
    {
        return SlackPresence::fromSlack($response->json('presence'));
    }
}
