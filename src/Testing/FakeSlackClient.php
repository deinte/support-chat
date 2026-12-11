<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Testing;

use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Data\SlackMessageRef;
use Deinte\SupportChat\Enums\SlackPresence;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Slack\Data\SlackIdentity;
use Deinte\SupportChat\Slack\Data\SlackUser;
use PHPUnit\Framework\Assert;

/**
 * In-memory Slack for tests. `FakeSlackClient::install()` binds it.
 */
final class FakeSlackClient implements SlackClient
{
    /** @var array<int, array{channel: string, text: string, blocks: array<int, array<string, mixed>>, thread_ts: string|null, ts: string, as: SlackIdentity|null}> */
    public array $posts = [];

    /** @var array<int, array{channel: string, ts: string, emoji: string}> */
    public array $reactions = [];

    /** @var array<string, string> user id => 'active' | 'away' */
    public array $presence = [];

    public int $presenceCalls = 0;

    /** @var array<string, array<string, mixed>> user id => users.info `user` object; others answer user_not_found */
    public array $users = [];

    public int $userInfoCalls = 0;

    private ?string $failure = null;

    private int $sequence = 0;

    public static function install(): self
    {
        $fake = new self;
        app()->instance(SlackClient::class, $fake);

        return $fake;
    }

    /** Every following call throws a SlackException with this error code. */
    public function failWith(string $error = 'channel_not_found'): self
    {
        $this->failure = $error;

        return $this;
    }

    public function recover(): self
    {
        $this->failure = null;

        return $this;
    }

    public function postMessage(string $channel, string $text, array $blocks = [], ?string $threadTs = null, ?SlackIdentity $as = null): SlackMessageRef
    {
        if ($this->failure !== null) {
            throw new SlackException($this->failure);
        }

        $this->sequence++;
        $ts = sprintf('17%08d.%06d', $this->sequence, $this->sequence);

        $this->posts[] = ['channel' => $channel, 'text' => $text, 'blocks' => $blocks, 'thread_ts' => $threadTs, 'ts' => $ts, 'as' => $as];

        return new SlackMessageRef($channel, $ts);
    }

    public function addReaction(string $channel, string $timestamp, string $emoji): void
    {
        if ($this->failure !== null) {
            throw new SlackException($this->failure);
        }

        $this->reactions[] = ['channel' => $channel, 'ts' => $timestamp, 'emoji' => $emoji];
    }

    public function removeReaction(string $channel, string $timestamp, string $emoji): void
    {
        if ($this->failure !== null) {
            throw new SlackException($this->failure);
        }

        $this->reactions = array_values(array_filter(
            $this->reactions,
            fn (array $reaction) => ! ($reaction['channel'] === $channel && $reaction['ts'] === $timestamp && $reaction['emoji'] === $emoji),
        ));
    }

    /** @return array<int, string> emoji names on one message, in order */
    public function reactionsOn(string $timestamp): array
    {
        return array_values(array_map(
            fn (array $reaction): string => $reaction['emoji'],
            array_filter($this->reactions, fn (array $reaction): bool => $reaction['ts'] === $timestamp),
        ));
    }

    public function presence(string $userId): SlackPresence
    {
        $this->presenceCalls++;

        if ($this->failure !== null) {
            throw new SlackException($this->failure);
        }

        return SlackPresence::fromSlack($this->presence[$userId] ?? 'away');
    }

    public function userInfo(string $userId): SlackUser
    {
        $this->userInfoCalls++;

        if ($this->failure !== null) {
            throw new SlackException($this->failure);
        }

        $user = $this->users[$userId] ?? throw new SlackException('user_not_found');

        return SlackUser::fromArray(['id' => $userId, ...$user]);
    }

    /** @return array<int, array{channel: string, text: string, blocks: array<int, array<string, mixed>>, thread_ts: string|null, ts: string, as: SlackIdentity|null}> */
    public function threadStarters(): array
    {
        return array_values(array_filter($this->posts, fn (array $post) => $post['thread_ts'] === null));
    }

    /** @return array<int, array{channel: string, text: string, blocks: array<int, array<string, mixed>>, thread_ts: string|null, ts: string, as: SlackIdentity|null}> */
    public function repliesIn(string $threadTs): array
    {
        return array_values(array_filter($this->posts, fn (array $post) => $post['thread_ts'] === $threadTs));
    }

    /** @param  (callable(array{channel: string, text: string, blocks: array<int, array<string, mixed>>, thread_ts: string|null, ts: string, as: SlackIdentity|null}): bool)|null  $callback */
    public function assertThreadStarted(?callable $callback = null): void
    {
        $matching = array_filter($this->threadStarters(), fn (array $post) => $callback === null || $callback($post));

        Assert::assertNotEmpty($matching, 'No matching Slack thread was started.');
    }

    /** @param  (callable(array{channel: string, text: string, blocks: array<int, array<string, mixed>>, thread_ts: string|null, ts: string, as: SlackIdentity|null}): bool)|null  $callback */
    public function assertRepliedInThread(string $threadTs, ?callable $callback = null): void
    {
        $matching = array_filter($this->repliesIn($threadTs), fn (array $post) => $callback === null || $callback($post));

        Assert::assertNotEmpty($matching, "No matching Slack message was posted in thread {$threadTs}.");
    }

    public function assertNothingPosted(): void
    {
        Assert::assertSame([], $this->posts, 'Unexpected Slack messages were posted.');
    }
}
