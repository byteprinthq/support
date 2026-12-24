<?php

// With Zrzur Bot on the panel: its real queue, choices and conversation. Everything happens in one transaction that is taken back,
// so no worker sees a line of it and nothing is sent to anybody. php tests/zrzur.php
declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Pterodactyl\Models\User;
use Support\Desk;
use Support\Letter;
use Support\Models\Member;
use Support\Models\Subject;
use Support\Models\Ticket;
use Support\Options;
use Support\Tell;
use ZrzurBot\Bot;
use ZrzurBot\Conversation;
use ZrzurBot\Entry;
use ZrzurBot\Kinds;
use ZrzurBot\Link;
use ZrzurBot\Prefs;
use ZrzurBot\ToPerson;

require __DIR__.'/kit.php';
if (! class_exists(Bot::class)) {
    exit("Zrzur Bot is not here\n");
}
$app->instance('request', Illuminate\Http\Request::create((string) config('app.url')));
config(['queue.default' => 'null', 'cache.default' => 'array']);
$p = 'suppz-'.strtolower(Str::random(5));
$make = fn (string $name): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "$p-$name", 'email' => "$p-$name@example.invalid", 'password' => Str::random(40), 'language' => 'en']);
$lines = DB::table('zrzurbot_log')->count();
DB::beginTransaction();
try {
    Notification::fake();
    foreach (['bot_id' => '01ZB0T000000000000000000AA', 'server_id' => '01SERVER0000000000000000AA'] as $key => $value) {
        Bot::settings()->set($key, $value);
    }
    Bot::settings()->setSecret('token', 'pretended');
    $is('the bot counts as ready', true, Bot::ready());
    $is('all kinds are declared', 10, count(array_filter(array_keys(Kinds::all()), fn (string $id): bool => str_starts_with($id, 'support.'))));

    [$ann, $tom, $eve] = array_map($make, ['ann', 'tom', 'eve']);
    $ids = [$ann->id => '01ZB0T0000000000000000AAAA', $tom->id => '01ZB0T0000000000000000T0MM', $eve->id => '01ZB0T0000000000000000EVEE'];
    Member::query()->create(['user_id' => $tom->id, 'answer' => true, 'assign' => true, 'manage' => false]);
    $subject = Subject::query()->create(['name' => $p, 'server' => 'may', 'questions' => [], 'place' => 999, 'team' => [$tom->id]]);
    $ticket = Desk::open($ann, $subject, null, 'My world is gone', [], [], null);
    $first = $ticket->messages()->where('kind', 'text')->first();
    $tell = fn (int $id) => (new Tell($id))->handle();
    $queue = fn (User $user) => Entry::query()->where('kind', 'person')->where('user_id', $user->id)->orderByDesc('id');
    $mails = fn (User $user): int => Notification::sent($user, Letter::class)->count();

    $tell($first->id);
    $is('not connected: a letter as before', [0, 1], [$queue($tom)->count(), $mails($tom)]);
    foreach ($ids as $user => $zrzur) {
        Link::query()->create(['user_id' => $user, 'zrzur_id' => $zrzur, 'name' => "z$user"]);
    }
    $tell($first->id);
    $is('connected, nothing chosen: a letter', [0, 2], [$queue($tom)->count(), $mails($tom)]);
    foreach ($ids as $user => $zrzur) {
        Prefs::query()->updateOrCreate(['user_id' => $user], ['chosen_at' => now(), 'choices' => ['support.ticket_for_team' => ['zrzur' => true, 'mail' => false], 'support.ticket_answered' => ['zrzur' => true, 'mail' => false], 'support.ticket_for_team_more' => ['zrzur' => true, 'mail' => true]]]);
    }
    $tell($first->id);
    $is('Zrzur only: one line, no letter', [1, 2], [$queue($tom)->count(), $mails($tom)]);
    $sent = ToPerson::message($queue($tom)->first(), 'en');
    $is('who, title and text', [true, true], [str_contains($sent['content'], 'My world is gone'), str_contains(str_replace('\\', '', $sent['content']), $ann->username)]);
    $all = json_encode($sent);
    $pressed = array_values(array_filter(array_column(array_merge(...array_column($sent['components'], 'components')), 'custom_id'), fn (?string $id): bool => str_starts_with((string) $id, 'h:'))); // Zrzur Bot adds its own way to the menu.
    $is('buttons', ["h:support:answer:$ticket->uuid:t", "h:support:take:$ticket->uuid", "h:support:solve:$ticket->uuid:?"], $pressed);
    $is('no words without a translation', false, str_contains($all, 'zrzur.') || str_contains($all, 'action.'));

    $talk = fn (User $who, array $what): array => (new Conversation(['user' => ['_id' => $ids[$who->id], 'username' => 'x'], 'locale' => 'en', 'server_id' => null] + $what))->answer();
    $press = fn (User $who, string $id): array => $talk($who, ['type' => 'Component', 'component' => ['custom_id' => $id]]);
    $form = fn (User $who, string $id, string $text): array => $talk($who, ['type' => 'ModalSubmit', 'modal' => ['custom_id' => $id, 'fields' => [['custom_id' => 'text', 'value' => $text]]]]);
    $say = fn (string $word): string => Support\Words::say("zrzur.$word", [], 'en');
    $said = fn (array $answer): string => str_replace('\\', '', json_encode($answer, JSON_UNESCAPED_UNICODE));

    $is('take', true, str_contains($said($press($tom, $pressed[1])), $say('done_take')));
    $is('taken', $tom->id, $ticket->fresh()->assigned_id);
    $open = $press($tom, $pressed[0]);
    $is('answer opens a form', ['Modal', "ht:support:answer:$ticket->uuid"], [$open['type'], $open['modal']['custom_id']]);
    $is('the answer arrives', true, str_contains($said($form($tom, $open['modal']['custom_id'], "Restored **it**\npassword: hunter22x")), $say('done_answer')));
    $newest = $ticket->messages()->where('kind', 'text')->orderByDesc('id')->first();
    $is('as typed, from the team, marked, no note', ["Restored **it**\npassword: hunter22x", 'team', ['through' => 'zrzur'], false], [$newest->text, $newest->side, $newest->data, $newest->inner]);
    $is('now it waits for the person', Ticket::WAITING, $ticket->fresh()->state);
    $tell($newest->id);
    $private = ToPerson::message($queue($ann)->first(), 'en')['content'];
    $is('she reads the answer in Zrzur, without the password', [true, false], [str_contains($private, 'Restored'), str_contains($private, 'hunter22x')]);
    $is('and answers', true, str_contains($said($form($ann, "ht:support:answer:$ticket->uuid", 'Thank you')), $say('done_answer')));
    $newest = $ticket->messages()->where('kind', 'text')->orderByDesc('id')->first();
    $is('as the person', ['person', Ticket::OPEN], [$newest->side, $ticket->fresh()->state]);
    $before = $mails($tom);
    $tell($newest->id);
    $is('both wanted: Zrzur and a letter', [2, 1], [$queue($tom)->count(), $mails($tom) - $before]);

    $note = Desk::write($ticket->fresh(), $tom, 'team', 'only for us', inner: true);
    $lined = $queue($ann)->count();
    $tell($note->id);
    $is('a note goes nowhere', $lined, $queue($ann)->count());
    $count = $ticket->messages()->count();
    $is('a stranger with the id gets nothing', true, str_contains($said($form($eve, "ht:support:answer:$ticket->uuid", 'let me in')), Support\Words::say('ui.why.gone', [], 'en')));
    $is('and writes nothing', $count, $ticket->messages()->count());
    $is('solve asks first', true, str_contains(json_encode($press($ann, "h:support:solve:$ticket->uuid:?")), "h:support:solve:$ticket->uuid"));
    $is('not solved yet', Ticket::OPEN, $ticket->fresh()->state);
    $press($ann, "h:support:solve:$ticket->uuid");
    $is('solved', Ticket::SOLVED, $ticket->fresh()->state);
    $press($ann, "h:support:open:$ticket->uuid");
    $is('open again', Ticket::OPEN, $ticket->fresh()->state);
    Member::query()->where('user_id', $tom->id)->delete();
    $count = $ticket->messages()->count();
    $form($tom, "ht:support:answer:$ticket->uuid", 'still me?');
    $is('out of the team: the old button does nothing', $count, $ticket->messages()->count());
} finally {
    DB::rollBack();
    Options::all(fresh: true);
}
$is('nothing left', [0, $lines], [User::query()->where('username', 'like', "$p-%")->count(), DB::table('zrzurbot_log')->count()]);
echo $wrong === 0 ? "all $asked right\n" : "$wrong of $asked wrong\n";
exit($wrong === 0 ? 0 : 1);
