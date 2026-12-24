<?php

declare(strict_types=1);

namespace Support;

use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Support\Models\Ticket;

/** The facts beside a conversation, for the team. */
final class About
{
    /** @return array<string, mixed> */
    public static function of(Ticket $ticket, User $reader): array
    {
        $person = $ticket->user;
        $server = $ticket->server;
        $all = Ticket::query()->where('user_id', $ticket->user_id)->whereNull('merged_into');
        // An administrator sees every server in the panel anyway. Everybody else looks through Access, where the person allows it and the log says so.
        $looks = $reader->root_admin;

        return [
            'since' => $person?->created_at?->toAtomString(),
            'requests' => (clone $all)->count(),
            'unsolved' => (clone $all)->where('state', '!=', Ticket::SOLVED)->count(),
            'user_id' => $reader->root_admin ? $person?->id : null,
            'server' => $server === null ? null : [
                'name' => $server->name,
                'egg' => (string) $server->egg?->name,
                'state' => $looks ? Facts::now($server) : null,
                'limits' => $looks ? ['memory' => $server->memory, 'disk' => $server->disk, 'cpu' => $server->cpu] : null,
                'admin_id' => $reader->root_admin ? $server->id : null,
            ],
            'others' => $reader->root_admin && $person !== null
                ? Server::query()->where('owner_id', $person->id)->when($server, fn ($some) => $some->whereKeyNot($server->id))->orderBy('name')->limit(6)->get()->map(fn (Server $one): array => ['id' => $one->id, 'name' => $one->name, 'suspended' => $one->isSuspended()])->all()
                : [],
        ];
    }
}
