<?php

declare(strict_types=1);

use Deinte\SupportChat\Data\VisitorContext;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\SupportChat;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    Mail::fake();
    [$this->slack, $this->contexts] = supportChat();
    config(['support-chat.continue.redirect_to' => '/help']);
    $this->freezeSecond();
    $this->conversation = scStart();
    $this->link = URL::temporarySignedRoute('support-chat.continue', now()->addDays(7), ['conversation' => $this->conversation->public_id]);
});

it('sets the visitor cookie and opens the widget with a valid link', function () {
    $this->get($this->link)
        ->assertRedirect('/help?support-chat=open')
        ->assertCookie(SupportChat::COOKIE, $this->conversation->visitor_token)
        ->assertCookie(SupportChat::CONTINUE_COOKIE, $this->conversation->public_id);
});

it('shows the expired page for a tampered link', function () {
    $other = scStart('Another visitor');
    $tampered = str_replace($this->conversation->public_id, $other->public_id, $this->link);

    $this->get($tampered)
        ->assertForbidden()
        ->assertSee(SupportChat::text('expired_title'))
        ->assertCookieMissing(SupportChat::COOKIE);
});

it('accepts the link until it expires and refuses it one second later', function () {
    $this->travel(7)->days();
    $this->get($this->link)->assertRedirect();

    $this->travel(1)->seconds();
    $this->get($this->link)->assertForbidden()->assertCookieMissing(SupportChat::COOKIE);
});

it('shows the expired page for an unsigned link', function () {
    $this->get(scUrl('continue', ['conversation' => $this->conversation->public_id]))->assertForbidden();
});

/** A chat started by a signed-in account, then the browser that opens the mail is signed out. */
function scAccountChat(): Conversation
{
    test()->contexts->actingAs(new VisitorContext(userId: '7', name: 'Sam', email: 'sam@example.com'));
    $conversation = scStart('Where is my invoice?');
    test()->contexts->actingAs(new VisitorContext);

    return $conversation;
}

it('reopens an account chat through the mail link for a visitor who is not signed in', function () {
    $conversation = scAccountChat();
    $link = URL::temporarySignedRoute('support-chat.continue', now()->addDays(7), ['conversation' => $conversation->public_id]);

    $this->get($link)->assertRedirect();

    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->withCookie(SupportChat::CONTINUE_COOKIE, $conversation->public_id)
        ->getJson(scUrl('conversation'))
        ->assertJsonPath('conversation.id', $conversation->public_id);
});

it('keeps an account chat closed to a signed-out visitor without the mail link', function () {
    $conversation = scAccountChat();
    $other = scStart('Another chat');

    // The cookie alone, or the link of another chat, does not open it.
    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->getJson(scUrl('conversation'))
        ->assertJsonPath('conversation', null);

    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->withCookie(SupportChat::CONTINUE_COOKIE, $other->public_id)
        ->getJson(scUrl('conversation'))
        ->assertJsonPath('conversation', null);
});

it('tells staff in Slack that a message came through the mail link without signing in', function () {
    $conversation = scAccountChat();

    $this->withCookie(SupportChat::CONTINUE_COOKIE, $conversation->public_id);
    scSend('Still no invoice', ['email' => 'someone-else@example.com'], $conversation->visitor_token)->assertCreated();

    $message = Message::query()->latest('id')->firstOrFail();
    $post = collect($this->slack->repliesIn($conversation->slack_thread_ts))->last();

    expect($message->conversation_id)->toBe($conversation->id)
        ->and($message->via_mail_link)->toBeTrue()
        ->and($post['blocks'][0]['type'])->toBe('context')
        ->and($post['blocks'][0]['elements'][0]['text'])->toBe(SupportChat::text('slack_via_mail_link'))
        // A signed-out visitor cannot change the account's address.
        ->and($conversation->fresh()->email)->toBe('sam@example.com');
});

it('does not mark messages from the signed-in owner of the chat', function () {
    $conversation = scAccountChat();
    $this->contexts->actingAs(new VisitorContext(userId: '7', name: 'Sam', email: 'sam@example.com'));

    scSend('Found it, thanks')->assertCreated();

    $post = collect($this->slack->repliesIn($conversation->slack_thread_ts))->last();

    expect(Message::query()->latest('id')->firstOrFail()->via_mail_link)->toBeFalse()
        ->and(collect($post['blocks'])->pluck('type')->all())->not->toContain('context');
});
