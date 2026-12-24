<?php

declare(strict_types=1);

namespace Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Support\Events\RequestAnswered;
use Support\Events\RequestOpened;
use Support\Events\RequestReopened;
use Support\Events\RequestSolved;
use Support\Models\File;
use Support\Models\Guest;
use Support\Models\Message;
use Support\Models\Seen;
use Support\Models\Subject;
use Support\Models\Ticket;

/** Everything that changes a request. Who may do it is decided before, in the controllers. */
final class Desk
{
    /**
     * @param  list<array<string, string>>  $answers
     * @param  list<array<string, mixed>>  $files
     * @param  array<string, mixed>|null  $facts
     */
    public static function open(User $person, Subject $subject, ?Server $server, string $text, array $answers, array $files, ?array $facts): Ticket
    {
        $ticket = self::keeping(function (array &$kept) use ($person, $subject, $server, $text, $answers, $files, $facts): Ticket {
            $ticket = Ticket::query()->create([
                'uuid' => (string) Str::uuid(), 'user_id' => $person->id, 'server_id' => $server?->id, 'server_name' => $server?->name,
                'subject_id' => $subject->id, 'subject_name' => Subjects::name($subject, 'en'), 'title' => self::title($text), 'answers' => $answers,
                'state' => Ticket::OPEN, 'last_at' => now(), 'priority' => $subject->priority ?? 1, 'due_at' => self::due($subject),
            ]);
            $message = self::add($ticket, ['kind' => 'text', 'side' => 'person', 'text' => $text], $person);
            foreach ($files as $file) {
                $kept[] = Store::keep($message, $file);
            }
            if ($facts) {
                self::add($ticket, ['kind' => 'facts', 'side' => 'person', 'data' => $facts], $person);
            }
            if (trim((string) $subject->first) !== '') {
                // Says at once what helps in most cases. It is no answer of a person, so the clock goes on.
                self::add($ticket, ['kind' => 'text', 'side' => 'team', 'text' => self::filled((string) $subject->first, $ticket, null), 'data' => ['auto' => true]], null);
            }
            self::see($ticket, $person);
            if (($to = Give::next($subject)) !== null) {
                $ticket->update(['assigned_id' => $to->id]);
                self::event($ticket, 'given', null, 'system', true, ['to' => $to->username, 'ids' => [$to->id]]);
            }

            return $ticket;
        });
        Tell::later($ticket->messages()->where('kind', 'text')->orderBy('id')->firstOrFail());
        self::say(new RequestOpened($ticket->uuid, $person->id, $server?->uuid));

        return $ticket;
    }

    /**
     * @param  'person'|'team'  $side
     * @param  list<array<string, mixed>>  $files
     * @param  bool  $inner  a note only the team sees
     * @param  string|null  $then  the state after an answer of the team
     */
    public static function write(Ticket $ticket, User $writer, string $side, string $text, array $files = [], bool $inner = false, ?string $then = null, ?string $through = null): Message
    {
        $again = false;
        $message = self::keeping(function (array &$kept) use ($ticket, $writer, $side, $text, $files, $inner, $then, $through, &$again): Message {
            $ticket = self::lock($ticket);
            $message = self::add($ticket, ['kind' => 'text', 'side' => $side, 'text' => $text, 'inner' => $inner, 'data' => $through === null ? null : ['through' => $through]], $writer);
            foreach ($files as $file) {
                $kept[] = Store::keep($message, $file);
            }
            if (! $inner) {
                $again = $ticket->state === Ticket::SOLVED && $then !== Ticket::SOLVED;
                $ticket->fill(['last_at' => $message->created_at, 'state' => $side === 'person' ? Ticket::OPEN : ($then === Ticket::OPEN ? Ticket::OPEN : Ticket::WAITING)]);
                if ($again) {
                    $ticket->fill(['solved_at' => null, 'rating' => null, 'rating_text' => null]);
                    self::event($ticket, 'opened', $writer, $side);
                }
                if ($side === 'team') {
                    $ticket->answered_at ??= $message->created_at;
                    $ticket->fill(['due_at' => null, 'late_at' => null, 'reminded_at' => null]);
                } else {
                    // A second message does not make the first one wait longer.
                    $ticket->due_at ??= self::due($ticket->subject);
                    $ticket->fill(['later_until' => null, 'reminded_at' => null]);
                }
                $ticket->save();
            }
            self::see($ticket, $writer);

            return $message;
        });
        if (! $inner) {
            Tell::later($message);
            self::say(new RequestAnswered($ticket->uuid, $ticket->user_id, $ticket->server?->uuid, $side === 'team'));
            if ($again) {
                self::say(new RequestReopened($ticket->uuid, $ticket->user_id, $ticket->server?->uuid));
            }
        }
        if ($then === Ticket::SOLVED && ! $inner) {
            self::solve($ticket, $writer, 'team', quietly: true);
        }

        return $message;
    }

    /** @param 'person'|'team'|'quiet' $how */
    public static function solve(Ticket $ticket, ?User $by, string $how, bool $quietly = false): void
    {
        $event = DB::transaction(function () use ($ticket, $by, $how): ?Message {
            $ticket = self::lock($ticket);
            if ($ticket->state === Ticket::SOLVED) {
                return null;
            }
            self::endAccess($ticket, null);
            $ticket->update(['state' => Ticket::SOLVED, 'solved_at' => now(), 'later_until' => null, 'due_at' => null, 'late_at' => null, 'reminded_at' => null]);

            return self::event($ticket, $how === 'quiet' ? 'quiet' : 'solved', $by, $how === 'quiet' ? 'system' : $how);
        });
        if ($event !== null) {
            if ($how !== 'person' && ! $quietly) {
                Tell::later($event);
            }
            self::say(new RequestSolved($ticket->uuid, $ticket->user_id, $ticket->server?->uuid, $how));
        }
    }

    /** @param 'person'|'team' $side */
    public static function reopen(Ticket $ticket, User $by, string $side): void
    {
        $done = DB::transaction(function () use ($ticket, $by, $side): bool {
            $ticket = self::lock($ticket);
            if ($ticket->state !== Ticket::SOLVED) {
                return false;
            }
            $ticket->update(['state' => Ticket::OPEN, 'solved_at' => null, 'rating' => null, 'rating_text' => null, 'last_at' => now(), 'due_at' => $side === 'person' ? self::due($ticket->subject) : null]);
            self::event($ticket, 'opened', $by, $side);

            return true;
        });
        if ($done) {
            self::say(new RequestReopened($ticket->uuid, $ticket->user_id, $ticket->server?->uuid));
        }
    }

    public static function rate(Ticket $ticket, string $rating, string $text): void
    {
        DB::transaction(function () use ($ticket, $rating, $text): void {
            $ticket = self::lock($ticket);
            if ($ticket->state !== Ticket::SOLVED) {
                throw new Refused('not_solved', 409);
            }
            $ticket->update(['rating' => $rating, 'rating_text' => $text === '' ? null : $text, 'rev' => $ticket->rev + 1]);
        });
    }

    public static function assign(Ticket $ticket, ?User $to, User $by): void
    {
        $new = DB::transaction(function () use ($ticket, $to, $by): bool {
            $ticket = self::lock($ticket);
            if ($ticket->assigned_id === $to?->id) {
                return false;
            }
            $ticket->update(['assigned_id' => $to?->id]);
            self::event($ticket, $to === null ? 'unassigned' : 'assigned', $by, 'team', true, $to === null ? [] : ['to' => $to->username, 'ids' => [$to->id]]);

            return true;
        });
        // Whoever takes it themselves knows.
        if ($new && $to !== null && $to->id !== $by->id) {
            Tell::assigned($ticket, $to, $by);
        }
    }

    public static function priority(Ticket $ticket, int $to, User $by): void
    {
        DB::transaction(function () use ($ticket, $to, $by): void {
            $ticket = self::lock($ticket);
            if ($ticket->priority !== $to) {
                $ticket->update(['priority' => $to]);
                self::event($ticket, 'priority', $by, 'team', true, ['level' => $to]);
            }
        });
    }

    /** Out of the way until then, for the whole team. Null: back at once. */
    public static function later(Ticket $ticket, ?CarbonImmutable $until, User $by): void
    {
        DB::transaction(function () use ($ticket, $until, $by): void {
            $ticket = self::lock($ticket);
            if ($ticket->state === Ticket::SOLVED) {
                throw new Refused('later_solved', 409);
            }
            if ($until === null && ! $ticket->isLater()) {
                return;
            }
            $ticket->update(['later_until' => $until]);
            self::event($ticket, $until === null ? 'later_end' : 'later', $by, 'team', true, $until === null ? [] : ['until' => $until->toAtomString()]);
        });
    }

    /** @param list<int> $add @param list<int> $remove */
    public static function tags(Ticket $ticket, array $add, array $remove): void
    {
        DB::transaction(function () use ($ticket, $add, $remove): void {
            $ticket = self::lock($ticket);
            $changed = count($ticket->tags()->syncWithoutDetaching($add)['attached']) + $ticket->tags()->detach($remove ?: [0]);
            if ($changed > 0) {
                $ticket->increment('team_rev');
            }
        });
    }

    /** Values in a ready answer: {name}, {server}, {me}, {panel}. */
    public static function filled(string $text, Ticket $ticket, ?User $me): string
    {
        $panel = (string) config('app.name');

        return strtr($text, ['{name}' => (string) $ticket->user?->username, '{server}' => $ticket->server_name ?? '-', '{me}' => $me->username ?? $panel, '{panel}' => $panel]);
    }

    private static function due(?Subject $subject): ?CarbonImmutable
    {
        $hours = $subject->target_hours ?? Options::get('target_hours');

        return $hours > 0 ? Hours::after(Options::get('hours'), CarbonImmutable::now(), (int) $hours) : null;
    }

    /** The messages of one request move into another one of the same person. */
    public static function merge(Ticket $from, Ticket $into, User $by): void
    {
        DB::transaction(function () use ($from, $into, $by): void {
            // Always in the same order, so that two merges cannot wait for each other.
            $both = Ticket::query()->whereKey([$from->id, $into->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            [$from, $into] = [$both->get($from->id), $both->get($into->id)];
            if ($from === null || $into === null || $from->id === $into->id || $from->merged_into !== null || $into->merged_into !== null) {
                throw new Refused('merged', 409);
            }
            if ($from->user_id !== $into->user_id) {
                throw new Refused('merge_people');
            }
            // Whoever was let into one conversation was not let into the other.
            if ($into->guests()->whereNotIn('user_id', $from->guests()->select('user_id'))->exists()) {
                throw new Refused('merge_guests');
            }
            self::endAccess($from, $by);
            $from->messages()->update(['ticket_id' => $into->id]);
            Seen::query()->where('ticket_id', $from->id)->delete();
            $into->fill(['last_at' => max($from->last_at, $into->last_at), 'created_at' => min($from->created_at, $into->created_at)]);
            $into->priority = max($from->priority, $into->priority);
            $into->due_at = collect([$from->due_at, $into->due_at])->filter()->min();
            $into->tags()->syncWithoutDetaching($from->tags()->pluck('support_tags.id')->all());
            $into->answered_at = collect([$from->answered_at, $into->answered_at])->filter()->min();
            if ($from->state === Ticket::OPEN && $into->state !== Ticket::OPEN) {
                $into->fill(['state' => Ticket::OPEN, 'solved_at' => null, 'rating' => null, 'rating_text' => null]);
            }
            $into->save();
            self::event($into, 'merged', $by, 'team', false, ['title' => $from->title]);
            // An old link to it leads to the other one. Those that led here go on as well.
            Ticket::query()->where('merged_into', $from->id)->update(['merged_into' => $into->id]);
            $from->update(['merged_into' => $into->id, 'state' => Ticket::SOLVED, 'solved_at' => now(), 'due_at' => null, 'later_until' => null, 'rev' => $from->rev + 1]);
        });
    }

    public static function giveAccess(Ticket $ticket, User $by, int $hours): void
    {
        DB::transaction(function () use ($ticket, $by, $hours): void {
            $ticket = self::lock($ticket);
            $server = $ticket->server;
            if ($ticket->state === Ticket::SOLVED || $server === null) {
                throw new Refused('no_access', 409);
            }
            $until = CarbonImmutable::now()->addHours($hours);
            $ticket->update(['access_by' => $by->id, 'access_until' => $until]);
            self::event($ticket, 'access', $by, 'person', false, ['until' => $until->toAtomString()]);
            Activity::event('server:support.access')->subject($server)->withRequestMetadata()->property(['hours' => $hours])->log();
        });
    }

    public static function takeAccess(Ticket $ticket, ?User $by): void
    {
        DB::transaction(fn () => self::endAccess(self::lock($ticket), $by));
    }

    /** @param list<int> $people */
    public static function guests(Ticket $ticket, array $people, User $by): void
    {
        DB::transaction(function () use ($ticket, $people, $by): void {
            $ticket = self::lock($ticket);
            $before = $ticket->guests()->pluck('user_id')->all();
            [$new, $gone] = [array_values(array_diff($people, $before)), array_values(array_diff($before, $people))];
            if ($gone !== []) {
                $ticket->guests()->whereIn('user_id', $gone)->delete();
                Seen::query()->where('ticket_id', $ticket->id)->whereIn('user_id', $gone)->delete();
                self::event($ticket, 'guests_out', $by, 'person', false, self::who($gone));
            }
            foreach ($new as $id) {
                Guest::query()->create(['ticket_id' => $ticket->id, 'user_id' => $id]);
            }
            if ($new !== []) {
                self::event($ticket, 'guests_in', $by, 'person', false, self::who($new));
            }
        });
    }

    /** Somebody has no access to the server any more. The invitation ends for good: coming back to the server does not bring it back. */
    public static function lose(Guest $guest): void
    {
        DB::transaction(function () use ($guest): void {
            $ticket = Ticket::query()->lockForUpdate()->find($guest->ticket_id);
            if ($ticket === null || Guest::query()->whereKey($guest->id)->delete() === 0) {
                return;
            }
            Seen::query()->where(['ticket_id' => $ticket->id, 'user_id' => $guest->user_id])->delete();
            if ($ticket->merged_into === null) {
                self::event($ticket, 'guests_out', null, 'system', false, self::who([$guest->user_id]));
            }
        });
    }

    /** @param list<int> $people @return array{who: string, ids: list<int>} the names, and whose they are: the names go when the account goes */
    private static function who(array $people): array
    {
        $all = User::query()->whereKey($people)->orderBy('username')->get(['id', 'username']);

        return ['who' => $all->pluck('username')->implode(', '), 'ids' => $all->pluck('id')->all()];
    }

    public static function facts(Ticket $ticket, User $by, array $facts): void
    {
        DB::transaction(function () use ($ticket, $by, $facts): void {
            $ticket = self::lock($ticket);
            self::add($ticket, ['kind' => 'facts', 'side' => 'person', 'data' => $facts], $by);
            self::see($ticket, $by);
        });
    }

    /** For good, with everything that belongs to it. */
    public static function delete(Ticket $ticket): void
    {
        $files = DB::transaction(function () use ($ticket) {
            $all = Ticket::query()->whereKey($ticket->id)->orWhere('merged_into', $ticket->id)->pluck('id');
            $files = File::query()->whereHas('message', fn ($message) => $message->whereIn('ticket_id', $all))->get();
            // The database takes messages, files, guests and marks along with the request.
            Ticket::query()->whereKey($all)->delete();

            return $files;
        });
        Store::drop($files);
    }

    /** What somebody has read. Their own message counts as read. */
    public static function see(Ticket $ticket, User $reader): void
    {
        $last = (int) Message::query()->where('ticket_id', $ticket->id)->max('id');
        Seen::query()->upsert([['ticket_id' => $ticket->id, 'user_id' => $reader->id, 'message_id' => $last]], ['ticket_id', 'user_id'], ['message_id']);
    }

    public static function lock(Ticket $ticket): Ticket
    {
        $now = Ticket::query()->lockForUpdate()->find($ticket->id) ?? throw new Refused('gone', 404);
        if ($now->merged_into !== null) {
            throw new Refused('merged', 409);
        }

        return $now;
    }

    /** @param array<string, mixed> $data */
    private static function event(Ticket $ticket, string $what, ?User $by, string $side, bool $inner = false, array $data = []): Message
    {
        return self::add($ticket, ['kind' => 'event', 'side' => $side, 'inner' => $inner, 'text' => $what, 'data' => $data], $by);
    }

    /** @param array<string, mixed> $values */
    private static function add(Ticket $ticket, array $values, ?User $by): Message
    {
        $message = $ticket->messages()->create($values + ['uuid' => (string) Str::uuid(), 'user_id' => $by?->id, 'name' => $by?->username, 'text' => '', 'inner' => false]);
        $ticket->increment(($values['inner'] ?? false) ? 'team_rev' : 'rev');

        return $message;
    }

    private static function endAccess(Ticket $ticket, ?User $by): void
    {
        if ($ticket->access_until === null) {
            return;
        }
        $server = $ticket->server;
        $ticket->update(['access_until' => null, 'access_by' => null]);
        self::event($ticket, 'access_end', $by, $by === null ? 'system' : ($by->id === $ticket->user_id ? 'person' : 'team'));
        if ($server !== null) {
            $log = Activity::event('server:support.access-end')->subject($server);
            ($by === null ? $log : $log->actor($by))->log();
        }
    }

    /** The first line, for lists. */
    private static function title(string $text): string
    {
        foreach (explode("\n", (string) preg_replace('~[`*_>#]+~u', '', $text)) as $line) {
            $line = trim((string) preg_replace('~\s+~u', ' ', $line));
            if ($line !== '') {
                return Str::limit($line, 110, '…');
            }
        }

        return '?';
    }

    /**
     * Runs a change that also writes files, and takes the files away again when the change does not come about.
     *
     * @template T
     *
     * @param  callable(list<File>&): T  $change
     * @return T
     */
    private static function keeping(callable $change): mixed
    {
        $kept = [];
        try {
            return DB::transaction(function () use ($change, &$kept): mixed {
                return $change($kept);
            });
        } catch (\Throwable $problem) {
            Store::drop($kept);
            throw $problem;
        }
    }

    /** Whoever listens and stumbles does not stop somebody from getting help. */
    private static function say(object $event): void
    {
        rescue(fn () => event($event));
    }
}
