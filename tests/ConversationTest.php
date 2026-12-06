<?php

declare(strict_types=1);

use Deinte\SupportChat\Data\VisitorContext;
use Deinte\SupportChat\Enums\ConversationStatus;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\SupportChat;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
    [$this->slack, $this->contexts] = supportChat();
});

it('starts a conversation and a Slack thread on the first message', function () {
    $response = scSend('Hi there', ['page_url' => 'https://example.com/pricing']);

    $conversation = Conversation::query()->sole();

    $response->assertCreated()
        ->assertJsonPath('conversation.id', $conversation->public_id)
        ->assertJsonPath('conversation.status', 'open')
        ->assertJsonPath('conversation.email_known', false)
        ->assertJsonPath('message.author', 'visitor')
        ->assertJsonPath('message.body', 'Hi there')
        ->assertCookie(SupportChat::COOKIE, $conversation->visitor_token);

    expect($conversation->status)->toBe(ConversationStatus::Open)
        ->and($conversation->slack_channel)->toBe(SC_CHANNEL)
        ->and($conversation->slack_thread_ts)->toBe($this->slack->posts[0]['ts'])
        ->and($conversation->context['page_url'])->toBe('https://example.com/pricing')
        ->and($conversation->messages()->sole()->body)->toBe('Hi there');

    $this->slack->assertThreadStarted(fn (array $post) => $post['channel'] === SC_CHANNEL
        && str_contains(json_encode($post['blocks'], JSON_UNESCAPED_SLASHES), 'https://example.com/pricing')
        && str_contains(json_encode($post['blocks'], JSON_UNESCAPED_SLASHES), substr($conversation->public_id, 0, 8)));
});

it('appends later messages to the same thread', function () {
    $conversation = scStart();

    scSend('A second question', cookie: $conversation->visitor_token)->assertCreated()
        ->assertJsonPath('conversation.id', $conversation->public_id);

    expect(Conversation::query()->count())->toBe(1)
        ->and($conversation->messages()->count())->toBe(2);

    $this->slack->assertRepliedInThread($conversation->slack_thread_ts, fn (array $post) => $post['blocks'][0]['text']['text'] === 'A second question');
});

it('never sets the visitor cookie on a plain read', function () {
    $this->getJson(scUrl('conversation'))
        ->assertOk()
        ->assertExactJson([
            'conversation' => null,
            'messages' => [],
            'unread' => 0,
            'availability' => 'unknown',
            'server_time' => now()->toIso8601ZuluString(),
            'csrf' => csrf_token(),
        ])
        ->assertCookieMissing(SupportChat::COOKIE);
});

it('returns the conversation, only newer messages with after, and counts unread staff replies', function () {
    $this->freezeSecond();
    $conversation = scStart('First');

    scSlackEvent(scThreadReply($conversation, 'Staff answer'))->assertOk();

    $response = $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)->getJson(scUrl('conversation'));

    $response->assertOk()
        ->assertJsonPath('conversation.status', 'waiting')
        ->assertJsonPath('conversation.awaiting_reply_since', null)
        ->assertJsonCount(2, 'messages')
        ->assertJsonPath('unread', 1)
        ->assertJsonMissingPath('conversation.email');

    $firstId = $response->json('messages.0.id');

    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->getJson(scUrl('conversation', ['after' => $firstId]))
        ->assertJsonCount(1, 'messages')
        ->assertJsonPath('messages.0.body', 'Staff answer');

    $this->travel(1)->seconds();
    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)->postJson(scUrl('read'))->assertNoContent();

    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->getJson(scUrl('conversation'))
        ->assertJsonPath('unread', 0);
});

it('reports awaiting_reply_since as the oldest visitor message without a later staff reply', function () {
    $this->freezeSecond();
    $conversation = scStart('First');
    $firstAt = now()->toIso8601ZuluString();

    $this->travel(10)->seconds();
    scSend('Second', cookie: $conversation->visitor_token);

    $get = fn () => $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)->getJson(scUrl('conversation'));

    $get()->assertJsonPath('conversation.awaiting_reply_since', $firstAt);

    $this->travel(10)->seconds();
    scSlackEvent(scThreadReply($conversation, 'Answer'));
    $get()->assertJsonPath('conversation.awaiting_reply_since', null);

    $this->travel(10)->seconds();
    scSend('Third', cookie: $conversation->visitor_token);
    $get()->assertJsonPath('conversation.awaiting_reply_since', now()->toIso8601ZuluString());
});

it('moves through open, waiting and closed, and never reopens a closed conversation', function () {
    $conversation = scStart();
    expect($conversation->fresh()->status)->toBe(ConversationStatus::Open);

    scSlackEvent(scThreadReply($conversation, 'We are on it'));
    expect($conversation->fresh()->status)->toBe(ConversationStatus::Waiting);

    scSend('Thanks!', cookie: $conversation->visitor_token);
    expect($conversation->fresh()->status)->toBe(ConversationStatus::Open);

    scSlackEvent(scThreadReply($conversation, '!close'));
    $closed = $conversation->fresh();
    expect($closed->status)->toBe(ConversationStatus::Closed)
        ->and($closed->closed_at)->not->toBeNull()
        ->and($closed->messages()->where('body', '!close')->exists())->toBeFalse();

    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->getJson(scUrl('conversation'))
        ->assertJsonPath('conversation', null);

    $postsBefore = count($this->slack->threadStarters());
    $response = scSend('One more thing', cookie: $conversation->visitor_token)->assertCreated();

    expect($response->json('conversation.id'))->not->toBe($conversation->public_id)
        ->and(Conversation::query()->count())->toBe(2)
        ->and($this->slack->threadStarters())->toHaveCount($postsBefore + 1)
        ->and($conversation->fresh()->status)->toBe(ConversationStatus::Closed);
});

it('stores an email address on the current conversation', function () {
    $conversation = scStart();

    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->postJson(scUrl('email'), ['email' => 'visitor@example.com'])
        ->assertOk()
        ->assertExactJson(['conversation' => [
            'id' => $conversation->public_id,
            'status' => 'open',
            'email_known' => true,
            'awaiting_reply_since' => $conversation->messages()->first()->created_at->toIso8601ZuluString(),
        ]]);

    expect($conversation->fresh()->email)->toBe('visitor@example.com');

    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->postJson(scUrl('email'), ['email' => 'not-an-address'])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['email']]);
});

it('answers 422 to an email without a conversation', function () {
    $this->postJson(scUrl('email'), ['email' => 'visitor@example.com'])
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors']);
});

it('stores an email sent along with a message', function () {
    scSend('Hi', ['email' => 'visitor@example.com'])->assertCreated()->assertJsonPath('conversation.email_known', true);

    expect(Conversation::query()->sole()->email)->toBe('visitor@example.com');
});

it('validates, trims and strips control characters from the body', function () {
    scSend('   ')->assertStatus(422)->assertJsonStructure(['message', 'errors' => ['body']]);
    scSend(str_repeat('a', 2001))->assertStatus(422);
    scSend(str_repeat('a', 2000))->assertCreated();

    scSend("  Line one\x07\nLine two\x00  ", cookie: Conversation::query()->sole()->visitor_token)
        ->assertCreated()
        ->assertJsonPath('message.body', "Line one\nLine two");

    expect(Message::query()->count())->toBe(2);
});

it('escapes visitor text so it can neither format nor mention in Slack', function () {
    scSend('<!channel> <@U123> & *bold*')->assertCreated();

    $post = $this->slack->posts[0];

    expect($post['text'])->toContain('&lt;!channel&gt; &lt;@U123&gt; &amp; *bold*')
        ->and($post['text'])->not->toContain('<!channel>')
        ->and(end($post['blocks']))->toBe(['type' => 'section', 'text' => ['type' => 'plain_text', 'text' => '<!channel> <@U123> & *bold*', 'emoji' => false]]);
});

it('uses the context provider for identity and staff facts, and never leaks them to the browser', function () {
    $this->contexts->actingAs(new VisitorContext(
        userId: '42',
        name: 'Alex Example',
        email: 'alex@example.com',
        facts: ['Plan' => 'Basic', 'Account' => '#42'],
        adminUrl: 'https://admin.example.com/users/42',
    ));

    $response = scSend('Help please', ['page_url' => 'https://example.com/settings'])->assertCreated();

    $conversation = Conversation::query()->sole();

    expect($conversation->user_id)->toBe('42')
        ->and($conversation->name)->toBe('Alex Example')
        ->and($conversation->email)->toBe('alex@example.com')
        ->and($this->contexts->pageUrls)->toContain('https://example.com/settings');

    $starter = json_encode($this->slack->posts[0]['blocks'], JSON_UNESCAPED_SLASHES);
    expect($starter)->toContain('Alex Example')
        ->toContain('alex@example.com')
        ->toContain('Basic')
        ->toContain('https://admin.example.com/users/42');

    // Identified visitors are found by user id: no cookie needed or set.
    $response->assertCookieMissing(SupportChat::COOKIE);

    $read = $this->getJson(scUrl('conversation'))->assertOk()->assertJsonPath('conversation.id', $conversation->public_id);
    expect($read->getContent())->not->toContain('alex@example.com')
        ->not->toContain('Basic')
        ->not->toContain('admin.example.com')
        ->not->toContain($conversation->visitor_token);
});

it('lets an identified visitor claim the anonymous conversation their cookie points to', function () {
    $conversation = scStart();

    $this->contexts->actingAs(new VisitorContext(userId: '7', name: 'Sam', email: 'sam@example.com'));

    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->getJson(scUrl('conversation'))
        ->assertJsonPath('conversation.id', $conversation->public_id);

    expect($conversation->fresh())
        ->user_id->toBe('7')
        ->name->toBe('Sam')
        ->email->toBe('sam@example.com');

    $this->slack->assertRepliedInThread($conversation->slack_thread_ts);
    $announcements = count($this->slack->repliesIn($conversation->slack_thread_ts));

    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)->getJson(scUrl('conversation'));

    expect($this->slack->repliesIn($conversation->slack_thread_ts))->toHaveCount($announcements);
});

it('no longer opens a claimed chat from the cookie once the visitor signs out', function () {
    $conversation = scStart();
    $this->contexts->actingAs(new VisitorContext(userId: '7', name: 'Sam'));
    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)->getJson(scUrl('conversation'));

    $this->contexts->actingAs(new VisitorContext);

    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->getJson(scUrl('conversation'))
        ->assertJsonPath('conversation', null);
});

it('touches last_seen_at on every poll without counting it as activity', function () {
    $this->freezeSecond();
    $conversation = scStart();
    $updatedAt = $conversation->updated_at;

    $this->travel(2)->minutes();
    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)->getJson(scUrl('conversation'));

    $fresh = $conversation->fresh();
    expect($fresh->last_seen_at->equalTo(now()))->toBeTrue()
        ->and($fresh->updated_at->equalTo($updatedAt))->toBeTrue();
});
