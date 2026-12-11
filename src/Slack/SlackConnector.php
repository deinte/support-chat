<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack;

use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Slack\Resources\ChatResource;
use Deinte\SupportChat\Slack\Resources\ConversationsResource;
use Deinte\SupportChat\Slack\Resources\ReactionsResource;
use Deinte\SupportChat\Slack\Resources\UsersResource;
use JsonException;
use Saloon\Http\Auth\TokenAuthenticator;
use Saloon\Http\Connector;
use Saloon\Http\Response;
use Saloon\Traits\Plugins\AcceptsJson;
use Saloon\Traits\Plugins\AlwaysThrowOnErrors;
use Saloon\Traits\Plugins\HasTimeout;
use Throwable;

/**
 * The Slack Web API, as far as the support chat uses it. Slack answers most
 * errors with HTTP 200 and `"ok": false`; those count as failed requests too,
 * so every failure surfaces as a SlackException carrying Slack's error code.
 */
class SlackConnector extends Connector
{
    use AcceptsJson;
    use AlwaysThrowOnErrors;
    use HasTimeout;

    protected int $connectTimeout;

    protected int $requestTimeout;

    public function __construct(
        protected string $botToken,
        int $timeoutInSeconds = 5,
    ) {
        $this->connectTimeout = max(1, $timeoutInSeconds);
        $this->requestTimeout = max(1, $timeoutInSeconds);
    }

    public static function fromConfig(): self
    {
        return new self(
            botToken: (string) config('support-chat.slack.bot_token'),
            timeoutInSeconds: (int) config('support-chat.slack.timeout', 5),
        );
    }

    public function resolveBaseUrl(): string
    {
        return 'https://slack.com/api';
    }

    protected function defaultAuth(): TokenAuthenticator
    {
        return new TokenAuthenticator($this->botToken);
    }

    public function chat(): ChatResource
    {
        return new ChatResource($this);
    }

    public function conversations(): ConversationsResource
    {
        return new ConversationsResource($this);
    }

    public function reactions(): ReactionsResource
    {
        return new ReactionsResource($this);
    }

    public function users(): UsersResource
    {
        return new UsersResource($this);
    }

    /** Response::failed() asks this method, so the status is read directly here. */
    public function hasRequestFailed(Response $response): ?bool
    {
        if ($response->status() >= 400) {
            return true;
        }

        return $this->envelope($response)['ok'] !== true;
    }

    public function getRequestException(Response $response, ?Throwable $senderException): ?Throwable
    {
        if ($response->status() >= 400) {
            return SlackException::httpStatus($response->status());
        }

        $error = $this->envelope($response)['error'];

        return new SlackException(is_string($error) && $error !== '' ? $error : 'invalid_response');
    }

    /**
     * Slack's `ok` and `error`, or nothing when the body is not JSON.
     *
     * @return array{ok: mixed, error: mixed}
     */
    protected function envelope(Response $response): array
    {
        try {
            $data = $response->json();
        } catch (JsonException) {
            return ['ok' => null, 'error' => null];
        }

        return ['ok' => $data['ok'] ?? null, 'error' => $data['error'] ?? null];
    }
}
