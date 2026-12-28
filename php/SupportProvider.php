<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Pterodactyl\Events\Extensions\ExtensionRemoved;
use Pterodactyl\Extensions\ExtensionProvider;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;
use Support\Models\Guest;
use Support\Models\Ticket;

final class SupportProvider extends ExtensionProvider
{
    private const array TABLES = ['support_ticket_tags', 'support_tags', 'support_articles', 'support_views', 'support_replies', 'support_members', 'support_seen', 'support_guests', 'support_files', 'support_messages', 'support_tickets', 'support_subjects'];

    public function boot(): void
    {
        Named::orStop($this->id(), $this->extensionPath());
        $this->loadExtensionTranslations();
        // The sentences for the activity log of the panel, which only reads its own files.
        $loader = $this->app->make('translator')->getLoader();
        if (method_exists($loader, 'addPath')) {
            $loader->addPath($this->extensionPath('resources', 'activity'));
        }
        $this->registerPermissions((string) trans('ext-support::rights.about'), [
            'use' => (string) trans('ext-support::rights.use'),
            'access' => (string) trans('ext-support::rights.access'),
        ]);
        // Only for our own addresses: routes nobody asks for make every page of the panel slower.
        if (OwnRoutes::needed($this->id())) {
            $this->registerApiRoutes();
        }
        // The menu of every server asks this: it goes along with the panel's own answer.
        Along::with($this->id(), ServerController::known(...));
        $this->registerCommands([TidyCommand::class]);
        $this->registerSchedule(function (Schedule $schedule): void {
            // Inside the schedule, a piece at a time: a command would start the whole panel twice. Without a request nothing runs.
            $schedule->call(TidyCommand::now(...))->everyFiveMinutes()->name('support:tidy')->withoutOverlapping(15)->when(TidyCommand::waits(...));
            $schedule->call(TidyCommand::files(...))->hourlyAt(23)->name('support:files')->withoutOverlapping(30)->when(TidyCommand::stores(...));
        });

        User::deleted(fn (User $user) => rescue(fn () => Privacy::forget($user->id)));
        // Whoever leaves a server loses what they were let into because of it, for good, and what they allowed there ends.
        Subuser::deleted(fn (Subuser $left) => rescue(function () use ($left): void {
            Guest::query()->where('user_id', $left->user_id)->whereHas('ticket', fn ($ticket) => $ticket->where('server_id', $left->server_id))->get()->each(Desk::lose(...));
            Ticket::query()->where(['server_id' => $left->server_id, 'access_by' => $left->user_id])->get()->each(fn (Ticket $ticket) => Desk::takeAccess($ticket, null));
        }));
        // The conversation stays with the person. Only the way to the server ends.
        Server::deleted(fn (Server $server) => rescue(fn () => Ticket::query()->where('server_id', $server->id)->update(['server_id' => null, 'access_until' => null, 'access_by' => null, 'rev' => DB::raw('rev + 1')])));
        Event::listen(function (ExtensionRemoved $removed): void {
            if ($removed->identifier === 'support') {
                array_map(Schema::dropIfExists(...), self::TABLES);
                DB::table('migrations')->whereIn('migration', ['2026_12_23_060000_create_support_tables', '2026_12_24_060000_grow_support_tables'])->delete();
                Storage::disk('local')->deleteDirectory('support');
            }
        });
    }
}
