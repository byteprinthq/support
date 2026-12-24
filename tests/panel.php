<?php

// Every route through the real panel, with people, an egg and servers of its own that are deleted again. The settings are put back.
// php panel.php; needs the installed extension and a node that answers.
declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Pterodactyl\Contracts\Servers\CreatesServers;
use Pterodactyl\Contracts\Servers\DeletesServers;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\ActivityLog;
use Pterodactyl\Models\Allocation;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\Subuser;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionSettings;
use Support\Events\RequestAnswered;
use Support\Events\RequestOpened;
use Support\Events\RequestReopened;
use Support\Events\RequestSolved;
use Support\Letter;
use Support\Models\File;
use Support\Models\Member;
use Support\Models\Message;
use Support\Models\Subject;
use Support\Models\Ticket;
use Support\Options;
use Support\Tell;

require __DIR__.'/kit.php';

$me = '/api/client/extensions/support';
$team = "$me/team";
$owner = '/api/admin/extensions/support';

$admin = User::query()->where('username', 'admin')->firstOrFail();
// Names of this run only, so that two runs on one panel leave each other alone.
$p = 'supp-'.Str::lower(Str::random(5));
// What a broken off run left a while ago.
$stale = User::query()->where('username', 'like', 'supp-%')->where('created_at', '<', now()->subHours(2))->get();
foreach (Server::query()->whereIn('owner_id', $stale->modelKeys())->get() as $old) {
    app(DeletesServers::class)->withForce()->delete($old);
}
$stale->each->delete();
$person = fn (string $name, string $language = 'en'): User => User::query()->forceCreate(['uuid' => (string) Str::uuid(), 'username' => "$p-$name", 'email' => "$p-$name@example.test", 'name_first' => 'Supp', 'name_last' => $name, 'password' => Str::random(60), 'language' => $language, 'root_admin' => false]);
[$ann, $sub, $weak, $stranger, $helper, $reader, $chief] = array_map($person, ['ann', 'sub', 'weak', 'stranger', 'helper', 'reader', 'chief']);

$settings = Extensions::settings('support');
$before = $settings->get('options');
$subjectsBefore = Subject::query()->pluck('id')->all();
$start = Options::defaults();
$set = function (array $more = []) use ($send, $admin, $owner, $start): int {
    return $send($admin, 'PUT', "$owner/options", array_replace_recursive($start, $more));
};

$stock = Egg::query()->where('name', 'Test game')->firstOrFail();
$egg = $stock->replicate();
$egg->forceFill(['uuid' => (string) Str::uuid(), 'name' => "Support test $p", 'file_denylist' => []])->save();
$spare = Allocation::query()->whereNull('server_id')->where('ip', '127.0.0.1')->orderByDesc('id')->limit(2)->get();
// The name of the first address is set here and put back at the end: not every panel has one.
$named = $spare[0]->ip_alias;
Allocation::query()->whereKey($spare[0]->id)->update(['ip_alias' => 'play.example.test']);
$make = fn (string $name, Allocation $at): Server => app(CreatesServers::class)->create(['name' => $name, 'description' => '', 'owner_id' => $ann->id, 'egg_id' => $egg->id, 'image' => '~byteprint-game:1', 'startup' => 'python /game.py', 'environment' => [],
    'memory' => 128, 'swap' => 0, 'disk' => 100, 'io' => 500, 'cpu' => 50, 'database_limit' => 1, 'allocation_limit' => 1, 'backup_limit' => 2, 'allocation_id' => $at->id]);
$one = $two = null;

try {
    [$one, $two] = [$make('Support one', $spare[0]), $make('Support two', $spare[1])];
    for ($end = time() + 60; time() < $end && Server::query()->whereKey([$one->id, $two->id])->whereNotNull('status')->exists(); sleep(1));
    $one->refresh();
    Subuser::query()->forceCreate(['user_id' => $sub->id, 'server_id' => $one->id, 'permissions' => ['websocket.connect', 'user.read', 'ext.support.use']]);
    Subuser::query()->forceCreate(['user_id' => $weak->id, 'server_id' => $one->id, 'permissions' => ['websocket.connect']]);
    Queue::fake([Tell::class]);
    Notification::fake();
    $said = [];
    foreach ([RequestOpened::class, RequestAnswered::class, RequestSolved::class, RequestReopened::class] as $event) {
        Event::listen($event, function (object $event) use (&$said): void {
            $said[] = class_basename($event);
        });
    }
    $is('defaults saved', 200, $set());
    if ($last->getStatusCode() !== 200) {
        exit((string) $last->getContent());
    }

    // Nobody signed in.
    foreach ([['GET', $me], ['GET', "$me/requests"], ['GET', "$team/requests"], ['GET', $owner], ['POST', "$me/requests"], ['GET', "$me/export"]] as [$method, $path]) {
        $is("nobody $method $path", 401, $send(null, $method, $path));
    }
    // The owner's side is for administrators.
    foreach ([['GET', $owner], ['PUT', "$owner/options"], ['POST', "$owner/subjects"], ['PUT', "$owner/subjects/order"], ['PUT', "$owner/subjects/1"], ['DELETE', "$owner/subjects/1"], ['GET', "$owner/people"], ['PUT', "$owner/members/1"], ['DELETE', "$owner/members/1"], ['POST', "$owner/people/1/export"], ['DELETE', "$owner/people/1"]] as [$method, $path]) {
        $is("person $method $path", 403, $send($ann, $method, $path));
    }
    // The team's side does not exist for others.
    $any = (string) Str::uuid();
    foreach ([['GET', 'numbers'], ['GET', 'tools'], ['POST', 'replies'], ['PUT', 'replies/1'], ['DELETE', 'replies/1'], ['POST', 'views'], ['DELETE', 'views/1'], ['GET', 'requests'], ['POST', 'many'], ['GET', "requests/$any"], ['DELETE', "requests/$any"], ['GET', "requests/$any/now"], ['POST', "requests/$any/seen"], ['POST', "requests/$any/writing"], ['POST', "requests/$any/messages"], ['GET', "requests/$any/others"], ['POST', "requests/$any/merge"], ['GET', "requests/$any/server"], ['GET', "requests/$any/folder"], ['GET', "requests/$any/file"]] as [$method, $path]) {
        $is("stranger $method team/$path", '404 gone', $no($ann, $method, "$team/$path"));
    }

    // The team: members with different rights.
    $rights = fn (bool $answer, bool $assign, bool $manage): array => compact('answer', 'assign', 'manage');
    $is('member', 200, $send($admin, 'PUT', "$owner/members/$helper->id", $rights(true, true, false)));
    $is('member who reads', 200, $send($admin, 'PUT', "$owner/members/$reader->id", $rights(false, false, false)));
    $is('member who manages', 200, $send($admin, 'PUT', "$owner/members/$chief->id", $rights(true, true, true)));
    $is('an administrator needs no place', '422 member_admin', $no($admin, 'PUT', "$owner/members/$admin->id", $rights(true, true, true)));
    $is('nobody', '404 gone', $no($admin, 'PUT', "$owner/members/999999", $rights(true, true, true)));
    $is('rights as words', 422, $send($admin, 'PUT', "$owner/members/$helper->id", ['answer' => 'yes', 'assign' => 1, 'manage' => null]));
    $is('a member is no administrator', 403, $send($chief, 'GET', $owner));
    $send($helper, 'GET', $me);
    $is('rights told', [true, true, false], [$json('team.answer'), $json('team.assign'), $json('team.manage')]);
    $send($ann, 'GET', $me);
    $is('no team for a person', null, $json('team'));
    $is('servers to ask about', ['Support one', 'Support two'], array_column($json('servers'), 'name'));
    $send($weak, 'GET', $me);
    $is('without the right there is no server', [], $json('servers'));

    // Subjects.
    $question = fn (array $more = []): array => $more + ['key' => 'aaaaaaaa', 'label' => 'Since when?', 'kind' => 'line', 'options' => [], 'required' => true];
    $subject = fn (array $more = []): array => $more + ['name' => 'Test subject', 'help' => '', 'server' => 'need', 'active' => true, 'questions' => [$question(), $question(['key' => 'bbbbbbbb', 'label' => 'How bad?', 'kind' => 'choice', 'options' => ['A little', 'Very'], 'required' => false])]];
    $is('subject', 201, $send($admin, 'POST', "$owner/subjects", $subject()));
    $need = $json('id');
    $is('subject without a server', 201, $send($admin, 'POST', "$owner/subjects", $subject(['name' => 'Free', 'server' => 'no', 'questions' => []])));
    $free = $json('id');
    $is('subject with one if wanted', 201, $send($admin, 'POST', "$owner/subjects", $subject(['name' => 'Maybe', 'server' => 'may', 'questions' => []])));
    $may = $json('id');
    foreach (['no name' => ['name' => ''], 'long name' => ['name' => str_repeat('a', 81)], 'odd server' => ['server' => 'x'], 'choice without choices' => ['questions' => [$question(['kind' => 'choice'])]], 'two of the same key' => ['questions' => [$question(), $question()]], 'too many questions' => ['questions' => array_map(fn (int $n): array => $question(['key' => "aaaaaaa$n"]), range(0, 8))]] as $what => $bad) {
        $is("subject $what", 422, $send($admin, 'POST', "$owner/subjects", $subject($bad)));
    }
    $is('unknown subject', '404 gone', $no($admin, 'PUT', "$owner/subjects/999999", $subject()));
    $is('order', 204, $send($admin, 'PUT', "$owner/subjects/order", ['ids' => [$free, $need, $may, ...$subjectsBefore]]));
    $send($ann, 'GET', $me);
    $is('order seen', [$free, $need, $may], array_slice(array_column($json('subjects'), 'id'), 0, 3));

    // Settings.
    foreach (['a word for a number' => ['max_open' => '5'], 'too many' => ['max_open' => 101], 'odd zone' => ['hours' => ['zone' => 'Moon/Base']], 'end before the beginning' => ['hours' => ['days' => [['18:00', '09:00']]]], 'odd time' => ['hours' => ['days' => [['9', '18:00']]]], 'odd kind' => ['files' => ['kinds' => ['program']]], 'unknown egg' => ['without_eggs' => [999999]], 'long words' => ['welcome' => str_repeat('a', 501)]] as $what => $bad) {
        $is("settings $what", 422, $set($bad));
    }
    $is('settings hours without a day', 422, $send($admin, 'PUT', "$owner/options", ['hours' => ['on' => true, 'days' => array_fill(0, 7, null)] + $start['hours']] + $start));
    $is('which field', 'hours.days', $json('errors.0.meta.source_field'));

    // New requests.
    $ask = fn (array $more = []): array => $more + ['subject' => $need, 'server' => $one->uuid, 'text' => "The server **does not** start\nsince the update", 'answers' => ['aaaaaaaa' => 'Yesterday', 'bbbbbbbb' => 'Very']];
    foreach (['422 text_missing' => ['text' => "  \n "], '422 text_long' => ['text' => str_repeat('a', 10001)], '422 subject_missing' => ['subject' => 999999], '422 server_none' => ['server' => ''], '422 answer_missing' => ['answers' => []], '422 answer_long' => ['answers' => ['aaaaaaaa' => str_repeat('a', 201)]]] as $want => $bad) {
        $is("ask $want", $want, $no($ann, 'POST', "$me/requests", $ask($bad)));
    }
    $is('a choice that is none', '422 answer_missing', $no($ann, 'POST', "$me/requests", $ask(['answers' => ['aaaaaaaa' => 'x', 'bbbbbbbb' => 'Extremely']])));
    $is('the server of somebody else', '422 server_none', $no($stranger, 'POST', "$me/requests", $ask()));
    $is('a subuser without the right', '422 server_none', $no($weak, 'POST', "$me/requests", $ask()));
    $is('nothing was made', 0, Ticket::query()->whereIn('user_id', [$ann->id, $weak->id, $stranger->id])->count());
    $is('asked', 201, $send($ann, 'POST', "$me/requests", $ask(['once' => 'first-press-1'])));
    $first = $json('id');
    $is('pressed twice, made once', [201, $first], [$send($ann, 'POST', "$me/requests", $ask(['once' => 'first-press-1'])), $json('id')]);
    $is('the key of somebody else opens nothing', '422 server_none', $no($stranger, 'POST', "$me/requests", $ask(['once' => 'first-press-1'])));
    $is('told others', ['RequestOpened'], $said);
    $is('one letter planned', 1, Queue::pushed(Tell::class)->count());
    $send($ann, 'GET', "$me/requests/$first");
    $is('request', ['The server does not start', 'open', 'Support one', 'Yesterday', 1, false], [$json('title'), $json('state'), $json('server.name'), $json('answers.0.value'), count($json('messages')), $json('unread')]);
    $is('no fields of the team', false, array_key_exists('assigned', $json()) || array_key_exists('person_language', $json()));

    // Whom it is nothing of.
    foreach ([$stranger, $sub, $weak] as $other) {
        foreach ([['GET', ''], ['DELETE', ''], ['GET', '/now'], ['POST', '/seen'], ['POST', '/writing'], ['POST', '/messages'], ['POST', '/facts'], ['POST', '/solve'], ['POST', '/open'], ['PUT', '/rating'], ['POST', '/access'], ['DELETE', '/access'], ['GET', '/people'], ['PUT', '/people']] as [$method, $path]) {
            $is("$other->username $method $path", '404 gone', $no($other, $method, "$me/requests/$first$path", ['text' => 'x', 'hours' => 1, 'people' => []]));
        }
    }
    $send($sub, 'GET', "$me/requests");
    $is('empty list for a subuser', 0, $json('total'));
    $is('a number is no name', 404, $send($ann, 'GET', "$me/requests/".Ticket::query()->where('uuid', $first)->value('id')));

    // The team answers.
    $send($helper, 'GET', "$team/requests", ['q' => 'since the update']);
    $is('found by a word', [$first, "$p-ann", true], [$json('requests.0.id'), $json('requests.0.person'), $json('requests.0.unread')]);
    $send($helper, 'GET', "$team/requests", ['q' => '%']);
    $is('a percent sign is a percent sign', 0, $json('total'));
    $is('reader may not answer', '403 no_answer', $no($reader, 'POST', "$team/requests/$first/messages", ['text' => 'x']));
    $is('reader may not assign', '403 no_assign', $no($reader, 'POST', "$team/many", ['do' => 'assign', 'ids' => [$first], 'to' => $reader->id]));
    $is('reader may not solve', '403 no_answer', $no($reader, 'POST', "$team/many", ['do' => 'solve', 'ids' => [$first]]));
    $is('helper may not delete', '403 no_manage', $no($helper, 'DELETE', "$team/requests/$first"));
    $is('helper may not merge', '403 no_manage', $no($helper, 'POST', "$team/requests/$first/merge", ['into' => $first]));
    $is('helper may not write ready answers', '403 no_manage', $no($helper, 'POST', "$team/replies", ['name' => 'a', 'text' => 'b']));
    $is('note', 201, $send($helper, 'POST', "$team/requests/$first/messages", ['text' => 'Looks like SECRETNOTE', 'note' => true]));
    $note = collect($json('messages'))->firstWhere('inner', true);
    $is('note seen by the team', 'Looks like SECRETNOTE', $note['text'] ?? null);
    $send($ann, 'GET', "$me/requests/$first");
    $is('note not seen by the person', [false, 'open', false], [str_contains((string) $last->getContent(), 'SECRETNOTE'), $json('state'), $json('unread')]);
    $is('nor by its name', '404 gone', $no($ann, 'GET', "$me/requests/$first?before={$note['id']}"));
    $revision = $json('rev');
    $is('answer', 201, $send($helper, 'POST', "$team/requests/$first/messages", ['text' => 'Which version?', 'once' => 'answer-press']));
    $send($helper, 'POST', "$team/requests/$first/messages", ['text' => 'Which version?', 'once' => 'answer-press']);
    $is('answered once', 1, Message::query()->where('text', 'Which version?')->count());
    $send($ann, 'GET', "$me/requests/$first/now");
    $is('a new number says there is something', true, $json('rev') > $revision);
    $send($ann, 'GET', "$me/requests");
    $is('unread, waiting', [true, 'waiting'], [$json('requests.0.unread'), $json('requests.0.state')]);
    $send($ann, 'GET', $x = "/api/client/servers/$one->uuid/extensions/support");
    $is('mark at the server', [true, 1], [$json('on'), $json('unread')]);
    $is('no mark for others', 404, $send($stranger, 'GET', $x));
    $send($ann, 'POST', "$me/requests/$first/seen");
    $send($ann, 'GET', "$me/requests");
    $is('read', false, $json('requests.0.unread'));
    $is('odd state', '422 state_wrong', $no($helper, 'POST', "$team/requests/$first/messages", ['text' => 'x', 'then' => 'gone']));

    // Who is writing.
    $send($helper, 'POST', "$team/requests/$first/writing");
    $send($ann, 'GET', "$me/requests/$first/now");
    $is('writing', [['name' => "$p-helper", 'team' => true]], $json('writing'));
    Cache::forget('support:writing:'.Ticket::query()->where('uuid', $first)->value('id'));
    $send($helper, 'POST', "$team/requests/$first/writing", ['note' => true]);
    $send($ann, 'GET', "$me/requests/$first/now");
    $is('writing a note is not told', [], $json('writing'));
    $send($chief, 'GET', "$team/requests/$first/now");
    $is('but to the team', 1, count($json('writing')));

    // Names of the team can be left out.
    $set(['names' => false]);
    $send($ann, 'GET', "$me/requests/$first");
    $is('no names', false, str_contains((string) $last->getContent(), "$p-helper"));
    $set();

    // Files.
    $file = function (string $name, string $bytes): UploadedFile {
        file_put_contents($path = (string) tempnam(sys_get_temp_dir(), 'supp'), $bytes);

        return new UploadedFile($path, $name, null, null, true);
    };
    $picture = imagecreatetruecolor(50, 30);
    ob_start();
    imagepng($picture);
    $png = (string) ob_get_clean();
    $is('files', 201, $send($ann, 'POST', "$me/requests/$first/messages", ['text' => 'Here'], ['files' => [$file('shot.png', $png), $file('latest.log', "ok\n<script>alert(1)</script>")]]));
    $sent = collect($json('messages'))->last()['files'];
    $is('names', ['shot.png', 'latest.log'], array_column($sent, 'name'));
    $is('open again for the team', 'open', $json('state'));
    $is('picture', 200, $send($ann, 'GET', "$me/files/{$sent[0]['id']}"));
    $is('its headers', ['image/png', 'nosniff', true], [$last->headers->get('Content-Type'), $last->headers->get('X-Content-Type-Options'), str_contains((string) $last->headers->get('Content-Security-Policy'), 'sandbox')]);
    $send($ann, 'GET', "$me/files/{$sent[1]['id']}");
    $is('text only as a download', true, str_starts_with((string) $last->headers->get('Content-Disposition'), 'attachment') && str_starts_with((string) $last->headers->get('Content-Type'), 'text/plain'));
    $is('files are not kept by the browser', true, str_contains((string) $last->headers->get('Cache-Control'), 'no-store'));
    $is('team reads it', 200, $send($reader, 'GET', "$me/files/{$sent[1]['id']}"));
    foreach ([$stranger, $sub] as $other) {
        $is("file for $other->username", '404 gone', $no($other, 'GET', "$me/files/{$sent[0]['id']}"));
    }
    $is('one bad file stops all', '422 file_kind', $no($ann, 'POST', "$me/requests/$first/messages", ['text' => 'Here'], ['files' => [$file('a.png', $png), $file('a.exe', "MZ\0\0")]]));
    $is('too many files', '422 files_count', $no($ann, 'POST', "$me/requests/$first/messages", ['text' => 'Here'], ['files' => array_map(fn (int $n): UploadedFile => $file("$n.txt", 'text'), range(1, 6))]));
    $is('a file alone is enough', 201, $send($ann, 'POST', "$me/requests/$first/messages", [], ['files' => [$file('b.txt', 'text')]]));
    $set(['files' => ['day_mb' => 1]]);
    $is('a day full', '429 too_much_day', $no($ann, 'POST', "$me/requests/$first/messages", [], ['files' => [$file('c.txt', str_repeat('text ', 209716))]]));
    $set(['files' => ['on' => false]]);
    $is('files off', '422 files_off', $no($ann, 'POST', "$me/requests/$first/messages", [], ['files' => [$file('c.txt', 'text')]]));
    $set();
    $send($helper, 'POST', "$team/requests/$first/messages", ['text' => 'x', 'note' => true], ['files' => [$file('inner.txt', 'text')]]);
    $inner = collect($json('messages'))->last()['files'][0]['id'];
    $is('the file of a note', '404 gone', $no($ann, 'GET', "$me/files/$inner"));

    // Facts about the server.
    $is('facts', 200, $send($ann, 'POST', "$me/facts", ['server' => $one->uuid]));
    $facts = $json();
    $is('all parts', ['state', 'limits', 'software', 'console'], array_keys($facts['facts']));
    $is('limits', 128, $facts['facts']['limits']['memory']);
    $is('facts of another server', '422 server_none', $no($stranger, 'POST', "$me/facts", ['server' => $one->uuid]));
    $is('facts sent', 201, $send($ann, 'POST', "$me/requests/$first/facts", ['facts_key' => $facts['key'], 'facts' => ['limits', 'software', 'nonsense']]));
    $is('only the chosen parts', ['limits', 'software'], array_keys(collect($json('messages'))->last()['data']));
    $is('an old key', '422 facts_old', $no($ann, 'POST', "$me/requests/$first/facts", ['facts_key' => 'nothing', 'facts' => ['limits']]));
    $send($sub, 'POST', "$me/facts", ['server' => $one->uuid]);
    $is('the key of somebody else', '422 facts_old', $no($ann, 'POST', "$me/requests/$first/facts", ['facts_key' => $json('key'), 'facts' => ['limits']]));
    $send($ann, 'POST', "$me/facts", ['server' => $two->uuid]);
    $is('the key of another server', '422 facts_old', $no($ann, 'POST', "$me/requests/$first/facts", ['facts_key' => $json('key'), 'facts' => ['limits']]));

    // Access.
    $look = fn (string $path = 'server', array $query = []): string => $no($helper, 'GET', "$team/requests/$first/$path", $query);
    foreach (['server', 'folder', 'file'] as $path) {
        $is("no access yet: $path", '403 no_access', $look($path));
    }
    foreach ([0, 73, '5', null, 1.5] as $bad) {
        $is('hours '.json_encode($bad), '422 hours_wrong', $no($ann, 'POST', "$me/requests/$first/access", ['hours' => $bad]));
    }
    $is('given', 200, $send($ann, 'POST', "$me/requests/$first/access", ['hours' => 2]));
    $is('until', true, abs(strtotime((string) $json('access_until')) - time() - 7200) < 60);
    $is('looks', '200', $look());
    foreach (['server', 'folder', 'file'] as $path) {
        $is("who only reads does not look: $path", '403 no_answer', $no($reader, 'GET', "$team/requests/$first/$path"));
    }
    $is('but reads the conversation', 200, $send($reader, 'GET', "$team/requests/$first"));
    $look();
    $is('state and address', [true, "play.example.test:{$spare[0]->port}", ['console' => true, 'files' => true]], [is_array($json('state')), $json('address'), $json('may')]);
    $daemon = Pterodactyl\Facades\Daemon::server($one)->files();
    $daemon->putContent('/server.properties', "motd=Hello\nrcon.password=verysecret1\n");
    $daemon->putContent('/some.key', 'topsecret');
    $daemon->createDirectory('closed', '/');
    $daemon->putContent('/closed/a.txt', 'topsecret');
    $daemon->putContent('/binary.dat', "a\0b");
    $daemon->putContent('/large.txt', str_repeat('text ', 60000));
    // Closed only now, because Wings would not let us write them.
    $egg->forceFill(['file_denylist' => ['*.key', '/closed/']])->save();
    $is('folder', '200', $look('folder', ['path' => '/']));
    $names = array_column($json('entries'), 'name');
    $is('hidden files are not listed', [true, false, false], [in_array('server.properties', $names, true), in_array('some.key', $names, true), in_array('closed', $names, true)]);
    $is('file', '200', $look('file', ['path' => 'server.properties']));
    $is('without the password', [true, false, 1], [str_contains((string) $json('text'), 'motd=Hello'), str_contains((string) $json('text'), 'verysecret1'), $json('hidden')]);
    foreach (['some.key' => 'look_path', 'closed/a.txt' => 'look_path', '../../etc/passwd' => 'look_path', 'nothing.txt' => 'look_gone', 'no/such/place.txt' => 'look_gone', 'server.properties/a.txt' => 'look_gone', 'binary.dat' => 'look_no_text', 'large.txt' => 'look_big'] as $path => $want) {
        $is("file $path", $want, explode(' ', $look('file', ['path' => $path]))[1] ?? '');
    }
    $is('no such folder', 'look_gone', explode(' ', $look('folder', ['path' => 'no/such']))[1] ?? '');
    $is('closed folder', 'look_path', explode(' ', $look('folder', ['path' => 'closed']))[1] ?? '');
    $logged = fn (string $event): int => ActivityLog::query()->where('event', $event)->whereHas('subjects', fn ($some) => $some->where('subject_id', $one->id)->where('subject_type', $one->getMorphClass()))->count();
    $is('the owner of the server sees it, once an hour', [1, 1], [$logged('server:support.access'), $logged('server:support.look')]);
    $set(['access' => false]);
    $is('switched off by the owner of the panel', '403 no_access', $look());
    $set();
    Ticket::query()->where('uuid', $first)->update(['access_until' => now()->subSecond()]);
    $is('ran out', '403 no_access', $look());
    Artisan::call('support:tidy');
    $is('tidy ends it', [null, 1], [Ticket::query()->where('uuid', $first)->value('access_until'), $logged('server:support.access-end')]);
    $send($ann, 'POST', "$me/requests/$first/access", ['hours' => 2]);
    $is('taken back', [200, '403 no_access'], [$send($ann, 'DELETE', "$me/requests/$first/access"), $look()]);

    // Guests.
    $send($ann, 'GET', "$me/requests/$first/people");
    $is('who can come', ["$p-sub", "$p-weak"], array_column($json('people'), 'name'));
    $is('not a stranger', '422 guest_wrong', $no($ann, 'PUT', "$me/requests/$first/people", ['people' => [$stranger->uuid]]));
    $is('not anything', '422 guest_wrong', $no($ann, 'PUT', "$me/requests/$first/people", ['people' => 'x']));
    $is('invited', 200, $send($ann, 'PUT', "$me/requests/$first/people", ['people' => [$sub->uuid]]));
    $is('guest reads', 200, $send($sub, 'GET', "$me/requests/$first"));
    $is('as a guest', [true, false, false, false, false], [$json('guest'), $json('may.access'), $json('may.guests'), $json('may.rate'), $json('may.delete')]);
    $is('without the note', false, str_contains((string) $last->getContent(), 'SECRETNOTE'));
    $is('guest writes', 201, $send($sub, 'POST', "$me/requests/$first/messages", ['text' => 'Me too']));
    $is('guest reads files', 200, $send($sub, 'GET', "$me/files/{$sent[0]['id']}"));
    foreach ([['DELETE', ''], ['POST', '/solve'], ['POST', '/open'], ['PUT', '/rating'], ['POST', '/access'], ['DELETE', '/access'], ['GET', '/people'], ['PUT', '/people']] as [$method, $path]) {
        $is("guest $method $path", '403 not_yours', $no($sub, $method, "$me/requests/$first$path", ['hours' => 1, 'people' => []]));
    }
    // Lines of the console are for those with the right to it, also when somebody else sent them.
    $facts = function (User $from, array $parts) use ($send, $json, $me, $one, $first): int {
        $send($from, 'POST', "$me/facts", ['server' => $one->uuid]);

        return $send($from, 'POST', "$me/requests/$first/facts", ['facts_key' => $json('key'), 'facts' => $parts]);
    };
    $seat = fn (array $permissions): int => Subuser::query()->where(['user_id' => $sub->id, 'server_id' => $one->id])->update(['permissions' => json_encode($permissions)]);
    $theLast = fn (): array => (array) collect($json('messages'))->where('kind', 'facts')->last()['data'];
    $is('facts with the console', 201, $facts($ann, ['limits', 'console']));
    $send($sub, 'GET', "$me/requests/$first");
    $is('a guest with the right sees them', ['limits', 'console'], array_keys($theLast()));
    $seat(['user.read', 'ext.support.use']);
    $send($sub, 'GET', "$me/requests/$first");
    $is('a guest without it does not', ['limits', 'closed'], array_keys($theLast()));
    $is('nowhere in the answer', false, str_contains((string) $last->getContent(), '"lines"'));
    $seat(['websocket.connect', 'user.read', 'ext.support.use']);
    $is('facts of the guest', 201, $facts($sub, ['console']));
    $seat(['user.read', 'ext.support.use']);
    $send($sub, 'GET', "$me/requests/$first");
    $is('their own they may read again', ['console'], array_keys($theLast()));
    $send($reader, 'GET', "$team/requests/$first");
    $is('the team reads what was sent to it', ['console'], array_keys($theLast()));

    // Leaving the server ends an invitation for good.
    $seat(['websocket.connect', 'user.read', 'ext.support.use']);
    $back = fn (): Subuser => Subuser::query()->forceCreate(['user_id' => $sub->id, 'server_id' => $one->id, 'permissions' => ['websocket.connect', 'user.read', 'ext.support.use', 'ext.support.access']]);
    $gone = fn (): array => [$no($sub, 'GET', "$me/requests/$first"), $no($sub, 'GET', "$me/files/{$sent[0]['id']}")];
    Subuser::query()->where(['user_id' => $sub->id, 'server_id' => $one->id])->firstOrFail()->delete();
    $is('without access to the server the guest is out', ['404 gone', '404 gone'], $gone());
    $back();
    $is('and does not come back alone', ['404 gone', '404 gone'], $gone());
    $send($ann, 'GET', "$me/requests/$first");
    $is('the person sees it', ['guests_out', "$p-sub", []], [collect($json('messages'))->last()['text'], collect($json('messages'))->last()['data']['who'], $json('guests')]);
    $is('whose names is not told', false, str_contains((string) $last->getContent(), '"ids"'));
    $is('invited again', 200, $send($ann, 'PUT', "$me/requests/$first/people", ['people' => [$sub->uuid]]));
    // Without the panel telling us, for example while the extension was off.
    Subuser::query()->where(['user_id' => $sub->id, 'server_id' => $one->id])->delete();
    Artisan::call('support:tidy');
    $back();
    $is('found by the cleaner', ['404 gone', '404 gone'], $gone());
    $send($ann, 'PUT', "$me/requests/$first/people", ['people' => [$sub->uuid]]);

    // Access never shows more than the person who gave it may see.
    $is('a subuser asks', 201, $send($sub, 'POST', "$me/requests", $ask(['text' => 'From a subuser'])));
    $theirs = $json('id');
    $send($sub, 'POST', "$me/requests/$theirs/access", ['hours' => 1]);
    $send($helper, 'GET', "$team/requests/$theirs/server");
    $is('console yes, files no', ['console' => true, 'files' => false], $json('may'));
    $is('files refused', 403, $send($helper, 'GET', "$team/requests/$theirs/folder"));
    Subuser::query()->where('user_id', $sub->id)->update(['permissions' => json_encode(['ext.support.use'])]);
    $is('lost the right, ended the access', '403 no_access', $no($helper, 'GET', "$team/requests/$theirs/server"));

    // Assigning, several at once, ready answers, views.
    $is('assign', 200, $send($helper, 'POST', "$team/many", ['do' => 'assign', 'ids' => [$first, $theirs], 'to' => $helper->id]));
    $is('both', 2, $json('done'));
    $is('not to somebody who cannot answer', '422 member_wrong', $no($helper, 'POST', "$team/many", ['do' => 'assign', 'ids' => [$first], 'to' => $reader->id]));
    $is('not to a stranger', '422 member_wrong', $no($helper, 'POST', "$team/many", ['do' => 'assign', 'ids' => [$first], 'to' => $stranger->id]));
    foreach ([[], 'x', [1], array_fill(0, 101, $first)] as $bad) {
        $is('ids', '422 many_wrong', $no($helper, 'POST', "$team/many", ['do' => 'solve', 'ids' => $bad]));
    }
    $is('unknown thing to do', '422 many_wrong', $no($helper, 'POST', "$team/many", ['do' => 'explode', 'ids' => [$first]]));
    $send($helper, 'GET', "$team/requests", ['who' => 'me']);
    $is('with me', 2, $json('total'));
    $send($helper, 'GET', "$team/requests", ['who' => 'nobody', 'q' => "$p-ann"]);
    $is('nobody has it', 0, $json('total'));
    $send($helper, 'GET', "$team/requests", ['subject' => $need, 'sort' => 'old']);
    $is('by subject, oldest first', [2, $first], [$json('total'), $json('requests.0.id')]);
    $is('ready answer', 201, $send($chief, 'POST', "$team/replies", ['name' => 'Hi supp', 'text' => 'Hello {name}, {server}, {me}, {panel}, {other}']));
    $reply = $json('id');
    $is('answer several', 200, $send($helper, 'POST', "$team/many", ['do' => 'answer', 'ids' => [$first, $theirs], 'text' => 'Hello {name} on {server}, {other}', 'once' => 'many-press']));
    $is('each with the own name', [1, 1], [Message::query()->where('text', "Hello $p-ann on Support one, {other}")->count(), Message::query()->where('text', "Hello $p-sub on Support one, {other}")->count()]);
    $is('view', 201, $send($reader, 'POST', "$team/views", ['name' => 'Mine', 'filters' => ['state' => 'waiting', 'evil' => 1]]));
    $view = $json('id');
    $is('only known filters', ['state', 'who', 'subject', 'q', 'sort'], array_keys($json('filters')));
    $send($helper, 'GET', "$team/tools");
    $is('views are personal', false, in_array($view, array_column($json('views'), 'id'), true));
    $send($helper, 'DELETE', "$team/views/$view");
    $send($reader, 'GET', "$team/tools");
    $is('and nobody else deletes them', true, in_array($view, array_column($json('views'), 'id'), true));
    $is('reply removed', 204, $send($chief, 'DELETE', "$team/replies/$reply"));
    $is('numbers', 200, $send($reader, 'GET', "$team/numbers"));
    $is('no names in the numbers', false, str_contains((string) $last->getContent(), "$p-helper"));
    $is('count', 200, $send($reader, 'GET', "$team/count"));

    // Merge.
    $is('of two people', '422 merge_people', $no($chief, 'POST', "$team/requests/$theirs/merge", ['into' => $first]));
    $is('into itself', '409 merged', $no($chief, 'POST', "$team/requests/$first/merge", ['into' => $first]));
    $send($ann, 'POST', "$me/requests", $ask(['text' => 'The same again', 'subject' => $may, 'answers' => []]));
    $double = $json('id');
    $is('a guest would read more', '422 merge_guests', $no($chief, 'POST', "$team/requests/$double/merge", ['into' => $first]));
    $send($ann, 'PUT', "$me/requests/$first/people", ['people' => []]);
    $send($ann, 'PUT', "$me/requests/$double/people", ['people' => [$sub->uuid]]);
    $is('merged', [200, $first], [$send($chief, 'POST', "$team/requests/$double/merge", ['into' => $first]), $json('id')]);
    $is('its words are here', true, str_contains((string) $last->getContent(), 'The same again'));
    $send($ann, 'GET', "$me/requests/$double");
    $is('the old address leads on', $first, $json('merged'));
    $is('a guest of the old one learns nothing of the other', '404 gone', $no($sub, 'GET', "$me/requests/$double"));
    $is('nothing more goes in there', '409 merged', $no($ann, 'POST', "$me/requests/$double/messages", ['text' => 'x']));
    $send($ann, 'GET', "$me/requests");
    $is('one in the list', 1, $json('total'));

    // Somebody holds the lock of this person for too long.
    $lock = Cache::lock("support:person:$ann->id", 40);
    $lock->get();
    $is('a sentence and no error', '409 busy', $no($ann, 'POST', "$me/requests/$first/messages", ['text' => 'x']));
    $lock->release();
    $send($ann, 'POST', "$me/requests/$first/messages", ['text' => "a\u{202E}b\u{2066}\u{200F}c"]);
    $is('no signs that turn the text', "ab\u{200F}c", collect($json('messages'))->last()['text']);

    // Solved, rated, opened again.
    $said = [];
    $is('not rated before', '409 not_solved', $no($ann, 'PUT', "$me/requests/$first/rating", ['rating' => 'good']));
    $is('solved', [200, 'solved'], [$send($ann, 'POST', "$me/requests/$first/solve"), $json('state')]);
    $send($ann, 'POST', "$me/requests/$first/solve");
    $is('said once', ['RequestSolved'], $said);
    $is('no access when solved', '409 no_access', $no($ann, 'POST', "$me/requests/$first/access", ['hours' => 1]));
    $is('odd rating', '422 rating_wrong', $no($ann, 'PUT', "$me/requests/$first/rating", ['rating' => 'great']));
    $is('rated', [200, 'good'], [$send($ann, 'PUT', "$me/requests/$first/rating", ['rating' => 'good', 'text' => 'Fast']), $json('rating')]);
    $is('writing opens it', [201, 'open', null], [$send($ann, 'POST', "$me/requests/$first/messages", ['text' => 'It is back']), $json('state'), $json('rating')]);
    $is('said', ['RequestSolved', 'RequestAnswered', 'RequestReopened'], $said);
    $is('answer and solve', [201, 'solved'], [$send($helper, 'POST', "$team/requests/$first/messages", ['text' => 'Done', 'then' => 'solved']), $json('state')]);
    $is('open again', [200, 'open'], [$send($ann, 'POST', "$me/requests/$first/open"), $json('state')]);

    // Letters. The job is run here; the letters are caught.
    $tell = function (string $text) use ($p): array {
        Notification::fake();
        (new Tell(Message::query()->where('text', $text)->latest('id')->firstOrFail()->id))->handle();

        return collect(User::query()->where('username', 'like', "$p-%")->orWhere('root_admin', true)->get())->filter(fn (User $one): bool => Notification::sent($one, Letter::class)->isNotEmpty())->pluck('username')->sort()->values()->all();
    };
    $send($helper, 'POST', "$team/requests/$first/messages", ['text' => 'Read <b>this</b>']);
    $is('letter to the person', ["$p-ann"], $tell('Read <b>this</b>'));
    $letter = Notification::sent($ann, Letter::class)->first()->toMail();
    $body = (string) $letter->view['html'];
    $is('letter', ['New answer to your request', true, false, true], [$letter->subject, str_contains($body, 'Read &lt;b&gt;this&lt;/b&gt;'), str_contains($body, '<b>this</b>'), str_contains($body, "/account/support/$first")]);
    $set(['mail_title' => true]);
    $tell('Read <b>this</b>');
    $is('with the title when the owner wants it', 'Answer: The server does not start', Notification::sent($ann, Letter::class)->first()->toMail()->subject);
    $set();
    DB::table('users')->where('id', $ann->id)->update(['language' => 'ar']);
    $tell('Read <b>this</b>');
    $letter = Notification::sent($ann->fresh(), Letter::class)->first()->toMail();
    $is('in the language of the person', [true, true], [str_starts_with((string) $letter->subject, 'رد'), str_contains((string) $letter->view['html'], 'dir="rtl"')]);
    $send($ann, 'GET', '/api/client/extensions/support');
    $is('names of the subjects too', true, in_array('خادمي لا يعمل', array_column($json('subjects'), 'name'), true));
    DB::table('users')->where('id', $ann->id)->update(['language' => 'en']);
    $send($ann, 'POST', "$me/requests/$first/seen");
    $is('none when read', [], $tell('Read <b>this</b>'));
    $send($helper, 'POST', "$team/requests/$first/messages", ['text' => 'Second']);
    $send($ann, 'PUT', "$me/mail", ['mail' => false]);
    $is('none when switched off by the person', [], $tell('Second'));
    $send($ann, 'PUT', "$me/mail", ['mail' => true]);
    $set(['mail' => false]);
    $is('none when switched off by the owner', [], $tell('Second'));
    $set();
    $is('none about a note', [], $tell('Looks like SECRETNOTE'));
    $send($ann, 'POST', "$me/requests/$first/messages", ['text' => 'For the team']);
    $is('only to whoever has it', ["$p-helper"], $tell('For the team'));
    $send($helper, 'POST', "$team/many", ['do' => 'assign', 'ids' => [$first], 'to' => null]);
    $all = $tell('For the team');
    $is('nobody has it: the team', [], array_diff(["$p-chief", "$p-helper", "$p-reader"], $all));
    $is('a person cannot switch letters for the team', null, (function () use ($send, $stranger, $me): mixed {
        $send($stranger, 'PUT', "$me/mail", ['mail_team' => true]);

        return (new ExtensionSettings('support'))->forUser($stranger)->get('mail_team');
    })());

    // Limits.
    $set(['max_open' => 1]);
    $is('too many open', '429 too_many_open', $no($ann, 'POST', "$me/requests", $ask()));
    $set(['max_new_day' => 2]);
    $is('too many in a day', '429 too_many_new', $no($ann, 'POST', "$me/requests", $ask()));
    $set(['max_messages_hour' => 3]);
    $is('too many messages', '429 too_many_messages', $no($ann, 'POST', "$me/requests/$first/messages", ['text' => 'x']));
    $is('the team has no limit', 201, $send($helper, 'POST', "$team/requests/$first/messages", ['text' => 'Still here']));
    $set(['without_eggs' => [$egg->id]]);
    $is('left out egg', ['422 server_none', '422 server_none'], [$no($ann, 'POST', "$me/requests", $ask()), $no($ann, 'POST', "$me/facts", ['server' => $one->uuid])]);
    $send($ann, 'GET', "/api/client/servers/$one->uuid/extensions/support");
    $is('and no page on the server', false, $json('on'));
    $set();

    // By itself.
    Ticket::query()->where('uuid', $first)->update(['last_at' => now()->subDays(8)]);
    $set(['silent_days' => 0]);
    Artisan::call('support:tidy');
    $is('never', 'waiting', Ticket::query()->where('uuid', $first)->value('state'));
    $set();
    Artisan::call('support:tidy');
    $is('solved after a week', 'solved', Ticket::query()->where('uuid', $first)->value('state'));
    $is('and says so', 'quiet', Message::query()->where('kind', 'event')->where('ticket_id', Ticket::query()->where('uuid', $first)->value('id'))->latest('id')->value('text'));

    // To take along, and to make it go away.
    $unzip = function () use (&$last): array {
        $zip = new ZipArchive;
        $zip->open($last->getFile()->getPathname());
        $data = [$zip->numFiles, (string) $zip->getFromName('requests.json')];
        $zip->close();

        return $data;
    };
    $is('export', 200, $send($ann, 'GET', "$me/export"));
    [$count, $text] = $unzip();
    $is('files and words, no notes', [4, true, false], [$count, str_contains($text, 'The same again'), str_contains($text, 'SECRETNOTE')]);
    $is('export for the owner', 200, $send($admin, 'POST', "$owner/people/$ann->id/export"));
    $is('with notes', true, str_contains($unzip()[1], 'SECRETNOTE'));
    $send($admin, 'GET', "$owner/people", ['q' => "$p-ann"]);
    $is('found', [$ann->id, 1], [$json('people.0.id'), $json('people.0.requests')]);
    $places = File::query()->whereIn('message_id', Message::query()->where('ticket_id', Ticket::query()->where('uuid', $first)->value('id'))->select('id'))->get()->map(fn (File $some): string => $some->place());
    $is('files are there', [4, 4], [$places->count(), $places->filter(fn (string $place): bool => Storage::disk('local')->exists($place))->count()]);
    $set(['own_delete' => false]);
    $is('not here', '403 no_delete', $no($ann, 'DELETE', "$me/requests/$first"));
    $set();
    $is('deleted by the person', 204, $send($ann, 'DELETE', "$me/requests/$first"));
    $is('with its files', 0, $places->filter(fn (string $place): bool => Storage::disk('local')->exists($place))->count());
    $is('and the merged one', 0, Ticket::query()->where('user_id', $ann->id)->count());

    $is('old ones go', 1, (function () use ($theirs): int {
        Ticket::query()->where('uuid', $theirs)->update(['state' => 'solved', 'solved_at' => now()->subDays(366)]);
        Artisan::call('support:tidy');

        return 1 - Ticket::query()->where('uuid', $theirs)->count();
    })());

    // A server goes: the conversation stays.
    $send($ann, 'POST', "$me/requests", $ask(['server' => $two->uuid, 'text' => 'About two']));
    $kept = $json('id');
    $send($ann, 'POST', "$me/requests/$kept/access", ['hours' => 1]);
    app(DeletesServers::class)->withForce()->delete($two);
    $two = null;
    $is('still readable', 200, $send($ann, 'GET', "$me/requests/$kept"));
    $is('with the name of the server', ['Support two', null, null], [$json('server.name'), $json('server.id'), $json('access_until')]);
    $is('subject goes, the name stays', [204, 'Test subject'], [$send($admin, 'DELETE', "$owner/subjects/$need"), Ticket::query()->where('uuid', $kept)->value('subject_name')]);

    // A person goes.
    $send($helper, 'POST', "$team/many", ['do' => 'assign', 'ids' => [$kept], 'to' => $helper->id]);
    $send($helper, 'POST', "$team/requests/$kept/messages", ['text' => 'From the helper'], ['files' => [$file('helper.txt', 'text')]]);
    $theirFile = File::query()->where('name', 'helper.txt')->firstOrFail()->place();
    $helperId = $helper->id;
    $helper->delete();
    $is('no member, not given to them', [0, null], [Member::query()->where('user_id', $helperId)->count(), Ticket::query()->where('uuid', $kept)->value('assigned_id')]);
    $send($chief, 'GET', "$team/requests/$kept");
    $is('a sentence in place of the words', [1, false, false, false], [collect($json('messages'))->where('kind', 'gone')->whereNull('name')->where('text', '')->count(), str_contains((string) $last->getContent(), 'From the helper'), str_contains((string) $last->getContent(), "$p-helper"), Storage::disk('local')->exists($theirFile)]);

    // The data of a guest go, the account stays.
    $send($ann, 'POST', "$me/requests", $ask(['text' => 'With a guest', 'subject' => $may, 'answers' => []]));
    $shared = $json('id');
    $send($ann, 'PUT', "$me/requests/$shared/people", ['people' => [$sub->uuid]]);
    $send($sub, 'POST', "$me/requests/$shared/messages", ['text' => 'Words of a guest'], ['files' => [$file('guest.txt', 'text')]]);
    $theirFile = File::query()->where('name', 'guest.txt')->firstOrFail()->place();
    $is('forget the guest', 200, $send($admin, 'DELETE', "$owner/people/$sub->id"));
    $send($ann, 'GET', "$me/requests/$shared");
    $is('nothing of the guest', [1, false, false, false, []], [collect($json('messages'))->where('kind', 'gone')->count(), str_contains((string) $last->getContent(), 'Words of a guest'), str_contains((string) $last->getContent(), "$p-sub"), Storage::disk('local')->exists($theirFile), $json('guests')]);
    // An account that went without the panel telling us.
    $send($ann, 'PUT', "$me/requests/$shared/people", ['people' => [$weak->uuid]]);
    $send($weak, 'POST', "$me/requests/$shared/messages", ['text' => 'Words of the weak']);
    DB::table('users')->where('id', $weak->id)->delete();
    Cache::forget('support:names');
    Artisan::call('support:tidy');
    $send($ann, 'GET', "$me/requests/$shared");
    $is('found by the cleaner too', [2, false], [collect($json('messages'))->where('kind', 'gone')->count(), str_contains((string) $last->getContent(), "$p-weak")]);
    $is('deleted by the team', 204, $send($chief, 'DELETE', "$team/requests/$shared"));
    $is('the log keeps no title', false, str_contains((string) json_encode(ActivityLog::query()->where('event', 'admin:support.delete')->latest('id')->firstOrFail()->properties), 'With a guest'));
    $is('the request stays', 200, $send($ann, 'GET', "$me/requests/$kept"));
    $is('forget', [200, 1], [$send($admin, 'DELETE', "$owner/people/$ann->id"), $json('deleted')]);
    $send($sub, 'POST', "$me/requests", $ask(['subject' => $free, 'server' => null, 'answers' => [], 'text' => 'Before I go']));
    $is('asked without a server', 201, $last->getStatusCode());
    $subId = $sub->id;
    $sub->delete();
    $is('all of a deleted account goes', 0, Ticket::query()->where('user_id', $subId)->count());
    $is('member removed', 204, $send($admin, 'DELETE', "$owner/members/$chief->id"));
    $is('and out at once', '404 gone', $no($chief, 'GET', "$team/requests"));

    // Every line in the activity log has words.
    $words = trans()->getLoader();
    foreach (['access', 'access-end', 'look'] as $key) {
        $is("activity $key", true, trans()->has("activity.server.support.$key"));
    }
    foreach (['options', 'subject', 'subject-delete', 'member', 'member-delete', 'export', 'forget', 'delete'] as $key) {
        $is("activity $key", true, trans()->has("activity.admin.support.$key"));
    }
} finally {
    foreach (array_filter([$one, $two]) as $server) {
        app(DeletesServers::class)->withForce()->delete($server->fresh());
    }
    User::query()->where('username', 'like', "$p-%")->get()->each->delete();
    Subject::query()->whereNotIn('id', $subjectsBefore)->delete();
    foreach ($subjectsBefore as $place => $id) {
        Subject::query()->whereKey($id)->update(['place' => $place]);
    }
    Allocation::query()->whereKey($spare[0]->id)->update(['ip_alias' => $named]);
    $egg->delete();
    $before === null ? $settings->forget('options') : $settings->set('options', $before);
    ActivityLog::query()->where('event', 'like', 'admin:support.%')->where('timestamp', '>', now()->subMinutes(10))->delete();
}
$is('nothing left', [0, 0], [User::query()->where('username', 'like', "$p-%")->count(), Ticket::query()->whereNotIn('user_id', User::query()->select('id'))->count()]);
// Uploads and exports that were made here but never sent to a browser.
array_map(unlink(...), array_filter(glob(sys_get_temp_dir().'/supp*') ?: [], fn (string $one): bool => is_file($one) && filemtime($one) >= $begun && preg_match('~/supp[0-9A-Za-z]{6,}$~', $one) === 1));
echo $wrong === 0 ? "all $asked right\n" : "$wrong of $asked wrong\n";
exit($wrong === 0 ? 0 : 1);
