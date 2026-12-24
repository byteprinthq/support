<?php

// The parts that need no request: hours, files, paths, cleaning, filters. php units.php; needs the installed extension, changes nothing.
declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Support\Access;
use Support\Cleaner;
use Support\Hidden;
use Support\Hours;
use Support\Refused;
use Support\Store;
use Support\TeamController;

require '/app/vendor/autoload.php';
(require '/app/bootstrap/app.php')->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$wrong = $asked = 0;
$is = function (string $what, mixed $want, mixed $got) use (&$wrong, &$asked): void {
    $asked++;
    if ($want !== $got) {
        $wrong++;
        echo "WRONG $what: wanted ", json_encode($want), ', got ', json_encode($got), "\n";
    }
};
$why = function (callable $do): string {
    try {
        $do();
    } catch (Refused $no) {
        return $no->reason;
    }

    return '';
};

// Hours. 21 December 2026 is a Monday.
$hours = ['on' => true, 'zone' => 'Europe/Vienna', 'days' => [['09:00', '18:00'], null, null, null, ['20:00', '23:59'], null, null], 'note' => 'Call us'];
$at = fn (string $moment, array $more = []): array => Hours::at($more + $hours, CarbonImmutable::parse($moment, 'Europe/Vienna'));
$is('hours off', true, $at('2026-12-21 03:00', ['on' => false])['here']);
$is('before', ['here' => false, 'next' => '2026-12-21T08:00:00+00:00', 'note' => 'Call us'], $at('2026-12-21 08:59:59'));
$is('begins', true, $at('2026-12-21 09:00:00')['here']);
$is('last second', true, $at('2026-12-21 17:59:59')['here']);
$is('ends', '2026-12-25T19:00:00+00:00', $at('2026-12-21 18:00:00')['next']);
$is('until midnight', true, $at('2026-12-25 23:59:30')['here']);
$is('after midnight', '2026-12-28T08:00:00+00:00', $at('2026-12-26 00:00:00')['next']);
$is('next week', '2026-12-28T08:00:00+00:00', $at('2026-12-21 19:00', ['days' => [['09:00', '18:00'], null, null, null, null, null, null]])['next']);
$is('summer time', '2026-03-30T07:00:00+00:00', $at('2026-03-28 12:00')['next']);
$is('nobody ever', null, $at('2026-12-21 19:00', ['days' => array_fill(0, 7, null)])['next']);

// Files.
$folder = sys_get_temp_dir().'/support-units';
@mkdir($folder);
$rules = ['kinds' => ['picture', 'text', 'archive', 'pdf'], 'max_mb' => 1];
$file = function (string $name, string $bytes) use ($folder): UploadedFile {
    file_put_contents($path = "$folder/".md5($name.strlen($bytes)), $bytes);

    return new UploadedFile($path, $name, 'image/png', null, true);
};
$look = fn (string $name, string $bytes, array $more = []): array => Store::look($file($name, $bytes), $more + $rules);
$draw = function (int $wide, int $high, callable $out): string {
    $picture = imagecreatetruecolor($wide, $high);
    imagefilledrectangle($picture, 0, 0, intdiv($wide, 2), $high, (int) imagecolorallocate($picture, 220, 30, 30));
    ob_start();
    $out($picture);

    return (string) ob_get_clean();
};
$png = $draw(60, 40, imagepng(...));
$jpg = $draw(60, 40, fn ($picture) => imagejpeg($picture, null, 95));
$secret = '<?php echo "still here"; ?>';
$found = $look('a.png', $png.$secret);
$is('picture', ['picture', 60, 40], [$found['kind'], $found['width'], $found['height']]);
$is('nothing behind the picture stays', false, str_contains((string) $found['bytes'], 'still here'));
$is('a picture with the wrong ending gets its own', 'evil.png', $look('evil.php', $png)['name']);
$exif = "Exif\0\0"."II*\0\x08\0\0\0"."\x01\0"."\x12\x01\x03\0\x01\0\0\0\x06\0\0\0"."\0\0\0\0";
$turned = $look('phone.jpg', substr($jpg, 0, 2)."\xff\xe1".pack('n', strlen($exif) + 2).$exif.substr($jpg, 2));
$is('a photo stands upright', [40, 60], [$turned['width'], $turned['height']]);
$is('and says nothing about the phone', false, str_contains((string) $turned['bytes'], 'Exif'));
$above = imagecolorsforindex($one = imagecreatefromstring((string) $turned['bytes']), (int) imagecolorat($one, 20, 5));
$is('turned the right way', true, $above['red'] > 150 && $above['green'] < 100);
$is('half a picture', 'file_broken', $why(fn () => $look('b.png', substr($png, 0, 40))));
$is('huge picture', 'picture_big', $why(fn () => $look('c.png', substr($png, 0, 16).pack('NN', 30000, 30000).substr($png, 24))));
$is('log', ['latest.log', 'text'], array_values(array_intersect_key($look('latest.log', "[12:00] ok\n"), ['name' => 1, 'kind' => 1])));
$is('script', 'start.bat.txt', $look('start.bat', "@echo off\r\n")['name']);
$is('page', 'page.html.txt', $look('page.html', '<script>alert(1)</script>')['name']);
$is('drawing', 'x.svg.txt', $look('x.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>')['name']);
$is('pdf', 'pdf', $look('a.pdf', "%PDF-1.4\n%x")['kind']);
$zip = function (string $inside) use ($folder): string {
    ($all = new ZipArchive)->open("$folder/made.zip", ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $all->addFromString($inside, 'text');
    $all->close();

    return (string) file_get_contents("$folder/made.zip");
};
$is('zip', 'archive', $look('world.zip', $zip('world/level.dat'))['kind']);
$is('zip with another ending', 'pack.mcpack.zip', $look('pack.mcpack', $zip('manifest.json'))['name']);
$is('a program in a zip that runs by a double click', 'file_kind', $why(fn () => $look('mod.zip', $zip('META-INF/MANIFEST.MF'))));
$is('broken zip', 'file_kind', $why(fn () => $look('a.zip', "PK\x03\x04".str_repeat("\0", 30))));
$is('program', 'file_kind', $why(fn () => $look('a.exe', "MZ\x90\0\x03\0\0\0")));
$is('program with a fine name', 'file_kind', $why(fn () => $look('a.txt', "\x7fELF\x02\x01\x01\0\0\0")));
$is('zero in the middle', 'file_kind', $why(fn () => $look('a.txt', str_repeat('a', 9000)."\0".'b')));
$is('empty', 'file_empty', $why(fn () => $look('a.txt', '')));
$is('too big', 'file_big', $why(fn () => $look('a.txt', str_repeat('a', 1024 * 1024 + 1))));
$is('kind not allowed', 'file_kind', $why(fn () => $look('a.txt', 'text', ['kinds' => ['picture']])));
$is('direction signs', false, (bool) preg_match('/\x{202e}/u', $look("a\u{202e}txt.exe", 'text')['name']));
$is('folders in the name', false, (bool) preg_match('~[/\\\\]~', $look('..\\..\\a.txt', 'text')['name']));
$is('long name', true, mb_strlen($look(str_repeat('ü', 300).'.txt', 'text')['name']) <= 120);
array_map(unlink(...), glob("$folder/*") ?: []);
rmdir($folder);

// Places on a server.
$is('path', 'a/b/c', Access::path('/a//b/./c/'));
$is('root', '', Access::path('/'));
foreach (['..', 'a/../b', '../../etc/passwd', "a\0b", 'a\\..\\b', "\xff"] as $bad) {
    $is('refused '.json_encode(mb_scrub($bad)), 'look_path', $why(fn () => Access::path($bad)));
}
$is('three points are a name', 'a/...', Access::path('a/...'));
$hidden = new Hidden(['*.key', '/private/', 'logs/*.gz', '!open.key']);
$is('hidden', [true, true, true, false, false, true, false], [$hidden->has('a/b.key'), $hidden->has('private/x/y'), $hidden->has('logs/a.gz'), $hidden->has('open.key'), $hidden->has('x/private.txt'), $hidden->has('private', true), $hidden->has('private')]);

// Private things.
$cleaner = new Cleaner(['hunter2-long']);
$clean = $cleaner->clean("password: abc123xyz\njoined /203.0.113.7:5000\nmail max@example.org\nvalue hunter2-long\nversion 1.21.4 at 127.0.0.1");
foreach (['abc123xyz', '203.0.113.7', 'max@example.org', 'hunter2-long'] as $gone) {
    $is("no $gone", false, str_contains($clean, $gone));
}
$is('the rest stays', true, str_contains($clean, 'version 1.21.4 at 127.0.0.1'));

// Filters of the list.
$is('filters', ['state' => 'going', 'who' => '', 'subject' => null, 'q' => '', 'sort' => 'new'], TeamController::filters(['state' => ['x'], 'who' => 'root; --', 'subject' => '-1', 'q' => ['a'], 'sort' => 'x']));
$is('filters kept', ['state' => 'solved', 'who' => '12', 'subject' => 3, 'q' => 'a b', 'sort' => 'old'], TeamController::filters(['state' => 'solved', 'who' => '12', 'subject' => 3, 'q' => ' a b ', 'sort' => 'old', 'more' => 1]));

echo $wrong === 0 ? "all $asked right\n" : "$wrong of $asked wrong\n";
exit($wrong === 0 ? 0 : 1);
