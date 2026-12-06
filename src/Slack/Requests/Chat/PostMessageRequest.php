<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack\Requests\Chat;

use Deinte\SupportChat\Data\SlackMessageRef;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Slack\Data\PostMessageData;
use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Http\Response;
use Saloon\Traits\Body\HasJsonBody;

class PostMessageRequest extends Request implements HasBody
{
    use HasJsonBody;

    protected Method $method = Method::POST;

    public function __construct(protected PostMessageData $message) {}

    public function resolveEndpoint(): string
    {
        return '/chat.postMessage';
    }

    /** @return array<string, mixed> */
    protected function defaultBody(): array
    {
        return $this->message->toArray();
    }

    public function createDtoFromResponse(Response $response): SlackMessageRef
    {
        $ts = $response->json('ts');

        if (! is_string($ts) || $ts === '') {
            throw new SlackException('invalid_response');
        }

        $channel = $response->json('channel');

        return new SlackMessageRef(is_string($channel) && $channel !== '' ? $channel : $this->message->channel, $ts);
    }
}
