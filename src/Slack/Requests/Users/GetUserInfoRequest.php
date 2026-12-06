<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack\Requests\Users;

use Deinte\SupportChat\Slack\Data\SlackUser;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;

class GetUserInfoRequest extends Request
{
    protected Method $method = Method::GET;

    public function __construct(protected string $userId) {}

    public function resolveEndpoint(): string
    {
        return '/users.info';
    }

    /** @return array<string, string> */
    protected function defaultQuery(): array
    {
        return ['user' => $this->userId];
    }

    public function createDtoFromResponse(Response $response): SlackUser
    {
        $user = $response->json('user');

        return SlackUser::fromArray(is_array($user) ? $user : ['id' => $this->userId]);
    }
}
