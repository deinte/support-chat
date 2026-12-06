<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack;

use Closure;
use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Data\SlackMessageRef;
use Deinte\SupportChat\Enums\SlackPresence;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Slack\Data\PostMessageData;
use Deinte\SupportChat\Slack\Data\SlackUser;
use Saloon\Exceptions\Request\FatalRequestException;

/**
 * The default SlackClient: the Slack Web API through {@see SlackConnector}.
 * Slack being unreachable or too slow (`slack.timeout`) becomes a
 * SlackException `timeout`, like every other failure.
 */
final class HttpSlackClient implements SlackClient
{
    public function __construct(private readonly SlackConnector $slack) {}

    public function postMessage(string $channel, string $text, array $blocks = [], ?string $threadTs = null): SlackMessageRef
    {
        return $this->call(fn () => $this->slack->chat()->postMessage(new PostMessageData($channel, $text, $blocks, $threadTs)));
    }

    public function presence(string $userId): SlackPresence
    {
        return $this->call(fn () => $this->slack->users()->presence($userId));
    }

    public function userInfo(string $userId): SlackUser
    {
        return $this->call(fn () => $this->slack->users()->info($userId));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $request
     * @return T
     */
    private function call(Closure $request): mixed
    {
        try {
            return $request();
        } catch (FatalRequestException) {
            throw SlackException::timeout();
        }
    }
}
