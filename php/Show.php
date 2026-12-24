<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\User;
use Support\Models\File;
use Support\Models\Message;
use Support\Models\Seen;
use Support\Models\Ticket;

/** What leaves for the browser. The person's side and the team's side go through here, so that a note can only come out at one place. */
final class Show
{
    public const int PAGE = 50;

    /** How long somebody counts as writing after their last key. */
    private const int WRITING = 9;

    /** How long somebody counts as having it open after their page last asked. */
    private const int HERE = 15;

    /** @return array<string, mixed> one line of a list */
    public static function line(Ticket $ticket, User $reader, bool $team): array
    {
        return [
            'id' => $ticket->uuid,
            'title' => $ticket->title,
            'subject' => self::subject($ticket),
            'server' => $ticket->server_name === null ? null : ['id' => $ticket->server?->uuid, 'name' => $ticket->server->name ?? $ticket->server_name],
            'state' => $ticket->state,
            'at' => $ticket->last_at->toAtomString(),
            'made' => $ticket->created_at?->toAtomString(),
            // What a colleague has answered already is nothing new for the rest of the team.
            'unread' => $ticket->getAttribute('unread') && (! $team || $ticket->state === Ticket::OPEN),
        ] + ($team ? [
            'person' => $ticket->user?->username,
            'assigned' => $ticket->assigned === null ? null : ['id' => $ticket->assigned->id, 'name' => $ticket->assigned->username],
            'access' => $ticket->access_until?->isFuture() ?? false,
            'priority' => $ticket->priority,
            'tags' => $ticket->tags->pluck('name', 'id')->map(fn (string $name, int $id): array => ['id' => $id, 'name' => $name])->values()->all(),
            'due' => $ticket->state === Ticket::OPEN ? $ticket->due_at?->toAtomString() : null,
            'late' => $ticket->isLate(),
            'later' => $ticket->isLater() ? $ticket->later_until?->toAtomString() : null,
            'begins' => self::begins($ticket->getAttribute('newest'), $ticket->title),
        ] : ['guest' => $ticket->user_id !== $reader->id]);
    }

    /**
     * Adds whether there is something new for the reader: something the other side wrote after what they have read.
     *
     * @param  Builder<Ticket>  $tickets
     * @return Builder<Ticket>
     */
    public static function withUnread(Builder $tickets, User $reader, bool $team): Builder
    {
        return $tickets->withExists(['messages as unread' => fn (Builder $messages) => $messages
            ->where('kind', 'text')->where('side', $team ? 'person' : 'team')->where('inner', false)
            ->where(fn (Builder $by) => $by->whereNull('user_id')->orWhere('user_id', '!=', $reader->id))
            ->whereRaw('support_messages.id > coalesce((select message_id from support_seen where support_seen.ticket_id = support_messages.ticket_id and support_seen.user_id = ?), 0)', [$reader->id])]);
    }

    /**
     * Adds the first words of the newest message, for the list of the team.
     *
     * @param  Builder<Ticket>  $tickets
     * @return Builder<Ticket>
     */
    public static function withNewest(Builder $tickets): Builder
    {
        return $tickets->addSelect(['newest' => Message::query()->selectRaw('left(text, 220)')->whereColumn('ticket_id', 'support_tickets.id')->where('kind', 'text')->where('inner', false)->orderByDesc('created_at')->orderByDesc('id')->limit(1)]);
    }

    private static function begins(?string $text, string $title): string
    {
        $text = trim((string) preg_replace('~[`*_>#\s]+~u', ' ', mb_scrub((string) $text, 'UTF-8')));
        // The title is the first line of the first message. Nobody has to read it twice.
        $title = rtrim($title, '…');
        $text = $title !== '' && str_starts_with($text, $title) ? ltrim(mb_substr($text, mb_strlen($title)), ' .!?,:;') : $text;

        return mb_strimwidth($text, 0, 140, '…', 'UTF-8');
    }

    /** @return array<string, mixed> a request with its newest messages, or the ones before a given one */
    public static function ticket(Ticket $ticket, User $reader, bool $team, ?string $before = null): array
    {
        $names = $team || Options::get('names');
        $lines = Message::query()->where('ticket_id', $ticket->id)->when(! $team, fn (Builder $all) => $all->where('inner', false));
        if ($before !== null) {
            $from = (clone $lines)->where('uuid', $before)->first() ?? throw new Refused('gone', 404);
            $lines->where(fn (Builder $older) => $older->where('created_at', '<', $from->created_at)->orWhere(fn (Builder $same) => $same->where('created_at', $from->created_at)->where('id', '<', $from->id)));
        }
        $found = $lines->with('files')->orderByDesc('created_at')->orderByDesc('id')->limit(self::PAGE + 1)->get();
        $messages = $found->take(self::PAGE)->reverse()->values()->map(fn (Message $message): array => self::message($message, $ticket, $reader, $team, $names))->all();
        if ($before !== null) {
            return ['messages' => $messages, 'more' => $found->count() > self::PAGE];
        }
        $own = $ticket->user_id === $reader->id;
        $access = Access::open($ticket);

        return self::line($ticket, $reader, $team) + [
            'rev' => self::rev($ticket, $team),
            'answers' => $ticket->answers,
            'messages' => $messages,
            'more' => $found->count() > self::PAGE,
            'solved_at' => $ticket->solved_at?->toAtomString(),
            'rating' => $ticket->rating,
            'rating_text' => $team || $own ? $ticket->rating_text : null,
            'access_until' => $access === null ? null : $ticket->access_until?->toAtomString(),
            'writing' => self::writing($ticket, $reader, $team),
            'guests' => $ticket->guests()->with('user')->get()->map(fn ($guest): ?string => $guest->user?->username)->filter()->values()->all(),
        ] + ($team ? ['person_language' => $ticket->user?->language] : [
            'due' => $ticket->state === Ticket::OPEN ? $ticket->due_at?->toAtomString() : null,
            'first' => $ticket->answered_at === null,
            'may' => [
                'access' => $own && Options::get('access') && $ticket->server !== null && Access::mayGive($reader, $ticket->server),
                'facts' => $ticket->server !== null && $reader->can('ext.support.use', $ticket->server),
                'guests' => $own && $ticket->server !== null && $reader->can('user.read', $ticket->server),
                'rate' => $own && Options::get('rating'),
                'delete' => $own && Options::get('own_delete'),
            ],
        ]);
    }

    /** Small enough to be asked every few seconds: whether there is anything new, and who is writing. */
    public static function now(Ticket $ticket, User $reader, bool $team): array
    {
        return ['rev' => self::rev($ticket, $team), 'writing' => self::writing($ticket, $reader, $team)];
    }

    /** Who of the team has the request open at the moment, apart from the reader. @return list<string> */
    public static function here(Ticket $ticket, User $reader): array
    {
        $key = "support:here:{$ticket->id}";
        $now = [];
        Cache::lock("$key:lock", 3)->get(function () use ($key, $reader, &$now): void {
            $now = array_filter((array) Cache::get($key, []), fn (array $one): bool => $one['until'] > time());
            $now[$reader->id] = ['name' => $reader->username, 'until' => time() + self::HERE];
            Cache::put($key, $now, self::HERE * 2);
        });
        $now = $now ?: array_filter((array) Cache::get($key, []), fn (array $one): bool => $one['until'] > time());

        return array_values(array_column(array_diff_key($now, [$reader->id => 1]), 'name'));
    }

    public static function gone(Ticket $ticket, User $reader): void
    {
        $key = "support:here:{$ticket->id}";
        Cache::lock("$key:lock", 3)->get(fn () => Cache::put($key, array_diff_key((array) Cache::get($key, []), [$reader->id => 1]), self::HERE * 2));
    }

    public static function writes(Ticket $ticket, User $writer, bool $team, bool $inner = false): void
    {
        Cache::lock("support:writing-lock:{$ticket->id}", 3)->get(function () use ($ticket, $writer, $team, $inner): void {
            $key = "support:writing:{$ticket->id}";
            $now = self::stillWriting($ticket);
            $now[$writer->id] = ['name' => $writer->username, 'team' => $team, 'inner' => $inner, 'until' => time() + self::WRITING];
            Cache::put($key, $now, self::WRITING * 2);
        });
    }

    public static function doneWriting(Ticket $ticket, User $writer): void
    {
        $now = self::stillWriting($ticket);
        unset($now[$writer->id]);
        Cache::put("support:writing:{$ticket->id}", $now, self::WRITING * 2);
    }

    /** @return list<array{name: string|null, team: bool}> */
    private static function writing(Ticket $ticket, User $reader, bool $team): array
    {
        $names = $team || Options::get('names');
        $others = array_diff_key(self::stillWriting($ticket), [$reader->id => 1]);
        // That somebody writes a note is nothing for the person.
        $others = array_filter($others, fn (array $one): bool => $team || ! $one['inner']);

        return array_values(array_map(fn (array $one): array => ['name' => $names || ! $one['team'] ? $one['name'] : null, 'team' => $one['team']], $others));
    }

    /** @return array<int, array{name: string, team: bool, inner: bool, until: int}> */
    private static function stillWriting(Ticket $ticket): array
    {
        return array_filter((array) Cache::get("support:writing:{$ticket->id}", []), fn (array $one): bool => $one['until'] > time());
    }

    private static function rev(Ticket $ticket, bool $team): int
    {
        return $team ? $ticket->rev + $ticket->team_rev : $ticket->rev;
    }

    private static function subject(Ticket $ticket): string
    {
        return $ticket->subject === null ? $ticket->subject_name : Subjects::name($ticket->subject);
    }

    /** @return array<string, mixed> */
    private static function message(Message $message, Ticket $ticket, User $reader, bool $team, bool $names): array
    {
        $data = $message->kind === 'facts' && ! $team ? Facts::readable($message, $ticket->server, $reader) : array_diff_key($message->data ?? [], ['ids' => 1]);

        return [
            'id' => $message->uuid,
            'kind' => $message->kind,
            'inner' => $message->inner,
            'side' => $message->side,
            'mine' => $message->user_id === $reader->id,
            // null: the team without names, or somebody whose account is gone.
            'name' => $names || $message->side !== 'team' ? $message->name : null,
            'text' => $message->text,
            'data' => $data ?: null,
            'at' => $message->created_at->toAtomString(),
            'files' => $message->files->map(fn (File $file): array => ['id' => $file->uuid, 'name' => $file->name, 'kind' => $file->kind, 'size' => $file->size, 'width' => $file->width, 'height' => $file->height])->all(),
        ];
    }

    public static function seen(Ticket $ticket, User $reader): void
    {
        if (Seen::query()->where(['ticket_id' => $ticket->id, 'user_id' => $reader->id])->value('message_id') !== $ticket->messages()->max('id')) {
            Desk::see($ticket, $reader);
        }
    }
}
