<?php

declare(strict_types=1);

use Deinte\SupportChat\Avatars\InitialsAvatar;
use Deinte\SupportChat\Slack\ThreadFormatter;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    [$this->slack] = supportChat();
});

it('takes initials from the name, else from the email', function (?string $name, ?string $email, ?string $initials) {
    expect(InitialsAvatar::initials($name, $email))->toBe($initials);
})->with([
    'first and last name' => ['Marie Peeters', null, 'MP'],
    'three names' => ['Jan van den Broeck', null, 'JB'],
    'one name' => ['marie', null, 'M'],
    'accents' => ['élise Ørsted', null, 'ÉØ'],
    'name wins over email' => ['Marie', 'jan.peeters@example.com', 'M'],
    'email with a dot' => [null, 'jan.peeters@example.com', 'JP'],
    'email with a plus' => ['', 'jan+chat@example.com', 'JC'],
    'plain email' => [null, 'info@example.com', 'I'],
    'nothing' => [null, null, null],
    'only symbols' => ['--', null, null],
]);

it('keeps one colour per visitor', function () {
    expect(InitialsAvatar::color('marie@example.com'))->toBe(InitialsAvatar::color(' Marie@Example.com '))
        ->and(InitialsAvatar::color('marie@example.com'))->toBeLessThan(count(InitialsAvatar::COLORS));
});

it('serves the picture as a cacheable png', function () {
    $response = $this->get(scUrl('avatar', ['initials' => 'MP', 'color' => 3]))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');

    $size = getimagesizefromstring($response->getContent());
    expect($size[0])->toBe(InitialsAvatar::SIZE)->and($size[1])->toBe(InitialsAvatar::SIZE)
        ->and($response->headers->getCookies())->toBe([]);
});

it('serves accented initials', function () {
    $this->get(scUrl('avatar', ['initials' => 'ÉØ', 'color' => 0]))->assertOk();
});

it('refuses anything but one or two initials and a known colour', function (string $initials, string $color) {
    $this->get(scUrl('avatar', ['initials' => $initials, 'color' => $color]))->assertNotFound();
})->with([
    'three letters' => ['ABC', '1'],
    'lowercase' => ['mp', '1'],
    'markup' => ['<b', '1'],
    'unknown colour' => ['MP', '99'],
    'negative colour' => ['MP', '-1'],
]);

it('gives a named visitor their initials picture in Slack', function () {
    URL::forceScheme('https');
    $conversation = scStart();
    $conversation->update(['name' => 'Marie Peeters', 'email' => 'marie@example.com']);

    $as = app(ThreadFormatter::class)->visitor($conversation);

    expect($as->iconUrl)->toBe(scUrl('avatar', ['initials' => 'MP', 'color' => InitialsAvatar::color('marie@example.com')]))
        ->and($as->iconUrl)->toStartWith('https://')
        ->and($as->iconEmoji)->toBeNull();
});

it('keeps the emoji for anonymous visitors, plain http or when switched off', function () {
    $conversation = scStart();
    $formatter = app(ThreadFormatter::class);

    URL::forceScheme('https');
    expect($formatter->visitor($conversation)->iconEmoji)->toBe(':bust_in_silhouette:')
        ->and($formatter->visitor($conversation)->iconUrl)->toBeNull();

    $conversation->update(['email' => 'marie@example.com']);
    config(['support-chat.slack.visitor_avatars' => false]);
    expect($formatter->visitor($conversation)->iconUrl)->toBeNull();

    config(['support-chat.slack.visitor_avatars' => true]);
    URL::forceScheme('http');
    expect($formatter->visitor($conversation)->iconUrl)->toBeNull()
        ->and($formatter->visitor($conversation)->iconEmoji)->toBe(':bust_in_silhouette:');
});
