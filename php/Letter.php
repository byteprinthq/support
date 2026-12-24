<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * A letter in the panel's own look and in the language of the person. The panel's template has a few English words of its own;
 * they are put into the language too. If an owner changed the template and they are not there any more, nothing happens.
 */
final class Letter extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    /**
     * @param  'answer'|'waiting'|'solved'|'quiet'|'new'|'reply'|'late'  $kind
     * @param  array<string, string|int>  $names
     * @param  bool  $titled  whether the subject carries the title of the request
     * @param  string  $said  what somebody wrote, as they wrote it
     */
    public function __construct(public string $kind, public string $language, public array $names, public bool $titled, public string $said, public string $url) {}

    /** @return list<string> */
    public function via(): array
    {
        return ['mail'];
    }

    public function toMail(): MailMessage
    {
        $names = $this->names + ['app' => (string) config('app.name')];
        $say = fn (string $key): string => Words::say("mail.$key", $names, $this->language);
        $button = $say('open');
        $lines = [$say("{$this->kind}.text")];
        $quoted = $lines;
        if ($this->said !== '') {
            // The template escapes plain texts. This one is escaped here, so that the lines of the message stay lines.
            $quoted[] = new HtmlString(nl2br(e($this->said)));
            $lines[] = $this->said;
        }
        $after = [$say('no_reply')];

        $html = view('notifications::email', [
            'level' => 'info', 'greeting' => $say('hello'), 'introLines' => $quoted, 'outroLines' => $after,
            'actionText' => $button, 'actionUrl' => $this->url,
        ])->render();
        $html = str_replace('Regards,', e($say('bye')), $html);
        $html = (string) preg_replace_callback('/If you[’\']re having trouble clicking the ".*?" button,\s+copy and paste the URL below into your web browser:/us', fn (): string => e($say('link')), $html);
        if ($this->language === 'ar') {
            $html = str_replace(['<html>', 'text-align: left'], ['<html dir="rtl" lang="ar">', 'text-align: right'], $html);
        }
        $text = implode("\n\n", [$say('hello'), ...$lines, "$button:\n{$this->url}", ...$after, $say('bye')."\n".$names['app']]);

        return (new MailMessage)->subject($say($this->kind.($this->titled ? '.subject_title' : '.subject')))->view(['html' => new HtmlString($html), 'raw' => $text]);
    }
}
