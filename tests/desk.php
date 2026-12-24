<?php

// What a desk needs: priorities, tags, later, targets, who gets what, first answers, articles, sets, numbers, Zrzur. Through the real panel,
// with people of its own that are deleted again. php desk.php; needs the installed extension, no node.
declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\User;
use Support\Articles;
use Support\Begin;
use Support\Hours;
use Support\Letter;
use Support\Models\Article;
use Support\Models\Member;
use Support\Models\Message;
use Support\Models\Reply;
use Support\Models\Subject;
use Support\Models\Tag;
use Support\Models\Ticket;
use Support\Numbers;
use Support\Options;
use Support\Person;
use Support\Privacy;
use Support\Tell;
use Support\ZrzurActions;

require __DIR__.'/kit.php';

$me = '/api/client/extensions/support';
$team = "$me/team";
$owner = '/api/admin/extensions/support';
$admin = User::query()->where('username', 'admin')->firstOrFail();
$p = 'suppd-'.Str::lower(Str::random(5));
$person = fn (string $name, string $language = 'en'): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "$p-$name", 'email' => "$p-$name@example.test", 'name_first' => 'Supp', 'name_last' => $name, 'password' => Str::random(60), 'language' => $language, 'root_admin' => false]);
[$ann, $bob, $helper, $second, $reader, $chief] = array_map($person, ['ann', 'bob', 'helper', 'second', 'reader', 'chief']);
$settings = Extensions::settings('support');
$before = $settings->get('options');
$had = ['subjects' => Subject::query()->pluck('id')->all(), 'articles' => Article::query()->pluck('id')->all(), 'replies' => Reply::query()->pluck('id')->all(), 'tags' => Tag::query()->pluck('id')->all()];
$set = fn (array $more = []): int => $send($admin, 'PUT', "$owner/options", array_replace_recursive(Options::defaults(), ['max_new_day' => 200, 'max_open' => 100, 'max_messages_hour' => 500], $more));

try {
    Queue::fake([Tell::class]);
    Notification::fake();
    $is('settings', 200, $set(['target_hours' => 24, 'remind_days' => 2, 'silent_days' => 7]));
    $is('target in the answer', 24, $json('options.target_hours'));
    $is('target too long', 422, $set(['target_hours' => 721]));
    $is('reminder too long', 422, $set(['remind_days' => 31]));
    $set();
    foreach ([[$helper, true, true, false], [$second, true, true, false], [$reader, false, false, false], [$chief, true, true, true]] as [$one, $answer, $assign, $manage]) {
        $send($admin, 'PUT', "$owner/members/$one->id", compact('answer', 'assign', 'manage'));
    }

    // Subjects: who hears of them, in turn, target, priority, first answer.
    $subject = ['name' => "$p subject", 'help' => '', 'server' => 'no', 'active' => true, 'questions' => []];
    $is('subject as before', 201, $send($admin, 'POST', "$owner/subjects", $subject));
    $plain = $json('id');
    $is('with nothing new', [[], false, null, 1, ''], [$json('team'), $json('turn'), $json('target_hours'), $json('priority'), $json('first')]);
    $is('somebody who cannot answer', 422, $send($admin, 'POST', "$owner/subjects", $subject + ['team' => [$reader->id]]));
    $is('somebody from outside', 422, $send($admin, 'POST', "$owner/subjects", $subject + ['team' => [$ann->id]]));
    $is('priority of a subject', 422, $send($admin, 'POST', "$owner/subjects", $subject + ['priority' => 4]));
    $is('subject with all of it', 201, $send($admin, 'POST', "$owner/subjects", ['name' => "$p turns"] + $subject + ['team' => [$helper->id, $second->id], 'turn' => true, 'target_hours' => 2, 'priority' => 2, 'first' => 'Hello {name}, have you restarted? {panel}']));
    $turns = $json('id');
    $send($ann, 'GET', $me);
    $is('people do not learn who the team is', false, str_contains((string) $last->getContent(), '"target_hours"') || str_contains((string) $last->getContent(), '"turn"'));

    $ask = function (User $who, int $subject, string $text) use ($send, $me, $json): string {
        $send($who, 'POST', "$me/requests", ['subject' => $subject, 'server' => null, 'text' => $text, 'answers' => [], 'once' => (string) Str::uuid()]);

        return (string) $json('id');
    };
    $of = fn (string $id): Ticket => Ticket::query()->where('uuid', $id)->firstOrFail();
    $first = $ask($ann, $turns, 'My world is gone');
    $ticket = $of($first);
    $is('takes the priority of the subject', 2, $ticket->priority);
    $is('answer wanted in two hours', true, abs(now()->addHours(2)->diffInSeconds($ticket->due_at)) < 5);
    $is('given to the first', $helper->id, $ticket->assigned_id);
    $is('the next to the second', $second->id, $of($ask($ann, $turns, 'Another one'))->assigned_id);
    $is('and round again', $helper->id, $of($ask($bob, $turns, 'A third'))->assigned_id);
    $send($admin, 'PUT', "$owner/members/$helper->id", ['answer' => false, 'assign' => false, 'manage' => false]);
    $is('nobody who cannot answer gets one', $second->id, $of($ask($bob, $turns, 'A fourth'))->assigned_id);
    $send($admin, 'PUT', "$owner/members/$helper->id", ['answer' => true, 'assign' => true, 'manage' => false]);
    $send($ann, 'GET', "$me/requests/$first");
    $texts = array_values(array_filter($json('messages'), fn (array $one): bool => $one['kind'] === 'text'));
    $is('first answer filled in', "Hello $ann->username, have you restarted? ".config('app.name'), $texts[1]['text']);
    $is('said to be automatic', true, $texts[1]['data']['auto']);
    $is('it is no answer of the team', [Ticket::OPEN, null, true], [$ticket->state, $ticket->answered_at, $json('first')]);
    $is('the person is not told who has it', false, str_contains((string) $last->getContent(), $helper->username));
    foreach (['priority', 'tags', 'late', 'later', 'begins', 'assigned'] as $key) {
        $is("the person does not see: $key", false, array_key_exists($key, $json()));
    }

    // Priority, tags, later.
    $do = fn (User $who, string $what, array $more = [], ?array $ids = null): string => $no($who, 'POST', "$team/many", ['do' => $what, 'ids' => $ids ?? [$first], 'once' => (string) Str::uuid()] + $more);
    $is('priority', '200', $do($helper, 'priority', ['level' => 3]));
    $is('kept', 3, $of($first)->priority);
    $is('a priority that is none', '422 priority_wrong', $do($helper, 'priority', ['level' => 7]));
    $is('a priority as a word', '422 priority_wrong', $do($helper, 'priority', ['level' => '3']));
    $is('who only reads changes nothing', '403', substr($do($reader, 'priority', ['level' => 1]), 0, 3));
    $is('a person of the outside neither', '404 gone', $do($bob, 'priority', ['level' => 1]));
    $is('new tag without the right', '422 tag_wrong', $do($helper, 'tags', ['add' => ["$p-billing"]]));
    $is('new tag with it', '200', $do($chief, 'tags', ['add' => ["$p-billing", "$p-world"]]));
    $send($helper, 'GET', "$team/requests/$first");
    $is('two tags', ["$p-billing", "$p-world"], array_column($json('tags'), 'name'));
    $tag = $json('tags.0.id');
    $is('a tag that is there, by anyone who answers', '200', $do($helper, 'tags', ['add' => [$tag]]));
    $is('taken off', '200', $do($helper, 'tags', ['remove' => [$tag]]));
    $is('one left', 1, $of($first)->tags()->count());
    $do($helper, 'tags', ['add' => [$tag]]);
    $is('too many at once', '422 tag_wrong', $do($chief, 'tags', ['add' => range(1, 21)]));
    $is('later in the past', '422 later_wrong', $do($helper, 'later', ['until' => now()->subHour()->toAtomString()]));
    $is('later in years', '422 later_wrong', $do($helper, 'later', ['until' => now()->addYears(2)->toAtomString()]));
    $is('later as nonsense', '422 later_wrong', $do($helper, 'later', ['until' => 'tomorrow']));
    $is('later', '200', $do($helper, 'later', ['until' => now()->addDay()->setTimezone('Asia/Tokyo')->toAtomString()]));
    $is('the same moment in the zone of the panel', true, abs(now()->addDay()->diffInSeconds($of($first)->later_until)) < 5);
    $list = function (string $query) use ($send, $helper, $team, $json, $p): array {
        $send($helper, 'GET', "$team/requests?q=".urlencode($p).'&'.$query);

        return array_column($json('requests') ?? [], 'id');
    };
    $is('out of the open ones', false, in_array($first, $list('state=open'), true));
    $is('in the later ones', [$first], $list('state=later'));
    $is('and among all unsolved', true, in_array($first, $list('state=going'), true));
    $send($ann, 'POST', "$me/requests/$first/messages", ['text' => 'Any news?', 'once' => (string) Str::uuid()]);
    $is('a message brings it back', true, in_array($first, $list('state=open'), true));
    $is('it still waits since the first message', true, $of($first)->due_at < now()->addHours(2));
    $do($helper, 'later', ['until' => now()->addDay()->toAtomString()]);
    $is('brought back by hand', '200', $do($helper, 'later', ['until' => null]));
    $is('no longer later', null, $of($first)->later_until);
    $is('by tag', [$first], $list("state=all&tag=$tag"));
    $is('by priority', [$first], $list('state=all&priority=3'));
    $is('most urgent first', $first, $list('state=open&sort=urgent')[0]);
    $send($helper, 'GET', "$team/requests?state=open&q=".urlencode($p));
    $is('first words of the newest message', 'Any news?', collect($json('requests'))->firstWhere('id', $first)['begins']);
    $is('counts of the folders', ['open', 'waiting', 'later', 'late', 'nobody'], array_keys($json('counts')));
    $is('an old view keeps its shape', ['state', 'who', 'subject', 'q', 'sort'], array_keys(Support\TeamController::filters(['state' => 'open'])));
    $is('a new one knows tags', $tag, Support\TeamController::filters(['tag' => (string) $tag])['tag']);

    // Notes stay inside.
    $send($helper, 'POST', "$team/requests/$first/messages", ['text' => 'SECRETNOTE', 'note' => true, 'once' => (string) Str::uuid()]);
    $is('a note is no beginning', 'Any news?', collect((function () use ($send, $helper, $team, $json, $p) {
        $send($helper, 'GET', "$team/requests?state=open&q=".urlencode($p));

        return $json('requests');
    })())->firstWhere('id', $first)['begins']);
    foreach (["$me/requests/$first", "$me/requests/$first/now", "$me/requests", "$me/export"] as $path) {
        $send($ann, 'GET', $path);
        $body = $last->headers->get('Content-Disposition') !== null && ! method_exists($last, 'getCallback') ? (string) @file_get_contents($last->getFile()->getPathname()) : (string) $last->getContent();
        $is("no note in $path", false, str_contains($body, 'SECRETNOTE'));
    }

    // Who else is here.
    $send($helper, 'POST', "$team/requests/$first/here");
    $is('alone', [], $json('here'));
    $send($second, 'POST', "$team/requests/$first/here");
    $is('sees the other', [$helper->username], $json('here'));
    $is('goes', 204, $send($helper, 'DELETE', "$team/requests/$first/here"));
    $send($second, 'POST', "$team/requests/$first/here");
    $is('alone again', [], $json('here'));
    $is('not for people', '404 gone', $no($ann, 'POST', "$team/requests/$first/here"));
    $is('about the person', 200, $send($helper, 'GET', "$team/requests/$first/about"));
    $is('no other servers for members', [[], null], [$json('others'), $json('user_id')]);
    $is('not for people either', '404 gone', $no($ann, 'GET', "$team/requests/$first/about"));

    // An answer stops the clock, a solved request has none.
    $send($helper, 'POST', "$team/requests/$first/messages", ['text' => 'It is back.', 'then' => 'waiting', 'once' => (string) Str::uuid()]);
    $is('answered', [Ticket::WAITING, null], [$of($first)->state, $of($first)->due_at]);

    // Late, reminded, solved by the clock.
    $late = $ask($bob, $plain, 'Nobody answers');
    $is('general target', true, abs(now()->addDay()->diffInSeconds($of($late)->due_at)) < 5);
    Ticket::query()->where('uuid', $late)->update(['due_at' => now()->subMinute()]);
    $tidy = fn () => Artisan::call('support:tidy');
    Notification::fake();
    $tidy();
    $is('the team is told once', 1, Notification::sent($chief, Letter::class)->count());
    $is('late in the list', true, collect((function () use ($send, $helper, $team, $json, $p) {
        $send($helper, 'GET', "$team/requests?state=open&q=".urlencode($p));

        return $json('requests');
    })())->firstWhere('id', $late)['late']);
    $tidy();
    $is('and not again', 1, Notification::sent($chief, Letter::class)->count());
    $is('late letter, without the title as long as that is off', 'A request waits too long', Notification::sent($chief, Letter::class)->first()->toMail()->subject);
    Ticket::query()->where('uuid', $first)->update(['last_at' => now()->subDays(5)->subHour()]);
    $tidy();
    $tidy();
    $is('the person is reminded once', 1, Notification::sent($ann, Letter::class)->count());
    $is('and it still waits', Ticket::WAITING, $of($first)->state);
    Ticket::query()->where('uuid', $first)->update(['last_at' => now()->subDays(8)]);
    $tidy();
    $is('then solved', Ticket::SOLVED, $of($first)->state);
    $is('a solved one is not put off', '409 later_solved', $do($helper, 'later', ['until' => now()->addDay()->toAtomString()]));

    // Merge takes the higher priority and all tags.
    [$a, $b] = [$ask($ann, $plain, 'Merge a'), $ask($ann, $plain, 'Merge b')];
    $do($chief, 'priority', ['level' => 3], [$a]);
    $do($chief, 'tags', ['add' => [$tag]], [$a]);
    $is('merged', 200, $send($chief, 'POST', "$team/requests/$a/merge", ['into' => $b]));
    $is('priority and tag came along', [3, 1], [$of($b)->priority, $of($b)->tags()->count()]);

    // Support hours: a target counts only while somebody is there.
    $week = ['on' => true, 'zone' => 'Europe/Berlin', 'days' => [['09:00', '17:00'], ['09:00', '17:00'], ['09:00', '17:00'], ['09:00', '17:00'], ['09:00', '17:00'], null, null], 'note' => ''];
    $after = fn (string $from, int $count): string => Hours::after($week, CarbonImmutable::parse($from, 'Europe/Berlin'), $count)->setTimezone('Europe/Berlin')->format('D H:i');
    $is('within a day', 'Mon 14:00', $after('2026-01-05 10:00', 4));
    $is('over the night', 'Tue 11:00', $after('2026-01-05 15:00', 4));
    $is('over the weekend', 'Mon 10:00', $after('2026-01-09 16:00', 2));
    $is('from the weekend on', 'Mon 11:00', $after('2026-01-10 12:00', 2));
    $is('the night the clock changes', 'Mon 10:00', $after('2026-03-27 16:00', 2));
    $is('without hours the clock runs on', '2026-01-05T14:00', Hours::after(['on' => false] + $week, CarbonImmutable::parse('2026-01-05 10:00', 'UTC'), 4)->format('Y-m-d\TH:i'));

    // Help articles.
    $article = ['title' => "$p Why does my server not start?", 'text' => 'Read the **console**. A plugin is often the cause.', 'words' => 'crash, boot', 'language' => '', 'subject_id' => null, 'active' => true];
    $is('article only by the owner', 403, $send($chief, 'POST', "$owner/articles", $article));
    $is('article', 201, $send($admin, 'POST', "$owner/articles", $article));
    $help = $json('id');
    $is('without a title', 422, $send($admin, 'POST', "$owner/articles", ['title' => ''] + $article));
    $is('in a language that is none', 422, $send($admin, 'POST', "$owner/articles", ['language' => 'xx'] + $article));
    $send($admin, 'POST', "$owner/articles", ['title' => "$p Warum startet er nicht", 'language' => 'de'] + $article);
    $german = $json('id');
    $send($admin, 'POST', "$owner/articles", ['title' => "$p hidden", 'active' => false] + $article);
    $hidden = $json('id');
    $found = function (string $q) use ($send, $ann, $me, $json): array {
        $send($ann, 'GET', "$me/help?q=".urlencode($q));

        return array_column($json('articles'), 'id');
    };
    $is('found by what one writes', true, in_array($help, $found('it crashed after I added plugins'), true));
    $is('found by the title', true, in_array($help, $found('my server does not start'), true));
    $is('not by what has nothing to do with it', false, in_array($help, $found('invoice payment'), true));
    $is('nothing for nothing', [], $found(''));
    $is('no more than three', true, count($found('server start crash console plugin')) <= 3);
    $is('not in another language', false, in_array($german, $found('startet nicht crash'), true));
    $is('hidden ones stay hidden', ['404 article_gone', '404 article_gone'], [$no($ann, 'GET', "$me/help/$hidden"), $no($ann, 'GET', "$me/help/$german")]);
    $is('read', 200, $send($ann, 'GET', "$me/help/$help"));
    $is('with its text and no more', ['id', 'title', 'text'], array_keys($json()));
    $send($ann, 'POST', "$me/help/$help/helped");
    $send($ann, 'POST', "$me/help/$help/helped");
    $is('helped, once a day', 1, Article::query()->find($help)->helped);
    $is('order', 204, $send($admin, 'PUT', "$owner/articles/order", ['ids' => [$german, $help]]));
    $is('changed', 200, $send($admin, 'PUT', "$owner/articles/$help", ['title' => "$p other"] + $article));
    $is('removed', 204, $send($admin, 'DELETE', "$owner/articles/$help"));
    $is('gone', '404 article_gone', $no($admin, 'DELETE', "$owner/articles/$help"));

    // Sets to begin with.
    $send($admin, 'GET', $owner);
    $offer = $json('begin.hosting');
    $is('begin only by the owner', 403, $send($chief, 'POST', "$owner/begin/hosting"));
    $is('a set that is none', '404 gone', $no($admin, 'POST', "$owner/begin/other"));
    $is('begin', 204, $send($admin, 'POST', "$owner/begin/hosting"));
    $is('nothing twice', ['subjects' => [], 'replies' => [], 'articles' => []], (function () use ($send, $admin, $owner, $json): array {
        $send($admin, 'GET', $owner);

        return $json('begin.hosting');
    })());
    $is('what was offered came', count($offer['articles']), Article::query()->whereIn('title', $offer['articles'])->count());
    $is('lines are lines', true, str_contains((string) Article::query()->whereIn('title', $offer['articles'])->value('text'), "\n"));
    $is('again changes nothing', [204, Article::query()->count()], [$send($admin, 'POST', "$owner/begin/hosting"), Article::query()->count()]);
    foreach (array_keys(Begin::SETS) as $name) {
        foreach (Support\Words::LANGUAGES as $language) {
            foreach (Begin::SETS[$name] as $kind => $keys) {
                foreach ($keys as $key) {
                    $is("$language begin.$kind.$key", false, str_contains(Support\Words::say("ui.begin.$kind.$key", [], $language), 'begin.'));
                }
            }
        }
    }

    // Numbers.
    $is('numbers', 200, $send($reader, 'GET', "$team/numbers"));
    $is('24 hours', 24, count($json('hours')));
    $is('every request in one of them', $json('new'), array_sum($json('hours')));
    $is('nothing about one of the team', false, str_contains((string) $last->getContent(), $helper->username));
    Cache::forget('support:usual');
    $is('usual time only from enough requests', true, Numbers::usual() === null || Ticket::query()->whereNotNull('answered_at')->count() >= 5);

    // From Zrzur, with the rights of the moment.
    $press = fn (User $who, string $action, string $data, ?string $text = null): string => ZrzurActions::zrzur($who->fresh(), $action, $data, 'en', $text);
    $z = $ask($ann, $plain, 'From Zrzur');
    $done = fn (string $key): string => Support\Words::say("zrzur.done_$key", [], 'en');
    $why = fn (string $key, array $names = []): string => Support\Words::say("ui.why.$key", $names, 'en');
    $is('a stranger learns nothing', $why('gone'), $press($bob, 'solve', $z));
    $is('nonsense too', $why('gone'), $press($ann, 'solve', "' or 1=1"));
    $is('an action that is none', $why('gone'), $press($ann, 'delete', $z));
    $is('who only reads', false, $press($reader, 'solve', $z) === $done('solve'));
    $is('still open', Ticket::OPEN, $of($z)->state);
    $is('take', $done('take'), $press($helper, 'take', $z));
    $is('taken', $helper->id, $of($z)->assigned_id);
    $is('second too late', $why('taken', ['name' => $helper->username]), $press($second, 'take', $z));
    $is('a person cannot take', false, $press($ann, 'take', $z) === $done('take'));
    $is('answer of the team', $done('answer'), $press($helper, 'answer', $z, "Look \u{202e}here"));
    $is('went to the person', ['Look here', 'team', false], array_values($of($z)->messages()->where('kind', 'text')->orderByDesc('id')->first()->only(['text', 'side', 'inner'])));
    $is('answer of the person', $done('answer'), $press($ann, 'answer', $z, 'Thanks'));
    $is('marked as sent through Zrzur', ['through' => 'zrzur'], $of($z)->messages()->where('kind', 'text')->orderByDesc('id')->first()->data);
    $is('as the person', 'person', $of($z)->messages()->where('kind', 'text')->orderByDesc('id')->first()->side);
    $is('empty answer', $why('text_missing'), $press($ann, 'answer', $z, '  '));
    $is('too long', $why('text_long', ['count' => 10000]), $press($ann, 'answer', $z, str_repeat('a', 10001)));
    $is('stranger answers', $why('gone'), $press($bob, 'answer', $z, 'hello'));
    $is('person solves', $done('solve'), $press($ann, 'solve', $z));
    $is('solved', Ticket::SOLVED, $of($z)->state);
    $is('person opens', $done('open'), $press($ann, 'open', $z));
    $set(['max_messages_hour' => 3]);
    $press($ann, 'answer', $z, 'one');
    $press($ann, 'answer', $z, 'two');
    $press($ann, 'answer', $z, 'three');
    $is('the limit against floods holds here too', false, $press($ann, 'answer', $z, 'four') === $done('answer'));
    $set();
    $send($admin, 'DELETE', "$owner/members/$helper->id");
    $is('no longer in the team, no longer a button', $why('gone'), $press($helper, 'solve', $z));

    // Who is told. A subject with people: only they, and whoever has it alone.
    $send($admin, 'PUT', "$owner/members/$helper->id", ['answer' => true, 'assign' => true, 'manage' => false]);
    $told = function (string $id) use ($of): array {
        Notification::fake();
        (new Tell($of($id)->messages()->where('kind', 'text')->where('side', 'person')->orderBy('id')->first()->id))->handle();

        return User::query()->whereHas('tokens', null, '>=', 0)->get()->filter(fn (User $one): bool => Notification::sent($one, Letter::class)->isNotEmpty())->pluck('username')->values()->all();
    };
    $send($admin, 'PUT', "$owner/subjects/$turns", ['name' => "$p turns", 'turn' => false, 'team' => [$second->id]] + $subject);
    $t = $ask($bob, $turns, 'For one of them');
    $is('only the people of the subject', [$second->username], $told($t));
    $do($chief, 'assign', ['to' => $helper->id], [$t]);
    $is('only who has it', [$helper->username], $told($t));

    // The buttons under a message are only those that would work.
    $buttons = fn (User $who, bool $team, bool $solved = false): array => array_column((new ReflectionMethod(Tell::class, 'buttons'))->invoke(null, $of($t), $who->fresh(), $team, $solved), 'action');
    $is('buttons of the person', ['answer', 'solve'], $buttons($bob, false));
    $is('buttons of a guest', ['answer'], $buttons($ann, false));
    $is('solved: open again, for the owner', [['open'], []], [$buttons($bob, false, true), $buttons($ann, false, true)]);
    $is('buttons of the team', ['answer', 'solve'], $buttons($helper, true));
    $is('of somebody who only reads', [], $buttons($reader, true));
    $begins = (new ReflectionMethod(Tell::class, 'begins'))->invoke(null, $of($t), 'my password: hunter22x at 203.0.113.9 or me@example.org '.str_repeat('long ', 200), 'en');
    $is('no secrets in the private message', [false, false, false, true], [str_contains($begins, 'hunter22x'), str_contains($begins, '203.0.113.9'), str_contains($begins, 'example.org'), mb_strlen($begins) <= 500]);

    // A deleted person leaves nothing behind.
    $send($admin, 'DELETE', "$owner/members/$second->id");
    $is('out of the subject or no longer asked', true, ! Support\Give::people(Subject::query()->find($turns))->contains('id', $second->id));
    $secondId = $second->id;
    $second->delete();
    Privacy::forget($secondId);
    $is('a deleted one is out of every subject', false, in_array($secondId, Subject::query()->find($turns)->team ?? [], true));
    foreach (['begin', 'article', 'article-delete'] as $key) {
        $is("activity $key", true, trans()->has("activity.admin.support.$key"));
    }
} finally {
    $all = User::query()->where('username', 'like', "$p-%")->get();
    $all->each->delete();
    Subject::query()->whereNotIn('id', $had['subjects'])->delete();
    Article::query()->whereNotIn('id', $had['articles'])->delete();
    Reply::query()->whereNotIn('id', $had['replies'])->delete();
    Tag::query()->whereNotIn('id', $had['tags'])->delete();
    $before === null ? $settings->forget('options') : $settings->set('options', $before);
    ActivityLog::query()->where('event', 'like', 'admin:support.%')->where('timestamp', '>', now()->subMinutes(10))->delete();
}
$is('nothing left', [0, 0], [User::query()->where('username', 'like', "$p-%")->count(), Ticket::query()->whereNotIn('user_id', User::query()->select('id'))->count()]);
array_map(unlink(...), array_filter(glob(sys_get_temp_dir().'/supp*') ?: [], fn (string $one): bool => is_file($one) && filemtime($one) >= $begun && preg_match('~/supp[0-9A-Za-z]{6,}$~', $one) === 1));
echo $wrong === 0 ? "all $asked right\n" : "$wrong of $asked wrong\n";
exit($wrong === 0 ? 0 : 1);
