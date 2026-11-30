<?php

declare(strict_types=1);

use Deinte\SupportChat\Enums\MessageAuthor;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\Slack\Mrkdwn;
use Illuminate\Support\Facades\Mail;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    Mail::fake();
    [$this->slack] = supportChat();
    $this->freezeSecond();
    $this->conversation = scStart();
});

function staffMessages(Conversation $conversation): array
{
    return $conversation->messages()->where('author', MessageAuthor::Staff->value)->pluck('body')->all();
}

it('answers url_verification with the challenge', function () {
    scSlackEvent(['type' => 'url_verification', 'challenge' => 'abc123', 'token' => 'legacy'])
        ->assertOk()
        ->assertExactJson(['challenge' => 'abc123']);
});

it('accepts a valid signature and stores a staff reply', function () {
    scSlackEvent(scThreadReply($this->conversation, 'Hello from staff'))->assertOk();

    expect(staffMessages($this->conversation))->toBe(['Hello from staff']);
});

it('rejects an invalid signature with an empty 403', function () {
    $payload = scThreadReply($this->conversation, 'Forged');
    $timestamp = now()->getTimestamp();

    $response = scSlackEvent($payload, $timestamp, scSignature($timestamp, json_encode($payload), 'wrong-secret'));

    $response->assertForbidden();
    expect($response->getContent())->toBe('')
        ->and(staffMessages($this->conversation))->toBe([]);
});

it('rejects a body changed after signing', function () {
    $timestamp = now()->getTimestamp();
    $signed = json_encode(scThreadReply($this->conversation, 'Original'), JSON_UNESCAPED_SLASHES);

    scSlackEvent(scThreadReply($this->conversation, 'Tampered'), $timestamp, scSignature($timestamp, $signed))
        ->assertForbidden();

    expect(staffMessages($this->conversation))->toBe([]);
});

it('rejects a missing signature', function () {
    $body = json_encode(['type' => 'url_verification', 'challenge' => 'x']);

    $this->call('POST', scUrl('slack/events'), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_SLACK_REQUEST_TIMESTAMP' => (string) now()->getTimestamp(),
    ], $body)->assertForbidden();
});

it('accepts timestamps up to five minutes old and rejects older or future ones', function (int $offset, int $status) {
    scSlackEvent(['type' => 'url_verification', 'challenge' => 'c'], now()->getTimestamp() + $offset)
        ->assertStatus($status);
})->with([
    '300s old' => [-300, 200],
    '301s old' => [-301, 403],
    '300s ahead' => [300, 200],
    '301s ahead' => [301, 403],
]);

it('ignores a Slack retry with the same ts', function () {
    $payload = scThreadReply($this->conversation, 'Only once');

    scSlackEvent($payload)->assertOk();
    scSlackEvent($payload, headers: ['X-Slack-Retry-Num' => '1', 'X-Slack-Retry-Reason' => 'http_timeout'])->assertOk();

    expect(staffMessages($this->conversation))->toBe(['Only once']);
});

it('ignores the bot itself and every non-reply event', function (array $override) {
    if (($override['ts'] ?? null) === '__thread__') {
        $override['ts'] = $this->conversation->slack_thread_ts;
    }

    scSlackEvent(scThreadReply($this->conversation, 'Ignored', $override))->assertOk();

    expect(staffMessages($this->conversation))->toBe([]);
})->with([
    'bot_id' => [['bot_id' => 'B0BOT']],
    'bot user from authorizations' => [['user' => SC_BOT_USER]],
    'bot_message' => [['subtype' => 'bot_message']],
    'message_changed' => [['subtype' => 'message_changed']],
    'message_deleted' => [['subtype' => 'message_deleted']],
    'channel_join' => [['subtype' => 'channel_join']],
    'thread starter itself' => [['ts' => '__thread__']],
    'outside a thread' => [['thread_ts' => null]],
    'another channel' => [['channel' => 'C0OTHER']],
    'unknown thread' => [['thread_ts' => '1111111111.000001']],
    'empty text' => [['text' => '   ']],
    'not a message' => [['type' => 'reaction_added']],
]);

it('ignores the configured bot user id even without authorizations', function () {
    config(['support-chat.slack.bot_user_id' => 'U0CONFIGBOT']);
    $payload = scThreadReply($this->conversation, 'Ignored', ['user' => 'U0CONFIGBOT']);
    unset($payload['authorizations']);

    scSlackEvent($payload)->assertOk();

    expect(staffMessages($this->conversation))->toBe([]);
});

it('accepts file_share and thread_broadcast replies', function (string $subtype) {
    scSlackEvent(scThreadReply($this->conversation, 'With a subtype', ['subtype' => $subtype]))->assertOk();

    expect(staffMessages($this->conversation))->toBe(['With a subtype']);
})->with(['file_share', 'thread_broadcast']);

it('flattens Slack mrkdwn to plain text', function () {
    scSlackEvent(scThreadReply($this->conversation, 'See <https://example.com/help|the guide>, <@U123|sam> &amp; <#C1|general> &lt;3'));

    expect(staffMessages($this->conversation))->toBe(['See the guide (https://example.com/help), @sam & #general <3']);
});

it('flattens bare links, mailto links and special mentions', function () {
    expect(Mrkdwn::toPlainText('<https://example.com>'))->toBe('https://example.com')
        ->and(Mrkdwn::toPlainText('<mailto:a@example.com|a@example.com>'))->toBe('a@example.com')
        ->and(Mrkdwn::toPlainText('<!here> hi'))->toBe('@here hi')
        ->and(Mrkdwn::toPlainText('<@U123> hi'))->toBe('hi');
});

it('closes the conversation on the close command instead of storing it', function () {
    scSlackEvent(scThreadReply($this->conversation, '!close'))->assertOk();

    expect($this->conversation->fresh()->isClosed())->toBeTrue()
        ->and(Message::query()->where('body', '!close')->exists())->toBeFalse();

    $this->slack->assertRepliedInThread($this->conversation->slack_thread_ts);
});

it('answers 404 to the inbound email webhook with the null driver', function () {
    $this->postJson(scUrl('inbound/email'), ['anything' => true])->assertNotFound();
});
