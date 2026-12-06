<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Deinte\SupportChat\Availability\ScheduleAvailability;
use Deinte\SupportChat\Availability\SlackPresenceAvailability;
use Deinte\SupportChat\Enums\AvailabilityStatus;
use Deinte\SupportChat\SupportChat;

beforeEach(function () {
    [$this->slack] = supportChat();
    config(['support-chat.availability.timezone' => 'Europe/Brussels']);
});

it('is unknown without hours and follows a forced manual setting', function () {
    expect(SupportChat::availability())->toBe(AvailabilityStatus::Unknown);

    config(['support-chat.availability.manual' => true]);
    expect(SupportChat::availability())->toBe(AvailabilityStatus::Online);

    config(['support-chat.availability.manual' => false]);
    expect(SupportChat::availability())->toBe(AvailabilityStatus::Away);
});

it('follows the schedule in its own time zone on both sides of each edge', function (string $utc, AvailabilityStatus $status) {
    config(['support-chat.availability.hours' => 'mon-fri 09:00-17:30; sat 10:00-12:00']);
    $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));

    expect((new ScheduleAvailability)->status())->toBe($status);
})->with([
    // 2026-11-30 is a Monday; Brussels is UTC+1 in winter.
    'Mon 08:59 Brussels' => ['2026-11-30 07:59:00', AvailabilityStatus::Away],
    'Mon 09:00 Brussels' => ['2026-11-30 08:00:00', AvailabilityStatus::Online],
    'Mon 17:29 Brussels' => ['2026-11-30 16:29:00', AvailabilityStatus::Online],
    'Mon 17:30 Brussels' => ['2026-11-30 16:30:00', AvailabilityStatus::Away],
    'Sat 11:00 Brussels' => ['2026-12-05 10:00:00', AvailabilityStatus::Online],
    'Sun 11:00 Brussels' => ['2026-12-06 10:00:00', AvailabilityStatus::Away],
]);

it('accepts the hours as an array per weekday', function () {
    config(['support-chat.availability.hours' => ['mon' => ['9:00', '12:00'], 'tue' => null]]);
    $this->travelTo(CarbonImmutable::parse('2026-11-30 10:00:00', 'UTC'));

    expect((new ScheduleAvailability)->status())->toBe(AvailabilityStatus::Online);
});

it('is online when any listed Slack user is active, cached, and falls back to the schedule on errors', function () {
    config(['support-chat.availability.slack_user_ids' => ['U1', 'U2'], 'support-chat.availability.hours' => null]);
    $this->slack->presence = ['U2' => 'active'];
    $availability = app(SlackPresenceAvailability::class);

    expect($availability->status())->toBe(AvailabilityStatus::Online)
        ->and($availability->status())->toBe(AvailabilityStatus::Online)
        ->and($this->slack->presenceCalls)->toBe(2);

    cache()->flush();
    $this->slack->failWith('missing_scope');
    expect($availability->status())->toBe(AvailabilityStatus::Unknown);
});

it('is reachable rather than away while everyone is away in Slack inside the opening hours', function (?string $hours, string $utc, AvailabilityStatus $status) {
    config([
        'support-chat.availability.slack_user_ids' => ['U1'],
        'support-chat.availability.hours' => $hours,
        'support-chat.availability.timezone' => 'UTC',
    ]);
    $this->travelTo(CarbonImmutable::parse($utc));
    $this->slack->presence = ['U1' => 'away'];

    expect(app(SlackPresenceAvailability::class)->status())->toBe($status);
})->with([
    'inside the hours' => ['mon-fri 09:00-18:00', '2026-12-07 10:00', AvailabilityStatus::Reachable],
    'outside the hours' => ['mon-fri 09:00-18:00', '2026-12-07 22:00', AvailabilityStatus::Away],
    'a closed day' => ['mon-fri 09:00-18:00', '2026-12-06 10:00', AvailabilityStatus::Away],
    'no hours set' => [null, '2026-12-07 03:00', AvailabilityStatus::Reachable],
]);

it('is online outside the opening hours when someone is active in Slack', function () {
    config(['support-chat.availability.slack_user_ids' => ['U1'], 'support-chat.availability.hours' => 'mon-fri 09:00-18:00', 'support-chat.availability.timezone' => 'UTC']);
    $this->travelTo(CarbonImmutable::parse('2026-12-07 23:30'));
    $this->slack->presence = ['U1' => 'active'];

    expect(app(SlackPresenceAvailability::class)->status())->toBe(AvailabilityStatus::Online);
});

it('sends the reachable state to the widget, which has copy for it', function () {
    config(['support-chat.contracts.availability' => SlackPresenceAvailability::class, 'support-chat.availability.slack_user_ids' => ['U1']]);
    $this->slack->presence = ['U1' => 'away'];
    $conversation = scStart();

    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->getJson(scUrl('conversation'))
        ->assertJsonPath('availability', 'reachable');

    expect(SupportChat::text('reachable'))->not->toBe('');
});
