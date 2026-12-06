<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Slack;

use Closure;
use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Data\SlackMessageRef;
use Deinte\SupportChat\Enums\SlackPresence;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Slack\Data\PostMessageData;
use Deinte\SupportChat\Slack\Data\SlackIdentity;
use Deinte\SupportChat\Slack\Data\SlackUser;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Saloon\Exceptions\Request\FatalRequestException;

/**
 * The default SlackClient: the Slack Web API through {@see SlackConnector}.
 * Slack being unreachable or too slow (`slack.timeout`) becomes a
 * SlackException `timeout`, like every other failure.
 */
final class HttpSlackClient implements SlackClient
{
    public function __construct(private readonly SlackConnector $slack) {}

    public function postMessage(string $channel, string $text, array $blocks = [], ?string $threadTs = null, ?SlackIdentity $as = null): SlackMessageRef
    {
        $message = new PostMessageData($channel, $text, $blocks, $threadTs, $as);

        try {
            return $this->call(fn () => $this->slack->chat()->postMessage($message));
        } catch (SlackException $exception) {
            // Without chat:write.customize the message still goes out, as the bot.
            if ($as === null || $exception->error !== 'missing_scope') {
                throw $exception;
            }

            if (Cache::add('support-chat:slack-no-customize', true, now()->addDay())) {
                Log::notice('Support chat: add the chat:write.customize bot scope to show who wrote each message in Slack');
            }

            return $this->call(fn () => $this->slack->chat()->postMessage($message->withoutIdentity()));
        }
    }

    public function addReaction(string $channel, string $timestamp, string $emoji): void
    {
        try {
            $this->call(fn () => $this->slack->reactions()->add($channel, $timestamp, $emoji));
        } catch (SlackException $exception) {
            if ($exception->error !== 'already_reacted') {
                throw $exception;
            }
        }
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
