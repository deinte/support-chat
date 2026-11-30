<?php

declare(strict_types=1);

use Deinte\SupportChat\SupportChat;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    Mail::fake();
    supportChat();
    config(['support-chat.continue.redirect_to' => '/help']);
    $this->freezeSecond();
    $this->conversation = scStart();
    $this->link = URL::temporarySignedRoute('support-chat.continue', now()->addDays(7), ['conversation' => $this->conversation->public_id]);
});

it('sets the visitor cookie and opens the widget with a valid link', function () {
    $this->get($this->link)
        ->assertRedirect('/help?support-chat=open')
        ->assertCookie(SupportChat::COOKIE, $this->conversation->visitor_token);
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
