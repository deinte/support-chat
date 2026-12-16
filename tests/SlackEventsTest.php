<?php

declare(strict_types=1);

use Deinte\SupportChat\Actions\ReceiveStaffReply;
use Deinte\SupportChat\Enums\ConversationStatus;
use Deinte\SupportChat\Enums\MessageAuthor;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\Slack\Mrkdwn;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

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

    $this->call('POST', scUrl('slack.events'), [], [], [], [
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

it('stores Slack emoji names as the emoji itself', function () {
    scSlackEvent(scThreadReply($this->conversation, 'Gelukt :tada: :+1::skin-tone-3: :wave: :simple_smile:'));

    expect(staffMessages($this->conversation))->toBe(['Gelukt 🎉 👍🏼 👋 🙂']);
});

it('turns emoji names into Unicode and leaves anything else alone', function (string $slack, string $expected) {
    expect(Mrkdwn::toPlainText($slack))->toBe($expected);
})->with([
    'skin tone inside a zwj sequence' => [':man-raising-hand::skin-tone-2:', "🙋🏻\u{200D}♂️"],
    'skin tone without a variation' => [':tada::skin-tone-4:', '🎉🏽'],
    'flag' => [':flag-be:', '🇧🇪'],
    'adjacent emoji' => [':heart::heart:', '❤️❤️'],
    'custom workspace emoji' => [':spot-logo: ok', ':spot-logo: ok'],
    'times and ratios' => ['Om 10:30:00 of 1:2', 'Om 10:30:00 of 1:2'],
    'unknown name next to a known one' => [':nope::tada:', ':nope:🎉'],
    'link with an emoji label' => ['<https://example.com|klik :point_right:>', 'klik 👉 (https://example.com)'],
]);

it('closes the conversation on the close command instead of storing it', function () {
    scSlackEvent(scThreadReply($this->conversation, '!close'))->assertOk();

    expect($this->conversation->fresh()->isClosed())->toBeTrue()
        ->and(Message::query()->where('body', '!close')->exists())->toBeFalse();

    $this->slack->assertRepliedInThread($this->conversation->slack_thread_ts);
});

it('answers 404 to the inbound email webhook with the null driver', function () {
    $this->postJson(scUrl('inbound.email'), ['anything' => true])->assertNotFound();
});

describe('who wrote a staff reply', function () {
    function staffReply(Conversation $conversation): Message
    {
        return $conversation->messages()->where('author', MessageAuthor::Staff->value)->sole();
    }

    it('stores the Slack user id of the reply, without a name when none can be found', function () {
        scSlackEvent(scThreadReply($this->conversation, 'Hello', ['user' => 'U0SAM']))->assertOk();

        expect(staffReply($this->conversation))
            ->slack_user_id->toBe('U0SAM')
            ->author_name->toBeNull();
    });

    it('takes the name and picture from the configured maps without asking Slack', function () {
        config([
            'support-chat.slack.staff_names' => ['U0SAM' => 'Sam'],
            'support-chat.slack.staff_avatars' => ['U0SAM' => 'https://example.com/sam.png'],
        ]);
        $this->slack->users['U0SAM'] = ['profile' => ['first_name' => 'Samuel']];

        scSlackEvent(scThreadReply($this->conversation, 'Hello', ['user' => 'U0SAM']))->assertOk();

        expect(staffReply($this->conversation))
            ->author_name->toBe('Sam')
            ->author_avatar->toBe('https://example.com/sam.png')
            ->and($this->slack->userInfoCalls)->toBe(0);
    });

    it('asks Slack for the first name, else the real name, and caches the answer', function () {
        $this->slack->users['U0SAM'] = ['real_name' => 'Samuel Jones', 'profile' => ['first_name' => 'Sam', 'real_name' => 'Samuel Jones']];
        $this->slack->users['U0ALEX'] = ['real_name' => 'Alex Doe', 'profile' => ['first_name' => '', 'real_name' => 'Alex Doe']];

        scSlackEvent(scThreadReply($this->conversation, 'First', ['user' => 'U0SAM']))->assertOk();
        scSlackEvent(scThreadReply($this->conversation, 'Second', ['user' => 'U0SAM']))->assertOk();
        scSlackEvent(scThreadReply($this->conversation, 'Third', ['user' => 'U0ALEX']))->assertOk();

        expect($this->conversation->messages()->where('author', 'staff')->orderBy('id')->pluck('author_name')->all())
            ->toBe(['Sam', 'Sam', 'Alex Doe'])
            ->and($this->slack->userInfoCalls)->toBe(2);
    });

    it('stores the 72px profile picture from Slack, else the 48px one, with the same lookup as the name', function () {
        $this->slack->users['U0SAM'] = ['profile' => ['first_name' => 'Sam', 'image_72' => 'https://avatars.slack-edge.com/sam_72.png', 'image_48' => 'https://avatars.slack-edge.com/sam_48.png']];
        $this->slack->users['U0ALEX'] = ['profile' => ['first_name' => 'Alex', 'image_48' => 'https://avatars.slack-edge.com/alex_48.png']];

        scSlackEvent(scThreadReply($this->conversation, 'First', ['user' => 'U0SAM']))->assertOk();
        scSlackEvent(scThreadReply($this->conversation, 'Second', ['user' => 'U0ALEX']))->assertOk();

        expect($this->conversation->messages()->where('author', 'staff')->orderBy('id')->pluck('author_avatar')->all())
            ->toBe(['https://avatars.slack-edge.com/sam_72.png', 'https://avatars.slack-edge.com/alex_48.png'])
            ->and($this->slack->userInfoCalls)->toBe(2);
    });

    it('ignores a profile picture that is not an http(s) URL', function () {
        $this->slack->users['U0SAM'] = ['profile' => ['first_name' => 'Sam', 'image_72' => 'javascript:alert(1)']];

        scSlackEvent(scThreadReply($this->conversation, 'Hello', ['user' => 'U0SAM']))->assertOk();

        expect(staffReply($this->conversation)->author_avatar)->toBeNull();
    });

    it('keeps the name a reply was stored with when the person is renamed later', function () {
        $this->slack->users['U0SAM'] = ['profile' => ['first_name' => 'Sam']];
        scSlackEvent(scThreadReply($this->conversation, 'Before', ['user' => 'U0SAM']))->assertOk();

        config(['support-chat.slack.staff_names' => ['U0SAM' => 'Samantha']]);
        scSlackEvent(scThreadReply($this->conversation, 'After', ['user' => 'U0SAM']))->assertOk();

        expect($this->conversation->messages()->where('author', 'staff')->orderBy('id')->pluck('author_name')->all())
            ->toBe(['Sam', 'Samantha']);
    });

    it('stores and delivers the reply without a name when Slack refuses the lookup', function () {
        Log::spy();
        $this->slack->failWith('missing_scope');

        scSlackEvent(scThreadReply($this->conversation, 'Secret body text', ['user' => 'U0SAM']))->assertOk();

        $reply = staffReply($this->conversation);
        expect($reply->body)->toBe('Secret body text')
            ->and($reply->slack_user_id)->toBe('U0SAM')
            ->and($reply->author_name)->toBeNull()
            ->and($this->conversation->fresh()->status)->toBe(ConversationStatus::Waiting)
            ->and($this->conversation->fresh()->last_staff_message_at)->not->toBeNull();

        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === ['error' => 'missing_scope', 'user' => 'U0SAM']);
    });

    it('creates nothing and asks Slack nothing for a retry with the same ts', function () {
        $this->slack->users['U0SAM'] = ['profile' => ['first_name' => 'Sam']];
        $payload = scThreadReply($this->conversation, 'Only once', ['user' => 'U0SAM']);

        scSlackEvent($payload)->assertOk();
        Cache::flush();
        scSlackEvent($payload, headers: ['X-Slack-Retry-Num' => '1', 'X-Slack-Retry-Reason' => 'http_timeout'])->assertOk();

        expect(staffMessages($this->conversation))->toBe(['Only once'])
            ->and($this->slack->userInfoCalls)->toBe(1);
    });

    it('stores neither id nor name when the action is called without a Slack user', function () {
        $message = app(ReceiveStaffReply::class)->execute($this->conversation, 'From elsewhere', '1800000001.000001');

        expect($message->slack_user_id)->toBeNull()
            ->and($message->author_name)->toBeNull()
            ->and($this->slack->userInfoCalls)->toBe(0);
    });
});
