<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Pterodactyl\Models\Server;
use Support\Models\File;
use Support\Models\Ticket;
use Throwable;

/** What has to happen without anybody doing it. */
final class TidyCommand extends Command
{
    protected $signature = 'support:tidy';

    protected $description = 'Ends looks into servers that ran out, solves requests nobody answered any more, and removes old ones.';

    /** Seconds each kind of work gets in one run of the schedule, which others wait for. The rest comes the next time. */
    private const int SHARE = 3;

    /** Asked by the scheduler: is there a request at all? */
    public static function waits(): bool
    {
        try {
            return Ticket::query()->exists();
        } catch (Throwable) {
            // The tables are not there yet, or not any more.
            return false;
        }
    }

    /** Asked by the scheduler: is there a request, or a file left from one? */
    public static function stores(): bool
    {
        return self::waits() || (bool) rescue(fn (): bool => Storage::disk('local')->directoryExists('support') && Storage::disk('local')->allFiles('support') !== [], false);
    }

    public function handle(): int
    {
        self::now(null);
        self::files(null);

        return self::SUCCESS;
    }

    /** Null: until everything is done, for the command. */
    public static function now(?int $share = self::SHARE): void
    {
        $options = Options::all(fresh: true);
        self::each(Ticket::query()->whereNotNull('access_until')->where('access_until', '<=', now())->lazyById(50), $share, fn (Ticket $ticket) => Desk::takeAccess($ticket, null));
        if ($options['silent_days'] > 0) {
            self::each(Ticket::query()->where('state', Ticket::WAITING)->where('last_at', '<', now()->subDays($options['silent_days']))->lazyById(50), $share, fn (Ticket $ticket) => Desk::solve($ticket, null, 'quiet'));
        }
        if ($options['silent_days'] > $options['remind_days'] && $options['remind_days'] > 0) {
            $quiet = now()->subDays($options['silent_days'] - $options['remind_days']);
            self::each(Ticket::query()->where('state', Ticket::WAITING)->whereNull('reminded_at')->where('last_at', '<', $quiet)->lazyById(50), $share, function (Ticket $ticket) use ($options): void {
                // Written down first: a letter that fails is better than one every five minutes.
                $ticket->update(['reminded_at' => now()]);
                Tell::remind($ticket, $options['remind_days']);
            });
        }
        self::each(Ticket::query()->where('state', Ticket::OPEN)->whereNull('merged_into')->whereNull('late_at')->where('due_at', '<', now())->where(fn ($any) => $any->whereNull('later_until')->orWhere('later_until', '<=', now()))->lazyById(50), $share, function (Ticket $ticket): void {
            $ticket->update(['late_at' => now()]);
            Tell::late($ticket);
        });
        if ($options['keep_days'] > 0) {
            self::each(Ticket::query()->where('state', Ticket::SOLVED)->whereNull('merged_into')->where('solved_at', '<', now()->subDays($options['keep_days']))->lazyById(50), $share, Desk::delete(...));
        }
        // Accounts and servers that went without the panel telling us, for example while this extension was off.
        self::each(Privacy::strays(Cache::add('support:names', 1, now()->addHours(6))), $share, Privacy::forget(...));
        self::each(Person::lost()->lazyById(100), $share, Desk::lose(...));
        Ticket::query()->whereNotNull('server_id')->whereNotIn('server_id', Server::query()->select('id'))->update(['server_id' => null, 'access_until' => null, 'access_by' => null]);
    }

    /** One that fails does not stop the others. */
    private static function each(iterable $all, ?int $seconds, callable $do): void
    {
        $until = $seconds === null ? INF : microtime(true) + $seconds;
        foreach ($all as $one) {
            rescue(fn () => $do($one));
            if (microtime(true) >= $until) {
                return;
            }
        }
    }

    /** Files no message knows, from an upload that broke off. */
    public static function files(?int $share = self::SHARE): void
    {
        $until = $share === null ? INF : microtime(true) + $share * 3;
        $disk = Storage::disk('local');
        foreach (array_chunk($disk->allFiles('support'), 500) as $some) {
            // Known ones are passed quickly and removed ones are gone, so the next run reaches further.
            if (microtime(true) >= $until) {
                break;
            }
            $known = File::query()->whereIn('uuid', array_map(basename(...), $some))->pluck('uuid')->flip();
            foreach ($some as $path) {
                if (! $known->has(basename($path)) && $disk->lastModified($path) < time() - 86400) {
                    $disk->delete($path);
                }
            }
        }
        // Exports whose process was killed while it sent them.
        foreach (glob(sys_get_temp_dir().'/'.Privacy::EXPORT.'*') ?: [] as $path) {
            if (filemtime($path) < time() - 3600) {
                @unlink($path);
            }
        }
    }
}
