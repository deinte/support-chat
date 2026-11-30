<?php

declare(strict_types=1);

use Deinte\SupportChat\Data\VisitorContext;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\SupportChat;
use Illuminate\Support\Facades\Mail;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    Mail::fake();
    [$this->slack, $this->contexts] = supportChat();
    config(['support-chat.limits.per_minute' => 3, 'support-chat.limits.per_hour' => 5, 'support-chat.limits.duplicate_seconds' => 30]);
    $this->freezeSecond();
});

it('pretends success when the honeypot is filled and stores and sends nothing', function () {
    scSend('Buy cheap stuff', ['website' => 'https://spam.example'])
        ->assertCreated()
        ->assertJsonPath('conversation', null)
        ->assertJsonPath('message.id', 0)
        ->assertCookieMissing('support_chat_visitor');

    expect(Conversation::query()->count())->toBe(0);
    $this->slack->assertNothingPosted();
});

it('limits messages per minute and lets the visitor send again after it', function () {
    $conversation = scStart('one');
    scSend('two', cookie: $conversation->visitor_token)->assertCreated();
    scSend('three', cookie: $conversation->visitor_token)->assertCreated();

    scSend('four', cookie: $conversation->visitor_token)
        ->assertStatus(429)
        ->assertExactJson(['message' => SupportChat::text('error_rate_limited')])
        ->assertHeader('Retry-After');

    expect(Message::query()->count())->toBe(3)
        ->and($this->slack->posts)->toHaveCount(3);

    $this->travel(61)->seconds();
    scSend('four', cookie: $conversation->visitor_token)->assertCreated();
});

it('limits messages per hour', function () {
    $conversation = scStart('m1');

    foreach (['m2', 'm3', 'm4', 'm5'] as $i => $body) {
        $this->travel(61)->seconds();
        scSend($body, cookie: $conversation->visitor_token)->assertCreated();
    }

    $this->travel(61)->seconds();
    scSend('m6', cookie: $conversation->visitor_token)->assertStatus(429);
});

it('limits per identified user regardless of cookie', function () {
    $this->contexts->actingAs(new VisitorContext(userId: '9'));

    scSend('a')->assertCreated();
    scSend('b')->assertCreated();
    scSend('c')->assertCreated();
    scSend('d')->assertStatus(429);
});

it('limits per IP at twice the visitor limit', function () {
    // Every request without a cookie counts as a new anonymous visitor keyed by IP,
    // so give each one a fresh identity to reach the IP limit.
    foreach (range(1, 6) as $i) {
        $this->contexts->actingAs(new VisitorContext(userId: "u{$i}"));
        scSend("msg {$i}")->assertCreated();
    }

    $this->contexts->actingAs(new VisitorContext(userId: 'u7'));
    scSend('msg 7')->assertStatus(429);
});

it('returns the earlier message for a duplicate inside the window and stores nothing', function () {
    $conversation = scStart('Same text');
    $first = $conversation->messages()->sole();

    $this->travel(30)->seconds();
    scSend('Same text', cookie: $conversation->visitor_token)
        ->assertOk()
        ->assertJsonPath('message.id', $first->id);

    expect(Message::query()->count())->toBe(1)
        ->and($this->slack->posts)->toHaveCount(1);

    $this->travel(1)->seconds();
    scSend('Same text', cookie: $conversation->visitor_token)->assertCreated();
    expect(Message::query()->count())->toBe(2);
});
