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

    /** Asked by the scheduler before it starts anything. Once an hour it runs in any case, for files that belong to no request. */
    public static function waits(): bool
    {
        try {
            return now()->minute === 0 || Ticket::query()->exists();
        } catch (Throwable) {
            // The tables are not there yet, or not any more.
            return false;
        }
    }

    public function handle(): int
    {
        $options = Options::all(fresh: true);
        foreach (Ticket::query()->whereNotNull('access_until')->where('access_until', '<=', now())->lazyById(50) as $ticket) {
            rescue(fn () => Desk::takeAccess($ticket, null));
        }
        if ($options['silent_days'] > 0) {
            foreach (Ticket::query()->where('state', Ticket::WAITING)->where('last_at', '<', now()->subDays($options['silent_days']))->lazyById(50) as $ticket) {
                rescue(fn () => Desk::solve($ticket, null, 'quiet'));
            }
        }
        if ($options['silent_days'] > $options['remind_days'] && $options['remind_days'] > 0) {
            $quiet = now()->subDays($options['silent_days'] - $options['remind_days']);
            foreach (Ticket::query()->where('state', Ticket::WAITING)->whereNull('reminded_at')->where('last_at', '<', $quiet)->lazyById(50) as $ticket) {
                // Written down first: a letter that fails is better than one every five minutes.
                $ticket->update(['reminded_at' => now()]);
                rescue(fn () => Tell::remind($ticket, $options['remind_days']));
            }
        }
        foreach (Ticket::query()->where('state', Ticket::OPEN)->whereNull('merged_into')->whereNull('late_at')->where('due_at', '<', now())->where(fn ($any) => $any->whereNull('later_until')->orWhere('later_until', '<=', now()))->lazyById(50) as $ticket) {
            $ticket->update(['late_at' => now()]);
            rescue(fn () => Tell::late($ticket));
        }
        if ($options['keep_days'] > 0) {
            foreach (Ticket::query()->where('state', Ticket::SOLVED)->whereNull('merged_into')->where('solved_at', '<', now()->subDays($options['keep_days']))->lazyById(50) as $ticket) {
                rescue(fn () => Desk::delete($ticket));
            }
        }
        // Accounts and servers that went without the panel telling us, for example while this extension was off.
        foreach (Privacy::strays(Cache::add('support:names', 1, now()->addHours(6))) as $person) {
            rescue(fn () => Privacy::forget($person));
        }
        foreach (Person::lost()->lazyById(100) as $guest) {
            rescue(fn () => Desk::lose($guest));
        }
        Ticket::query()->whereNotNull('server_id')->whereNotIn('server_id', Server::query()->select('id'))->update(['server_id' => null, 'access_until' => null, 'access_by' => null]);
        $this->files();

        return self::SUCCESS;
    }

    /** Files no message knows, from an upload that broke off. */
    private function files(): void
    {
        $disk = Storage::disk('local');
        foreach (array_chunk($disk->allFiles('support'), 500) as $some) {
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
