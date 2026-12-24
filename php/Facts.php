<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Pterodactyl\Exceptions\Http\Connection\DaemonConnectionException;
use Pterodactyl\Facades\Daemon;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Support\Models\Message;

/**
 * What a person can add about a server so that nobody has to ask for it. They see it first, and exactly what they saw is sent:
 * it waits here under a key until then.
 */
final class Facts
{
    public const array PARTS = ['state', 'limits', 'software', 'console'];

    private const int MINUTES = 30;

    /** @return array<string, mixed> */
    public static function preview(User $user, Server $server): array
    {
        $facts = self::take($server, $user->can('websocket.connect', $server) ? (int) Options::get('console_lines') : 0);
        $key = Str::random(40);
        Cache::put(self::slot($user, $key), encrypt(['server' => $server->id, 'facts' => $facts]), now()->addMinutes(self::MINUTES));

        return ['key' => $key, 'facts' => $facts];
    }

    /**
     * What this person was shown, cut down to the parts they want to send.
     *
     * @param  list<string>  $parts
     * @return array<string, mixed>
     */
    public static function shown(User $user, Server $server, string $key, array $parts): array
    {
        $kept = Cache::get(self::slot($user, $key));
        $kept = is_string($kept) ? decrypt($kept) : null;
        if (! is_array($kept) || $kept['server'] !== $server->id) {
            throw new Refused('facts_old', field: 'facts');
        }

        return array_filter(array_intersect_key($kept['facts'], array_flip($parts)), fn ($part): bool => $part !== null);
    }

    /** @return array{state: array<string, mixed>|null, limits: array<string, mixed>, software: array<string, mixed>, console: array{lines: list<string>, hidden: int}|null} */
    public static function take(Server $server, int $lines): array
    {
        $now = self::now($server);
        $console = null;
        if ($lines > 0 && $now !== null) {
            $console = self::console($server, $lines);
        }

        return [
            'state' => $now,
            'limits' => ['memory' => $server->memory, 'disk' => $server->disk, 'cpu' => $server->cpu, 'databases' => (int) $server->database_limit, 'backups' => (int) $server->backup_limit],
            'software' => ['egg' => (string) $server->egg?->name, 'image' => ltrim((string) $server->image, '~')],
            'console' => $console,
        ];
    }

    /**
     * Facts in a conversation, cut down to what this reader may see of the server now. Whoever sent them may read them again.
     * Lines of the console need the right to the console, everything else needs access to the server.
     *
     * @return array<string, mixed>
     */
    public static function readable(Message $message, ?Server $server, User $reader): array
    {
        $facts = $message->data ?? [];
        if ($message->user_id === $reader->id) {
            return $facts;
        }
        if ($server === null || ! $reader->accessibleServers()->where('servers.id', $server->id)->exists()) {
            return ['closed' => true];
        }
        if (isset($facts['console']) && ! $reader->can('websocket.connect', $server)) {
            unset($facts['console']);
            $facts['closed'] = true;
        }

        return $facts;
    }

    /** @return array<string, mixed>|null null when the node does not answer */
    public static function now(Server $server): ?array
    {
        if ($server->status !== null) {
            return ['is' => (string) $server->status];
        }
        try {
            $now = Daemon::server($server)->details();
        } catch (DaemonConnectionException) {
            return null;
        }
        $use = $now['utilization'] ?? [];

        return ['is' => $now['state'] ?? 'offline', 'memory' => $use['memory_bytes'] ?? 0, 'disk' => $use['disk_bytes'] ?? 0, 'cpu' => round((float) ($use['cpu_absolute'] ?? 0), 1), 'uptime' => intdiv($use['uptime'] ?? 0, 1000)];
    }

    /** @return array{lines: list<string>, hidden: int}|null */
    public static function console(Server $server, int $lines): ?array
    {
        try {
            $all = Daemon::server($server)->logs($lines);
        } catch (DaemonConnectionException) {
            return null;
        }
        // Colours and other orders for a terminal are not for reading.
        $text = (string) preg_replace('~\x1b(?:\[[0-9;?]*[ -/]*[@-\~]|\][^\x07\x1b]*(?:\x07|\x1b\\\\)|[@-Z\\\\-_])|[\x00-\x08\x0b-\x1f\x7f]|\x{202a}|\x{202b}|\x{202c}|\x{202d}|\x{202e}|[\x{2066}-\x{2069}]~u', '', mb_scrub(implode("\n", array_slice($all, -$lines)), 'UTF-8'));
        $cleaner = new Cleaner(Cleaner::secrets($server));
        $text = $cleaner->clean($text);

        return ['lines' => array_map(fn (string $line): string => mb_strimwidth($line, 0, 600, '…', 'UTF-8'), $text === '' ? [] : explode("\n", $text)), 'hidden' => array_sum($cleaner->counts)];
    }

    private static function slot(User $user, string $key): string
    {
        return "support:facts:{$user->id}:".hash('sha256', $key);
    }
}
