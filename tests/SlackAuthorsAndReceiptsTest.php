<?php

declare(strict_types=1);

use Deinte\SupportChat\Actions\SendStaffReply;
use Deinte\SupportChat\Contracts\ReplyNotifier;
use Deinte\SupportChat\Data\VisitorContext;
use Deinte\SupportChat\Enums\ReplyReceipt;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Jobs\MarkRepliesInSlack;
use Deinte\SupportChat\Jobs\SendReplyFallback;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Slack\Data\SlackIdentity;
use Deinte\SupportChat\Slack\Requests\Chat\PostMessageRequest;
use Deinte\SupportChat\Slack\Requests\Reactions\AddReactionRequest;
use Deinte\SupportChat\SupportChat;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;

beforeEach(function () {
    Mail::fake();
    [$this->slack, $this->contexts] = supportChat();
});

/** A staff reply in the thread, as if it came from Slack. */
function scSlackStaffReply(Conversation $conversation, string $ts, string $body = 'Answer'): void
{
    $conversation->messages()->create(['author' => 'staff', 'body' => $body, 'slack_ts' => $ts]);
}

describe('who said what', function () {
    it('posts visitor messages under the visitor, not the bot', function () {
        $conversation = scStart('First question');
        $conversation->update(['name' => 'Marie Peeters']);
        scSend('Second question', cookie: $conversation->visitor_token)->assertCreated();

        [$starter, $reply] = $this->slack->posts;

        expect($starter['as'])->toBeInstanceOf(SlackIdentity::class)
            ->and($starter['as']->username)->toBe('Anonymous visitor (visitor)')
            ->and($starter['as']->iconEmoji)->toBe(':bust_in_silhouette:')
            ->and($reply['thread_ts'])->toBe($starter['ts'])
            ->and($reply['as']->username)->toBe('Marie Peeters (visitor)');
    });

    it('shows a signed-in visitor with their own profile picture', function () {
        $this->contexts->actingAs(new VisitorContext(userId: '7', name: 'Marie Peeters', avatarUrl: 'https://cdn.example.com/marie.jpg'));

        $conversation = scStart('First question');
        scSend('Second question')->assertCreated();

        [$starter, $reply] = $this->slack->posts;

        expect($conversation->context['avatar_url'])->toBe('https://cdn.example.com/marie.jpg')
            ->and($starter['as']->iconUrl)->toBe('https://cdn.example.com/marie.jpg')
            ->and($starter['as']->iconEmoji)->toBeNull()
            ->and($reply['as']->iconUrl)->toBe('https://cdn.example.com/marie.jpg');
    });

    it('keeps the profile picture a visitor brings when signing in mid-chat', function () {
        $conversation = scStart('First question');
        $this->contexts->actingAs(new VisitorContext(userId: '7', name: 'Marie Peeters', avatarUrl: 'https://cdn.example.com/marie.jpg'));

        scSend('Signed in now', cookie: $conversation->visitor_token)->assertCreated();

        expect($conversation->fresh()->context['avatar_url'])->toBe('https://cdn.example.com/marie.jpg')
            ->and(end($this->slack->posts)['as']->iconUrl)->toBe('https://cdn.example.com/marie.jpg');
    });

    it('ignores a profile picture Slack could not fetch', function () {
        $this->contexts->actingAs(new VisitorContext(userId: '7', name: 'Marie Peeters', avatarUrl: 'http://localhost/marie.jpg'));

        scStart('First question');

        expect($this->slack->posts[0]['as']->iconUrl)->not->toBe('http://localhost/marie.jpg');
    });

    it('falls back to the email when the visitor has no name', function () {
        $conversation = scStart();
        $conversation->update(['email' => 'marie@example.com']);
        scSend('Still there?', cookie: $conversation->visitor_token)->assertCreated();

        expect(end($this->slack->posts)['as']->username)->toBe('marie@example.com (visitor)');
    });

    it('posts a reply written outside Slack under its author and picture', function () {
        $conversation = scStart();

        app(SendStaffReply::class)->execute($conversation, 'Hi from the admin', 'Sam', 'https://avatars.slack-edge.com/sam_72.png');

        $post = end($this->slack->posts);
        expect($post['as']->username)->toBe('Sam')
            ->and($post['as']->toArray())->toBe(['username' => 'Sam', 'icon_url' => 'https://avatars.slack-edge.com/sam_72.png']);
    });

    it('keeps an icon only when it is https', function () {
        expect((new SlackIdentity('Sam', iconUrl: 'http://example.com/a.png'))->toArray())->toBe(['username' => 'Sam'])
            ->and((new SlackIdentity(str_repeat('a', 100)))->username)->toHaveLength(80);
    });

    it('sends the identity to Slack and retries as the bot without chat:write.customize', function () {
        Log::spy();
        $mock = new MockClient([
            MockResponse::make(['ok' => false, 'error' => 'missing_scope']),
            MockResponse::make(['ok' => true, 'ts' => '1800000000.000300']),
            MockResponse::make(['ok' => false, 'error' => 'missing_scope']),
            MockResponse::make(['ok' => true, 'ts' => '1800000000.000400']),
        ]);
        $client = scSlackApi($mock);
        $as = new SlackIdentity('Marie (visitor)', iconEmoji: ':bust_in_silhouette:');

        expect($client->postMessage('C0SUPPORT', 'Hi', as: $as)->ts)->toBe('1800000000.000300')
            ->and($client->postMessage('C0SUPPORT', 'Again', as: $as)->ts)->toBe('1800000000.000400');

        $bodies = array_map(fn ($response) => $response->getPendingRequest()->body()->all(), $mock->getRecordedResponses());
        expect($bodies[0])->toMatchArray(['username' => 'Marie (visitor)', 'icon_emoji' => ':bust_in_silhouette:'])
            ->and($bodies[1])->not->toHaveKey('username')
            ->and($bodies[1])->not->toHaveKey('icon_emoji')
            ->and($bodies[1]['text'])->toBe('Hi');

        Log::shouldHaveReceived('notice')->once();
    });

    it('does not retry other failures', function () {
        $mock = new MockClient([PostMessageRequest::class => MockResponse::make(['ok' => false, 'error' => 'channel_not_found'])]);

        expect(fn () => scSlackApi($mock)->postMessage('C0SUPPORT', 'Hi', as: new SlackIdentity('Marie')))
            ->toThrow(SlackException::class, 'channel_not_found');
        $mock->assertSentCount(1);
    });
});

describe('receipts', function () {
    // The thread starter carries the presence mark ({@see PresenceTest}); these tests watch the replies.
    beforeEach(fn () => config(['support-chat.slack.presence' => null]));

    it('marks replies the visitor read with eyes, each once', function () {
        $conversation = scStart();
        scSlackStaffReply($conversation, '1800000000.000101');
        scSlackStaffReply($conversation, '1800000000.000102');

        $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)->postJson(scUrl('read'))->assertNoContent();
        $this->travel(5)->seconds();
        $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)->postJson(scUrl('read'))->assertNoContent();

        expect($this->slack->reactionsOn('1800000000.000101'))->toBe(['eyes'])
            ->and($this->slack->reactionsOn('1800000000.000102'))->toBe(['eyes'])
            ->and($this->slack->reactionsOn($conversation->slack_thread_ts))->toBe([])
            ->and($this->slack->reactions)->toHaveCount(2);
    });

    it('marks a reply read later, not the ones read before', function () {
        $conversation = scStart();
        scSlackStaffReply($conversation, '1800000000.000101');
        $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)->postJson(scUrl('read'));

        $this->travel(5)->seconds();
        scSlackStaffReply($conversation, '1800000000.000102');
        $this->travel(5)->seconds();
        $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)->postJson(scUrl('read'));

        expect(array_column($this->slack->reactions, 'ts'))->toBe(['1800000000.000101', '1800000000.000102']);
    });

    it('marks replies that went out by mail', function () {
        $conversation = scStart();
        $conversation->forceFill(['email' => 'visitor@example.com', 'last_visitor_message_at' => now()->subHour(), 'last_seen_at' => now()->subHour()])->save();
        scSlackStaffReply($conversation, '1800000000.000101');

        (new SendReplyFallback($conversation->id))->handle(app(ReplyNotifier::class));

        expect($this->slack->reactionsOn('1800000000.000101'))->toBe(['email']);
    });

    it('leaves out a receipt switched off in config', function () {
        config(['support-chat.slack.receipts.seen' => null]);
        $conversation = scStart();
        scSlackStaffReply($conversation, '1800000000.000101');

        $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)->postJson(scUrl('read'))->assertNoContent();

        expect($this->slack->reactions)->toBe([])
            ->and(ReplyReceipt::Mailed->emoji())->toBe('email');
    });

    it('stops quietly without reactions:write', function () {
        Log::spy();
        $conversation = scStart();
        scSlackStaffReply($conversation, '1800000000.000101');
        scSlackStaffReply($conversation, '1800000000.000102');
        $this->slack->failWith('missing_scope');

        MarkRepliesInSlack::dispatchFor($conversation, $conversation->messages()->where('author', 'staff')->pluck('id')->all(), ReplyReceipt::Seen);

        Log::shouldHaveReceived('notice')->once();
    });

    it('reacts through the Slack API and treats already_reacted as done', function () {
        $mock = new MockClient([
            MockResponse::make(['ok' => true]),
            MockResponse::make(['ok' => false, 'error' => 'already_reacted']),
        ]);
        $client = scSlackApi($mock);

        $client->addReaction('C0SUPPORT', '1800000000.000101', 'eyes');
        $client->addReaction('C0SUPPORT', '1800000000.000101', 'eyes');

        $mock->assertSent(fn (AddReactionRequest $request, $response) => $response->getPendingRequest()->getUrl() === 'https://slack.com/api/reactions.add'
            && $response->getPendingRequest()->body()->all() === ['channel' => 'C0SUPPORT', 'timestamp' => '1800000000.000101', 'name' => 'eyes']);
        $mock->assertSentCount(2);
    });
});

it('tells the widget which replies also went out by mail', function () {
    $this->freezeSecond();
    $conversation = scStart();
    $conversation->forceFill(['email' => 'visitor@example.com', 'last_visitor_message_at' => now()->subHour(), 'last_seen_at' => now()->subHour()])->save();
    scSlackStaffReply($conversation, '1800000000.000101', 'Mailed answer');

    (new SendReplyFallback($conversation->id))->handle(app(ReplyNotifier::class));
    scSlackStaffReply($conversation, '1800000000.000102', 'Live answer');

    $messages = collect($this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->getJson(scUrl('conversation'))->assertOk()->json('messages'))->keyBy('body');

    expect($messages['Mailed answer']['mailed_at'])->toBe(now()->toIso8601ZuluString())
        ->and($messages['Live answer']['mailed_at'])->toBeNull()
        ->and($messages['Hello, I have a question']['mailed_at'])->toBeNull()
        ->and(SupportChat::copy())->toHaveKey('mailed');
});
