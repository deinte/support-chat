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
            return $this->post($message);
        } catch (SlackException $exception) {
            // Without chat:write.customize the message still goes out, as the bot.
            if ($as === null || $exception->error !== 'missing_scope') {
                throw $exception;
            }

            if (Cache::add('support-chat:slack-no-customize', true, now()->addDay())) {
                Log::notice('Support chat: add the chat:write.customize bot scope to show who wrote each message in Slack');
            }

            return $this->post($message->withoutIdentity());
        }
    }

    /**
     * A bot that was never invited (or was removed from) the channel joins it and
     * posts again, so the chat keeps working without anyone running /invite. That
     * needs the channels:join scope and a public channel; otherwise the original
     * `not_in_channel` stands.
     */
    private function post(PostMessageData $message): SlackMessageRef
    {
        try {
            return $this->call(fn () => $this->slack->chat()->postMessage($message));
        } catch (SlackException $exception) {
            if ($exception->error !== 'not_in_channel' || ! $this->join($message->channel)) {
                throw $exception;
            }

            return $this->call(fn () => $this->slack->chat()->postMessage($message));
        }
    }

    private function join(string $channel): bool
    {
        try {
            $this->call(fn () => $this->slack->conversations()->join($channel));
        } catch (SlackException $exception) {
            Log::warning('Support chat: the bot is not in the Slack channel and could not join it; invite it with /invite', [
                'channel' => $channel,
                'error' => $exception->error,
            ]);

            return false;
        }

        Log::notice('Support chat: the bot joined the Slack channel it was not in', ['channel' => $channel]);

        return true;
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

    public function removeReaction(string $channel, string $timestamp, string $emoji): void
    {
        try {
            $this->call(fn () => $this->slack->reactions()->remove($channel, $timestamp, $emoji));
        } catch (SlackException $exception) {
            if ($exception->error !== 'no_reaction') {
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
