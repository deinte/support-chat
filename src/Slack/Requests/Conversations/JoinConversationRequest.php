<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack\Requests\Conversations;

use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;

class JoinConversationRequest extends Request implements HasBody
{
    use HasJsonBody;

    protected Method $method = Method::POST;

    public function __construct(
        protected string $channel,
    ) {}

    public function resolveEndpoint(): string
    {
        return '/conversations.join';
    }

    /** @return array<string, string> */
    protected function defaultBody(): array
    {
        return ['channel' => $this->channel];
    }
}
