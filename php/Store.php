<?php

declare(strict_types=1);

namespace Support;

use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;
use Support\Models\File;
use Support\Models\Message;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

/**
 * Files people send. What a file is, is decided by its bytes and never by its name. A picture is drawn again, so that nothing but the
 * picture is left of it. Everything else only ever leaves as a download.
 */
final class Store
{
    /** A picture has to fit into the memory of a PHP process twice. The page makes larger ones smaller before it sends them. */
    private const int MOST_PIXELS = 12_600_000;

    private const int LONGEST_SIDE = 2560;

    private const array TEXTS = ['txt', 'log', 'md', 'csv', 'json', 'yml', 'yaml', 'toml', 'ini', 'cfg', 'conf', 'properties', 'lua', 'sk'];

    /**
     * Looks at a file. Nothing is kept yet, so that one bad file stops the whole message.
     *
     * @param  array{kinds: list<string>, max_mb: int}  $rules
     * @return array{name: string, kind: string, mime: string, bytes: string|null, path: string, width: int|null, height: int|null}
     */
    public static function look(UploadedFile $file, array $rules): array
    {
        $name = self::name($file->getClientOriginalName());
        if (! $file->isValid()) {
            throw new Refused('file_broken', names: ['file' => $name], field: 'files');
        }
        if ($file->getSize() > $rules['max_mb'] * 1024 * 1024) {
            throw new Refused('file_big', names: ['file' => $name, 'size' => $rules['max_mb']], field: 'files');
        }
        $path = (string) $file->getRealPath();
        $begin = (string) file_get_contents($path, length: 16);
        if ($begin === '') {
            throw new Refused('file_empty', names: ['file' => $name], field: 'files');
        }
        $found = self::kind($begin, $path);
        if ($found === null || ! in_array($found[0], $rules['kinds'], true)) {
            throw new Refused('file_kind', names: ['file' => $name], field: 'files');
        }
        [$kind, $mime, $ending] = $found;
        if ($kind === 'picture') {
            return self::redraw((string) file_get_contents($path), $name) + ['path' => $path];
        }
        $had = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        // "start.bat" with text in it arrives as "start.bat.txt": it opens in an editor instead of running.
        if ($kind === 'text' ? ! in_array($had, self::TEXTS, true) : $had !== $ending) {
            $name = Str::limit($name, 180, '').".$ending";
        }

        return ['name' => $name, 'kind' => $kind, 'mime' => $mime, 'bytes' => null, 'path' => $path, 'width' => null, 'height' => null];
    }

    /** @param array{name: string, kind: string, mime: string, bytes: string|null, path: string, width: int|null, height: int|null} $file */
    public static function keep(Message $message, array $file): File
    {
        $kept = new File(['uuid' => (string) Str::uuid(), 'message_id' => $message->id, 'user_id' => $message->user_id, 'size' => $file['bytes'] === null ? (int) filesize($file['path']) : strlen($file['bytes'])] + array_diff_key($file, ['bytes' => 1, 'path' => 1]));
        $from = $file['bytes'] ?? fopen($file['path'], 'rb');
        try {
            if ($from === false || ! Storage::disk('local')->put($kept->place(), $from)) {
                throw new Refused('not_kept', 500);
            }
        } catch (FilesystemException $trouble) {
            // The owner reads the cause in the panel's log, the person a sentence.
            report($trouble);
            throw new Refused('not_kept', 500);
        } finally {
            if (is_resource($from)) {
                fclose($from);
            }
        }
        $kept->save();

        return $kept;
    }

    public static function send(File $file, bool $download): Response
    {
        $disk = Storage::disk('local');
        if (! $disk->exists($file->place())) {
            throw new Refused('file_gone', 404);
        }
        $shown = $file->kind === 'picture' && ! $download;
        $answer = $shown ? $disk->response($file->place(), $file->name, ['Content-Type' => $file->mime], 'inline') : $disk->download($file->place(), $file->name, ['Content-Type' => $file->kind === 'text' ? 'text/plain; charset=UTF-8' : $file->mime]);
        // Not kept by the browser: whoever is taken out of a conversation cannot open its files again.
        $answer->headers->add(['X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox", 'Cache-Control' => 'private, no-store', 'Cross-Origin-Resource-Policy' => 'same-origin']);

        return $answer;
    }

    /** @param iterable<File> $files */
    public static function drop(iterable $files): void
    {
        foreach ($files as $file) {
            Storage::disk('local')->delete($file->place());
        }
    }

    private static function name(string $name): string
    {
        $name = mb_scrub($name, 'UTF-8');
        // Signs that turn the direction of a text could dress "exe.txt" up as something else.
        $name = (string) preg_replace('~[\x00-\x1f\x7f<>:"/\\\\|?*%\x{200b}-\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]+~u', '_', $name);
        $name = trim($name, " .\t");
        $ending = pathinfo($name, PATHINFO_EXTENSION);
        if (mb_strlen($name) > 120) {
            $name = mb_substr($name, 0, 100).(preg_match('/^\w{1,12}$/', $ending) ? ".$ending" : '');
        }

        return $name === '' ? 'file' : $name;
    }

    /** @return array{string, string, string}|null */
    private static function kind(string $begin, string $path): ?array
    {
        return match (true) {
            str_starts_with($begin, "\x89PNG\r\n\x1a\n"), str_starts_with($begin, "\xff\xd8\xff"), preg_match('~^GIF8[79]a~', $begin) === 1,
            str_starts_with($begin, 'RIFF') && substr($begin, 8, 4) === 'WEBP' => ['picture', '', ''],
            str_starts_with($begin, '%PDF-') => ['pdf', 'application/pdf', 'pdf'],
            str_starts_with($begin, "PK\x03\x04") && self::isZip($path) => ['archive', 'application/zip', 'zip'],
            str_starts_with($begin, "\x1f\x8b\x08") => ['archive', 'application/gzip', 'gz'],
            self::isText((string) file_get_contents($path)) => ['text', 'text/plain', 'txt'],
            default => null,
        };
    }

    private static function isText(string $bytes): bool
    {
        return preg_match('~[\x00-\x08\x0e-\x1a\x1c-\x1f]~', $bytes) === 0 && (mb_check_encoding($bytes, 'UTF-8') || mb_check_encoding($bytes, 'Windows-1252'));
    }

    private static function isZip(string $path): bool
    {
        $zip = new ZipArchive;
        $good = $zip->open($path, ZipArchive::RDONLY) === true;
        // Java programs, phone apps and office files are zip files too. The first two run by a double click.
        $runs = $good && ($zip->locateName('META-INF/MANIFEST.MF', ZipArchive::FL_NOCASE) !== false || $zip->locateName('AndroidManifest.xml', ZipArchive::FL_NOCASE) !== false);
        if ($good) {
            $zip->close();
        }

        return $good && ! $runs;
    }

    /** @return array{name: string, kind: string, mime: string, bytes: string, width: int, height: int} */
    private static function redraw(string $bytes, string $name): array
    {
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new Refused('file_broken', names: ['file' => $name], field: 'files');
        }
        if ($size[0] * $size[1] > self::MOST_PIXELS) {
            throw new Refused('picture_big', names: ['file' => $name], field: 'files');
        }
        $picture = @imagecreatefromstring($bytes);
        if (! $picture instanceof GdImage) {
            throw new Refused('file_broken', names: ['file' => $name], field: 'files');
        }
        $photo = $size[2] === IMAGETYPE_JPEG;
        if ($photo) {
            $picture = self::upright($picture, $bytes);
        }
        [$width, $height] = [imagesx($picture), imagesy($picture)];
        $part = min(1, self::LONGEST_SIDE / max($width, $height));
        if ($part < 1) {
            $small = imagescale($picture, max(1, (int) round($width * $part)), max(1, (int) round($height * $part)));
            $picture = $small instanceof GdImage ? $small : $picture;
        }
        ob_start();
        if ($photo) {
            imagejpeg($picture, null, 86);
        } else {
            imagepalettetotruecolor($picture);
            imagealphablending($picture, false);
            imagesavealpha($picture, true);
            imagepng($picture, null, 6);
        }
        $made = (string) ob_get_clean();
        $ending = $photo ? 'jpg' : 'png';

        return ['name' => Str::limit(pathinfo($name, PATHINFO_FILENAME) ?: 'picture', 180, '').".$ending", 'kind' => 'picture', 'mime' => $photo ? 'image/jpeg' : 'image/png', 'bytes' => $made, 'width' => imagesx($picture), 'height' => imagesy($picture)];
    }

    /** Phones store a photo lying on its side and note how to turn it. The note goes away with everything else, so the picture is turned. */
    private static function upright(GdImage $picture, string $bytes): GdImage
    {
        $turn = match (self::turned($bytes)) {
            3 => 180, 6 => 270, 8 => 90, default => 0
        };
        $turned = $turn === 0 ? false : imagerotate($picture, $turn, 0);

        return $turned instanceof GdImage ? $turned : $picture;
    }

    /** Reads the one number we need out of the EXIF part, because PHP's own reader is an extension many panels do not have. */
    public static function turned(string $jpeg): int
    {
        $at = 2;
        while ($at + 4 < strlen($jpeg) && $jpeg[$at] === "\xff") {
            $long = unpack('n', $jpeg, $at + 2)[1];
            if ($jpeg[$at + 1] === "\xe1" && substr($jpeg, $at + 4, 6) === "Exif\0\0") {
                $exif = substr($jpeg, $at + 10, $long - 8);
                if (strlen($exif) < 14) {
                    return 1;
                }
                [$two, $four] = str_starts_with($exif, 'II') ? ['v', 'V'] : ['n', 'N'];
                $list = unpack($four, $exif, 4)[1];
                if ($list + 2 > strlen($exif)) {
                    return 1;
                }
                for ($one = 0, $count = unpack($two, $exif, $list)[1]; $one < $count; $one++) {
                    $entry = $list + 2 + $one * 12;
                    if ($entry + 10 > strlen($exif)) {
                        return 1;
                    }
                    if (unpack($two, $exif, $entry)[1] === 0x0112) {
                        return (int) unpack($two, $exif, $entry + 8)[1];
                    }
                }

                return 1;
            }
            if ($jpeg[$at + 1] === "\xda" || $long < 2) {
                break;
            }
            $at += 2 + $long;
        }

        return 1;
    }
}
