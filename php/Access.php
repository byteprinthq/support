<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Support\Facades\Cache;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Exceptions\Http\Server\FileSizeTooLargeException;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Support\Models\Ticket;

/**
 * The look into a server a person allows for a while. It is a look and nothing else: there is no way in here to change anything.
 * The team never sees more than the person who allowed it may see, and that is asked again each time.
 */
final class Access
{
    private const int LARGEST = 256 * 1024;

    public static function mayGive(User $user, Server $server): bool
    {
        return $user->can('ext.support.access', $server) && ($user->can('websocket.connect', $server) || self::files($user, $server));
    }

    /** @return array{server: Server, by: User}|null */
    public static function open(Ticket $ticket): ?array
    {
        $server = $ticket->server;
        if ($ticket->state === Ticket::SOLVED || ! Options::get('access') || $ticket->access_until === null || $ticket->access_until->isPast() || $server === null) {
            return null;
        }
        $by = User::query()->find($ticket->access_by);

        return $by !== null && self::mayGive($by, $server) ? ['server' => $server, 'by' => $by] : null;
    }

    /** @return array<string, mixed> */
    public static function server(Ticket $ticket, User $reader): array
    {
        ['server' => $server, 'by' => $by] = self::enter($ticket, $reader);
        $console = $by->can('websocket.connect', $server);

        return Facts::take($server, $console ? (int) Options::get('console_lines') : 0) + [
            'name' => $server->name,
            'address' => $server->allocation === null ? null : ($server->allocation->ip_alias ?: $server->allocation->ip).':'.$server->allocation->port,
            'may' => ['console' => $console, 'files' => self::files($by, $server)],
        ];
    }

    /** @return array{path: string, entries: list<array{name: string, folder: bool, size: int, at: string|null}>, more: bool} */
    public static function folder(Ticket $ticket, User $reader, string $path): array
    {
        $server = self::enterFiles($ticket, $reader);
        $path = self::path($path);
        $hidden = Hidden::of($server);
        self::refuseHidden($hidden, $path, true);
        $entries = [];
        foreach (self::listing($server, $path) as $one) {
            $name = $one['name'] ?? '';
            $folder = ! ($one['file'] ?? true);
            if ($name !== '' && ! self::isClosed($hidden, ltrim("$path/$name", '/'), $folder)) {
                $entries[] = ['name' => $name, 'folder' => $folder, 'size' => $one['size'] ?? 0, 'at' => $one['modified'] ?? null];
            }
        }
        usort($entries, fn (array $a, array $b): int => [$b['folder'], strtolower($a['name'])] <=> [$a['folder'], strtolower($b['name'])]);

        return ['path' => $path, 'entries' => array_slice($entries, 0, 500), 'more' => count($entries) > 500];
    }

    /** @return array{path: string, text: string, hidden: int} */
    public static function file(Ticket $ticket, User $reader, string $path): array
    {
        $server = self::enterFiles($ticket, $reader);
        $path = self::path($path);
        self::refuseHidden(Hidden::of($server), $path, false);
        // Wings has the same answer for a file that is not there as for trouble of its own, and writes an error into its log. The folder is asked first.
        $folder = dirname($path);
        $there = array_find(self::listing($server, $folder === '.' ? '' : $folder), fn (array $one): bool => ($one['name'] ?? '') === basename($path) && ($one['file'] ?? true));
        if ($there === null) {
            throw new Refused('look_gone', 404);
        }
        if (($there['size'] ?? 0) > self::LARGEST) {
            throw new Refused('look_big');
        }
        try {
            $text = self::ask(fn (): string => Daemon::server($server)->files()->getContent('/'.$path, self::LARGEST));
        } catch (FileSizeTooLargeException) {
            throw new Refused('look_big');
        }
        if (strlen($text) > self::LARGEST) {
            throw new Refused('look_big');
        }
        if (str_contains($text, "\0") || ! mb_check_encoding($text, 'UTF-8')) {
            throw new Refused('look_no_text');
        }
        $cleaner = new Cleaner(Cleaner::secrets($server));

        return ['path' => $path, 'text' => $cleaner->clean($text), 'hidden' => array_sum($cleaner->counts)];
    }

    /**
     * What is in a folder. Every folder on the way is looked up in the one above it, so that the node is never asked for one that is not there.
     *
     * @return array<int, array<string, mixed>>
     */
    private static function listing(Server $server, string $path): array
    {
        $files = Daemon::server($server)->files();
        $all = self::ask(fn (): array => $files->getDirectory('/'));
        $at = '';
        foreach ($path === '' ? [] : explode('/', $path) as $name) {
            if (! array_any($all, fn (array $one): bool => ($one['name'] ?? '') === $name && ! ($one['file'] ?? true))) {
                throw new Refused('look_gone', 404);
            }
            $at .= "/$name";
            $all = self::ask(fn (): array => $files->getDirectory($at));
        }

        return $all;
    }

    /** "a//b/./c" becomes "a/b/c". A way up is refused and not repaired. */
    public static function path(string $path): string
    {
        if (strlen($path) > 1000 || str_contains($path, "\0") || str_contains($path, '\\') || ! mb_check_encoding($path, 'UTF-8')) {
            throw new Refused('look_path');
        }
        $parts = array_values(array_filter(explode('/', $path), fn (string $part): bool => $part !== '' && $part !== '.'));
        if (in_array('..', $parts, true) || count($parts) > 30) {
            throw new Refused('look_path');
        }

        return implode('/', $parts);
    }

    private static function files(User $user, Server $server): bool
    {
        return $user->can('file.read', $server) && $user->can('file.read-content', $server);
    }

    /** @return array{server: Server, by: User} */
    private static function enter(Ticket $ticket, User $reader): array
    {
        $open = self::open($ticket) ?? throw new Refused('no_access', 403);
        // Once an hour for each reader, so that the owner sees who looked and the log stays readable.
        if (Cache::add("support:looked:{$ticket->id}:{$reader->id}:{$ticket->access_until?->timestamp}", 1, now()->addHour())) {
            Activity::event('server:support.look')->subject($open['server'])->withRequestMetadata()->log();
        }

        return $open;
    }

    private static function enterFiles(Ticket $ticket, User $reader): Server
    {
        ['server' => $server, 'by' => $by] = self::enter($ticket, $reader);
        if (! self::files($by, $server)) {
            throw new Refused('no_access', 403);
        }

        return $server;
    }

    /** The egg's hidden files, and the folder in which the extension Trash keeps what was deleted. */
    private static function isClosed(Hidden $hidden, string $path, bool $folder): bool
    {
        return $path === '.trash' || str_starts_with($path, '.trash/') || $hidden->has($path, $folder);
    }

    private static function refuseHidden(Hidden $hidden, string $path, bool $folder): void
    {
        if (self::isClosed($hidden, $path, $folder)) {
            throw new Refused('look_path', 404);
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $question
     * @return T
     */
    private static function ask(callable $question): mixed
    {
        try {
            return $question();
        } catch (DaemonConnectionException $problem) {
            throw new Refused($problem->getStatusCode() === 404 ? 'look_gone' : 'node_away', $problem->getStatusCode() === 404 ? 404 : 502);
        }
    }
}
