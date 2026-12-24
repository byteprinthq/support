<?php

declare(strict_types=1);

namespace Support;

use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Support\Models\Article;
use Support\Models\Subject;
use Support\Models\Ticket;

/** What the last 30 days say. About requests, never about how much one of the team did. */
final class Numbers
{
    /** Fewer answered requests than this say nothing about what people can expect. */
    private const int ENOUGH = 5;

    /** @return array<string, mixed> */
    public static function all(): array
    {
        $since = CarbonImmutable::now()->subDays(30);
        // Plain rows: thousands of requests as models with their dates would take seconds.
        $made = self::rows($since->subDays(30));
        [$now, $before] = $made->partition(fn (object $one): bool => $one->made > $since->getTimestamp());
        $subjects = Subject::query()->get()->keyBy('id');
        $open = fn (): Builder => self::asked()->where('state', Ticket::OPEN);
        $ratings = self::asked()->where('solved_at', '>', $since)->whereNotNull('rating')->select('rating', DB::raw('count(*) as many'))->groupBy('rating')->pluck('many', 'rating');
        $zone = (string) (Options::get('hours.on') ? Options::get('hours.zone') : config('app.timezone'));
        $hours = array_fill(0, 24, 0);
        $there = new DateTimeZone($zone);
        foreach ($now as $one) {
            $hours[(int) (new DateTimeImmutable("@$one->made"))->setTimezone($there)->format('G')]++;
        }

        return [
            'open' => $open()->count(),
            'nobody' => $open()->whereNull('assigned_id')->count(),
            'waiting' => self::asked()->where('state', Ticket::WAITING)->count(),
            'new' => $now->count(),
            'new_before' => $before->count(),
            'solved' => self::asked()->where('solved_at', '>', $since)->count(),
            // Half of all people waited less than this. One forgotten request does not spoil it, unlike an average.
            'first_answer' => self::median($now),
            'first_before' => self::median($before),
            'ratings' => ['good' => (int) ($ratings['good'] ?? 0), 'okay' => (int) ($ratings['okay'] ?? 0), 'bad' => (int) ($ratings['bad'] ?? 0)],
            'subjects' => $now->groupBy(fn (object $one): string => isset($subjects[$one->subject_id]) ? Subjects::name($subjects[$one->subject_id]) : (string) $one->subject_name)
                ->map(fn (Collection $some, string $name): array => ['name' => $name, 'count' => $some->count(), 'first' => self::median($some), 'bad' => $some->where('rating', 'bad')->count()])
                ->sortByDesc('count')->take(8)->values()->all(),
            'hours' => $hours,
            'zone' => $zone,
            'helped' => (int) Article::query()->sum('helped'),
        ];
    }

    /** Seconds until the first answer in half of the requests, or null when there were too few. */
    public static function usual(): ?int
    {
        $found = (int) Cache::remember('support:usual', 600, function (): int {
            $some = self::rows(CarbonImmutable::now()->subDays(30))->whereNotNull('wait');

            return $some->count() < self::ENOUGH ? -1 : (int) self::median($some);
        });

        return $found < 0 ? null : $found;
    }

    /** @return Builder<Ticket> */
    private static function asked(): Builder
    {
        return Ticket::query()->whereNull('merged_into');
    }

    /** @return Collection<int, object> made: when, wait: seconds until the first answer or null */
    private static function rows(CarbonImmutable $since): Collection
    {
        return self::asked()->where('created_at', '>', $since)->toBase()->get(['subject_id', 'subject_name', 'created_at', 'answered_at', 'rating'])->each(function (object $one): void {
            // Both are written in the zone of the panel, which is the one PHP reads them in.
            $one->made = (int) strtotime($one->created_at);
            $one->wait = $one->answered_at === null ? null : max(0, (int) strtotime($one->answered_at) - $one->made);
        });
    }

    /** @param Collection<int, object> $some */
    private static function median(Collection $some): ?int
    {
        $waits = $some->pluck('wait')->whereNotNull();

        return $waits->isEmpty() ? null : (int) $waits->median();
    }
}
