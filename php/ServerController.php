<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** Whether this server has a page "Support", and how many answers there are nobody has read. */
final class ServerController
{
    public function __invoke(Request $request, Server $server): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->can('ext.support.use', $server), 403);

        return new JsonResponse(self::known($user, $server));
    }

    /** @return array{on: bool, unread: int} */
    public static function known(User $user, Server $server): array
    {
        $on = $user->can('ext.support.use', $server) && ! Options::leavesOut($server);

        return ['on' => $on, 'unread' => $on ? Show::withUnread(Person::tickets($user)->where('server_id', $server->id), $user, false)->get()->where('unread', true)->count() : 0];
    }
}
