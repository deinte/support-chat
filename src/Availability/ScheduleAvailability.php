<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Availability;

use Carbon\CarbonImmutable;
use Deinte\SupportChat\Contracts\Availability;
use Deinte\SupportChat\Enums\AvailabilityStatus;

/**
 * Online inside the configured opening hours, away outside them, unknown when
 * no hours are configured.
 *
 * `availability.hours` is an array keyed mon..sun with a [from, until] pair or
 * null, or the same as a string: "mon-fri 09:00-17:30; sat 10:00-12:00".
 */
final class ScheduleAvailability implements Availability
{
    private const DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

    public function status(): AvailabilityStatus
    {
        $hours = self::parse(config('support-chat.availability.hours'));

        if ($hours === []) {
            return AvailabilityStatus::Unknown;
        }

        $now = CarbonImmutable::now((string) config('support-chat.availability.timezone', 'UTC'));
        $today = $hours[self::DAYS[$now->dayOfWeekIso - 1]] ?? null;

        if ($today === null) {
            return AvailabilityStatus::Away;
        }

        $time = $now->format('H:i');

        return $time >= $today[0] && $time < $today[1]
            ? AvailabilityStatus::Online
            : AvailabilityStatus::Away;
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function parse(mixed $hours): array
    {
        if (is_string($hours)) {
            $hours = self::parseString($hours);
        }

        if (! is_array($hours)) {
            return [];
        }

        $parsed = [];

        foreach ($hours as $day => $range) {
            $day = strtolower(substr((string) $day, 0, 3));

            if (! in_array($day, self::DAYS, true) || ! is_array($range) || count($range) !== 2) {
                continue;
            }

            [$from, $until] = array_values(array_map(fn ($time) => self::normaliseTime((string) $time), $range));

            if ($from !== null && $until !== null && $from < $until) {
                $parsed[$day] = [$from, $until];
            }
        }

        return $parsed;
    }

    /** @return array<string, array{0: string, 1: string}> */
    private static function parseString(string $hours): array
    {
        $parsed = [];

        foreach (preg_split('/[;,]/', $hours) ?: [] as $rule) {
            if (! preg_match('/^\s*([a-z]{3})(?:\s*-\s*([a-z]{3}))?\s+(\d{1,2}:\d{2})\s*-\s*(\d{1,2}:\d{2})\s*$/i', $rule, $m)) {
                continue;
            }

            $start = array_search(strtolower($m[1]), self::DAYS, true);
            $end = $m[2] !== '' ? array_search(strtolower($m[2]), self::DAYS, true) : $start;

            if ($start === false || $end === false) {
                continue;
            }

            for ($i = $start; $i <= $end; $i++) {
                $parsed[self::DAYS[$i]] = [$m[3], $m[4]];
            }
        }

        return $parsed;
    }

    private static function normaliseTime(string $time): ?string
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', trim($time), $m) || (int) $m[1] > 24 || (int) $m[2] > 59) {
            return null;
        }

        return sprintf('%02d:%02d', $m[1], $m[2]);
    }
}
