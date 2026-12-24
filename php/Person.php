<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Support\Models\File;
use Support\Models\Guest;
use Support\Models\Message;
use Support\Models\Ticket;

/** What one person may see and do on the side of those who ask. */
final class Person
{
    /**
     * Their own requests, and those they were let into as long as they still have access to the server.
     *
     * @return Builder<Ticket>
     */
    public static function tickets(User $user): Builder
    {
        return Ticket::query()->where(fn (Builder $any) => $any->where('support_tickets.user_id', $user->id)->orWhere(fn (Builder $guest) => $guest
            ->whereHas('guests', fn (Builder $guests) => $guests->where('user_id', $user->id))
            ->whereIn('server_id', $user->accessibleServers()->select('servers.id'))));
    }

    /** The request with this name, or "there is none" for everybody else. */
    public static function ticket(User $user, string $uuid): Ticket
    {
        return self::tickets($user)->where('uuid', $uuid)->first() ?? throw new Refused('gone', 404);
    }

    public static function own(User $user, string $uuid): Ticket
    {
        $ticket = self::ticket($user, $uuid);
        if ($ticket->user_id !== $user->id) {
            throw new Refused('not_yours', 403);
        }

        return $ticket;
    }

    /**
     * Invitations of people who have no access to the server any more.
     *
     * @return Builder<Guest>
     */
    public static function lost(): Builder
    {
        return Guest::query()->whereDoesntHave('ticket.server', fn (Builder $server) => $server->where(fn (Builder $any) => $any->whereColumn('servers.owner_id', 'support_guests.user_id')
            ->orWhereHas('subusers', fn (Builder $subusers) => $subusers->whereColumn('subusers.user_id', 'support_guests.user_id'))));
    }

    public static function isGuest(User $user, Ticket $ticket): bool
    {
        return $ticket->user_id !== $user->id && self::tickets($user)->whereKey($ticket->id)->exists();
    }

    /** @return Collection<int, Server> the servers this person can ask about */
    public static function servers(User $user): Collection
    {
        return $user->accessibleServers()->orderBy('servers.name')->with('egg')->get()
            ->filter(fn (Server $server): bool => $user->can('ext.support.use', $server) && ! Options::leavesOut($server))->values();
    }

    public static function server(User $user, mixed $uuid): Server
    {
        $server = is_string($uuid) ? Server::query()->where('uuid', $uuid)->first() : null;
        if ($server === null || ! $user->can('ext.support.use', $server) || Options::leavesOut($server)) {
            throw new Refused('server_none', field: 'server');
        }

        return $server;
    }

    /** @return Collection<int, User> who else has access to the server of a request, for the one who may see that list anyway */
    public static function besides(User $user, Ticket $ticket): Collection
    {
        $server = $ticket->server;
        if ($server === null || ! $user->can('user.read', $server)) {
            return collect();
        }

        return User::query()->where(fn (Builder $any) => $any->whereIn('id', $server->subusers()->select('user_id'))->orWhere('id', $server->owner_id))
            ->where('id', '!=', $ticket->user_id)->orderBy('username')->get();
    }

    public static function mayOpen(User $user): void
    {
        $mine = Ticket::query()->where('user_id', $user->id);
        $open = Options::get('max_open');
        if ((clone $mine)->where('state', '!=', Ticket::SOLVED)->count() >= $open) {
            throw new Refused('too_many_open', 429, ['count' => $open]);
        }
        $day = Options::get('max_new_day');
        if ((clone $mine)->where('created_at', '>', now()->subDay())->count() >= $day) {
            throw new Refused('too_many_new', 429, ['count' => $day]);
        }
    }

    public static function mayWrite(User $user): void
    {
        $most = Options::get('max_messages_hour');
        if (Message::query()->where(['user_id' => $user->id, 'side' => 'person'])->whereIn('kind', ['text', 'facts'])->where('created_at', '>', now()->subHour())->count() >= $most) {
            throw new Refused('too_many_messages', 429, ['count' => $most]);
        }
    }

    public static function maySend(User $user, int $bytes): void
    {
        $most = Options::get('files.day_mb');
        if ($bytes > 0 && $bytes + (int) File::query()->where('user_id', $user->id)->where('created_at', '>', now()->subDay())->sum('size') > $most * 1024 * 1024) {
            throw new Refused('too_much_day', 429, ['size' => $most], 'files');
        }
    }
}
