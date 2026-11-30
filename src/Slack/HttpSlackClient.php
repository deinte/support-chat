<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack;

use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Data\SlackMessageRef;
use Deinte\SupportChat\Exceptions\SlackException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

final class HttpSlackClient implements SlackClient
{
    private const BASE_URL = 'https://slack.com/api/';

    public function postMessage(string $channel, string $text, array $blocks = [], ?string $threadTs = null): SlackMessageRef
    {
        $data = $this->call(fn (PendingRequest $http) => $http->asJson()->post('chat.postMessage', array_filter([
            'channel' => $channel,
            'text' => $text,
            'blocks' => $blocks,
            'thread_ts' => $threadTs,
            'unfurl_links' => false,
            'unfurl_media' => false,
        ], fn ($value) => $value !== null && $value !== [])));

        if (! is_string($data['ts'] ?? null)) {
            throw new SlackException('invalid_response');
        }

        return new SlackMessageRef((string) ($data['channel'] ?? $channel), $data['ts']);
    }

    public function presence(string $userId): string
    {
        $data = $this->call(fn (PendingRequest $http) => $http->get('users.getPresence', ['user' => $userId]));

        return ($data['presence'] ?? null) === 'active' ? 'active' : 'away';
    }

    public function userInfo(string $userId): array
    {
        $data = $this->call(fn (PendingRequest $http) => $http->get('users.info', ['user' => $userId]));

        return is_array($data['user'] ?? null) ? $data['user'] : [];
    }

    /**
     * @param  callable(PendingRequest): Response  $request
     * @return array<string, mixed>
     */
    private function call(callable $request): array
    {
        $timeout = max(1, (int) config('support-chat.slack.timeout', 5));

        $http = Http::baseUrl(self::BASE_URL)
            ->withToken((string) config('support-chat.slack.bot_token'))
            ->acceptJson()
            ->connectTimeout($timeout)
            ->timeout($timeout);

        try {
            $response = $request($http);
        } catch (ConnectionException) {
            throw new SlackException('timeout');
        }

        if (! $response->successful()) {
            throw new SlackException('http_'.$response->status());
        }

        $data = $response->json();

        if (! is_array($data) || ($data['ok'] ?? false) !== true) {
            throw new SlackException(is_array($data) && is_string($data['error'] ?? null) ? $data['error'] : 'invalid_response');
        }

        return $data;
    }
}
