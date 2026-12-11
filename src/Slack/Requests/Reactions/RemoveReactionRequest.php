<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack\Requests\Reactions;

use Saloon\Contracts\Body\HasBody;
use Saloon\Enums\Method;
use Saloon\Http\Request;
use Saloon\Traits\Body\HasJsonBody;

class RemoveReactionRequest extends Request implements HasBody
{
    use HasJsonBody;

    protected Method $method = Method::POST;

    public function __construct(
        protected string $channel,
        protected string $timestamp,
        protected string $name,
    ) {}

    public function resolveEndpoint(): string
    {
        return '/reactions.remove';
    }

    /** @return array<string, string> */
    protected function defaultBody(): array
    {
        return ['channel' => $this->channel, 'timestamp' => $this->timestamp, 'name' => $this->name];
    }
}
