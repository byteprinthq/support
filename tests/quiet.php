<?php

// What runs on the schedule of the panel, and when: nothing while the extension is not set up, the right minute once it is.
// Everything happens inside one database transaction that is taken back at the end, on a test panel with the extension installed.
// Never point it at a panel people use: the queue and the mails are stand-ins, the rows are not touched for good.
declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Event as Job;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Pterodactyl\Models\User;
use Illuminate\Support\Facades\Storage;
use Support\Models\Ticket;
use Support\TidyCommand;

const PREFIX = 'support:';

require '/app/vendor/autoload.php';
$app = require '/app/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Starts the console of the panel, which is where extensions hand in their jobs.
$app->make(Kernel::class)->all();
Queue::fake();
Notification::fake();

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$job = fn (string $name): Job => collect($app->make(Schedule::class)->events())->first(fn (Job $one): bool => $one->description === $name)
    ?? throw new RuntimeException("no job $name");
$at = function (string $time): void {
    Carbon::setTestNow(Carbon::parse($time, 'UTC'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse($time, 'UTC'));
};
// What the schedule would do at this time: the jobs whose minute it is and whose question is answered with yes.
$runs = function (string $time) use ($app, $at): array {
    $at($time);
    $names = collect($app->make(Schedule::class)->events())->filter(fn (Job $one): bool => str_starts_with((string) $one->description, PREFIX) && $one->isDue($app) && $one->filtersPass($app))
        ->map(fn (Job $one): string => substr((string) $one->description, strlen(PREFIX)))->sort()->values()->all();
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();

    return $names;
};
$times = ['2026-12-27 00:00:00', '2026-12-27 01:20:00', '2026-12-27 03:47:00', '2026-12-27 04:20:00', '2026-12-27 04:35:00', '2026-12-27 12:00:00', '2026-12-27 12:01:00', '2026-12-27 12:23:00', '2026-12-27 12:47:00'];
$word = strtolower(Str::random(8));

DB::beginTransaction();
try {
    DB::table('support_tickets')->delete();
    // The files of the panel are not part of the transaction: the test says so when there are some, and asks nothing about that job then.
    $files = Storage::disk('local')->allFiles('support') !== [];
    if ($files) {
        echo "files of earlier requests lie on this panel: the empty case was not tried\n";
    } else {
        foreach ($times as $time) {
            $is("nothing set up, $time", [], $runs($time));
        }
    }
    $user = User::query()->value('id');
    $ticket = fn (array $more = []): Ticket => Ticket::query()->forceCreate(['uuid' => (string) Str::uuid(), 'user_id' => $user, 'subject_name' => 'Quiet', 'title' => "quiet $word", 'answers' => [], 'state' => Ticket::OPEN, 'last_at' => now()] + $more);
    $first = $ticket(['due_at' => now()->subHour()]);
    $is('a request: every five minutes', [['tidy'], ['tidy'], []], [$runs('2026-12-27 12:00:00'), $runs('2026-12-27 12:05:00'), $runs('2026-12-27 12:01:00')]);
    $is('files once an hour, at their own minute', ['files'], $runs('2026-12-27 12:23:00'));

    // Much at once: with no time to spend, each run does one and the next goes on.
    $all = [$first, $ticket(['due_at' => now()->subHour()]), $ticket(['due_at' => now()->subHour()])];
    $late = fn (): int => Ticket::query()->whereNotNull('late_at')->count();
    TidyCommand::now(0);
    $is('one piece', 1, $late());
    TidyCommand::now(0);
    TidyCommand::now(0);
    $is('and the rest in the next runs', 3, $late());
    TidyCommand::now(0);
    $is('nothing is done twice', 3, $late());

    $done = [];
    (new ReflectionMethod(TidyCommand::class, 'each'))->invoke(null, [1, 2, 3], null, function (int $one) use (&$done): void {
        throw_if($one === 2, new RuntimeException('quiet test: this one fails on purpose'));
        $done[] = $one;
    });
    $is('one that fails does not stop the others', [1, 3], $done);

    $ticket(['due_at' => now()->subHour()]);
    $job('support:tidy')->run($app);
    $is('the job of the schedule does the work', 4, $late());

    $name = "support/quiet-$word";
    Storage::disk('local')->put($name, 'x');
    touch(Storage::disk('local')->path($name), time() - 200000);
    $job('support:files')->run($app);
    $is('a file nobody knows is removed', false, Storage::disk('local')->exists($name));
    Storage::disk('local')->delete($name);
} finally {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}
echo "$asked checked, ", $wrong === 0 ? 'all right' : "$wrong wrong", "\n";
exit($wrong === 0 ? 0 : 1);
