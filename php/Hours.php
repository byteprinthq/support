<?php

declare(strict_types=1);

namespace Support;

use Carbon\CarbonImmutable;

/** Whether somebody of the team is there now, and if not, when again. */
final class Hours
{
    /**
     * @param  array{on: bool, zone: string, days: list<array{string, string}|null>, note: string}  $hours
     * @return array{here: bool, next: string|null, note: string}
     */
    public static function at(array $hours, CarbonImmutable $moment): array
    {
        if (! $hours['on']) {
            return ['here' => true, 'next' => null, 'note' => ''];
        }
        $now = $moment->setTimezone($hours['zone']);
        for ($more = 0; $more <= 7; $more++) {
            $day = $now->startOfDay()->addDays($more);
            $times = $hours['days'][$day->dayOfWeekIso - 1] ?? null;
            if ($times === null) {
                continue;
            }
            [$from, $until] = array_map(fn (string $time): CarbonImmutable => $day->setTimeFromTimeString($time), $times);
            if ($times[1] === '23:59') {
                $until = $day->addDay();
            }
            if ($now->betweenIncluded($from, $until->subSecond())) {
                return ['here' => true, 'next' => null, 'note' => ''];
            }
            if ($now->lessThan($from)) {
                return ['here' => false, 'next' => $from->utc()->toAtomString(), 'note' => $hours['note']];
            }
        }

        return ['here' => false, 'next' => null, 'note' => $hours['note']];
    }

    /**
     * The moment after so many hours in which somebody is there. Without support hours every hour counts.
     *
     * @param  array{on: bool, zone: string, days: list<array{string, string}|null>, note: string}  $hours
     */
    public static function after(array $hours, CarbonImmutable $from, int $count): CarbonImmutable
    {
        if (! $hours['on'] || array_filter($hours['days']) === []) {
            return $from->addHours($count);
        }
        $left = $count * 3600;
        $day = $from->setTimezone($hours['zone'])->startOfDay();
        // The most a target can be is 720 hours; with one minute a day that would never end, so it ends after a year.
        for ($n = 0; $n < 366; $n++, $day = $day->addDay()) {
            $times = $hours['days'][$day->dayOfWeekIso - 1] ?? null;
            if ($times === null) {
                continue;
            }
            $begin = $day->setTimeFromTimeString($times[0])->max($from);
            $end = $times[1] === '23:59' ? $day->addDay() : $day->setTimeFromTimeString($times[1]);
            $here = max(0, $end->getTimestamp() - $begin->getTimestamp());
            if ($here >= $left) {
                return $begin->addSeconds($left)->setTimezone($from->getTimezone());
            }
            $left -= $here;
        }

        return $from->addYear();
    }

    /** @return array{here: bool, next: string|null, note: string} */
    public static function now(): array
    {
        return self::at(Options::get('hours'), CarbonImmutable::now());
    }
}
