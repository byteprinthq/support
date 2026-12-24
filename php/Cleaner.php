<?php

declare(strict_types=1);

namespace Support;

use Pterodactyl\Models\Server;
use Throwable;

/** Takes private things out of a text before others see it. The same thing gets the same number, so the text can still be followed. */
final class Cleaner
{
    /** @var array<string, array<string, int>> what was found, by kind */
    private array $seen = [];

    /** @var array<string, int> how often something was taken out, by kind */
    public array $counts = [];

    /**
     * @param  list<string>  $secrets  values that are secret on this server
     * @param  list<string>  $words  what the person wants out as well
     */
    public function __construct(private readonly array $secrets = [], private readonly array $words = []) {}

    /**
     * Passwords the panel knows for this server: in its variables and its databases.
     *
     * @return list<string>
     */
    public static function secrets(Server $server): array
    {
        $values = [];
        foreach ($server->variables()->get() as $variable) {
            if (preg_match('~pass|pwd|secret|token|key|auth|login|gslt|webhook~i', $variable->env_variable.' '.$variable->name)) {
                $values[] = (string) ($variable->server_value ?? '');
            }
        }
        foreach ($server->databases as $database) {
            try {
                $values[] = (string) decrypt($database->password);
            } catch (Throwable) {
                $values[] = (string) $database->password;
            }
        }

        // Short or everyday values would tear holes into the text.
        return array_values(array_unique(array_filter(array_map(trim(...), $values), fn (string $value): bool => strlen($value) >= 6 && ! preg_match('~^(?:true|false|default|changeme|password|\d{1,7})$~i', $value))));
    }

    public function clean(string $text): string
    {
        $text = $this->swap('~-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(?:-----END [A-Z ]*PRIVATE KEY-----|\z)~s', 'token', $text);
        foreach (['token' => $this->secrets, 'word' => $this->words] as $kind => $values) {
            usort($values, fn (string $a, string $b): int => strlen($b) <=> strlen($a));
            foreach ($values as $value) {
                $text = $this->swap('~'.preg_quote($value, '~').'~'.($kind === 'word' ? 'iu' : ''), $kind, $text);
            }
        }

        // Name and password inside an address: https://name:password@host
        $text = $this->swap('~(?<=://)[^\s/@:\[\]]*:[^\s/@\[\]]+(?=@)~', 'password', $text);
        // Shapes of keys everybody knows.
        $text = $this->swap('~(?<=/api/webhooks/)\d+/[\w-]+~', 'token', $text);
        $text = $this->swap('~\beyJ[\w-]{6,}\.[\w-]{6,}(?:\.[\w-]*)?~', 'token', $text);
        $text = $this->swap('~\b(?:gh[pousr]_\w{20,}|github_pat_\w{20,}|glpat-[\w-]{16,}|xox[abeprs]-[\w-]{10,}|sk[-_](?:live|test|proj|ant)?[\w-]{20,}|AKIA[0-9A-Z]{16}|AIza[\w-]{30,}|cfxk_\w{10,}|ptl[acr]_\w{20,}|mfa\.[\w-]{60,}|[MNO][\w-]{22,28}\.[\w-]{6}\.[\w-]{27,})~', 'token', $text);
        // The session of a Minecraft player.
        $text = $this->swap('~(?<=token:)[\w-]{8,}(?::[\w-]{8,})?~', 'session', $text);
        // After a word that announces a secret.
        $text = $this->swap('~\b(?:Bearer|Basic)\s+\K[\w.+/=-]{8,}~i', 'token', $text);
        $text = $this->swap('~(?:session[ _-]?(?:id|key|token)?|sessid|PHPSESSID|sid)["\']?\s*(?:[:=]|\bis\b)\s*["\']?\K(?!\[|token:)[\w.:%+/=-]{6,}~i', 'session', $text);
        $text = $this->swap('~(?:pass(?:word|wd|phrase|wort)?|pwd|rcon[._ -]?pass(?:word)?|mot[ _-]de[ _-]passe|contrase(?:ñ|n)a|пароль)["\']?(?:\s*(?:[:=]|\bis\b)\s*["\']?|\s+")\K(?!\[)[^\s"\',;&)]{1,200}~iu', 'password', $text);
        $text = $this->swap('~(?:(?:access|auth|api|app|bot|client|license|private|refresh|secret|security|steam|web)[ _.-]?(?:token|key|secret|id_token)|token|secret|apikey|licen[cs]eKey|gslt|authorization)["\']?(?:\s*[:=]\s*["\']?|\s+")\K(?!\[|null\b|none\b|true\b|false\b|Bearer\b|Basic\b)[^\s"\',;&)]{4,300}~i', 'token', $text);
        $text = $this->swap('~(?:sv_setsteamaccount|sv_licenseKey|steam_webApiKey|rcon_password|rcon\.password|sv_password|--(?:accessToken|token|password))["\']?\s+["\']?\K(?!\[)[^\s"\']{3,}~i', 'token', $text);

        $text = $this->swap('~(?<![\w.+-])[\w.+-]{1,64}@(?:[\w-]+\.)+[A-Za-z]{2,24}\b~u', 'email', $text);
        $text = $this->swap('~(?<![\w.])(?!127\.|0\.0\.0\.0|255\.255\.255\.)(?:(?:25[0-5]|2[0-4]\d|1?\d?\d)\.){3}(?:25[0-5]|2[0-4]\d|1?\d?\d)(?![\w]|\.\d|[\w.-]*\.jar)~', 'address', $text);
        $text = preg_replace_callback('~(?<![\w:.])(?=[0-9a-fA-F:]{0,40}\d)(?:[0-9a-fA-F]{0,4}:){2,7}[0-9a-fA-F]{0,4}(?![\w:])~', function (array $found): string {
            return $found[0] !== '::1' && filter_var($found[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? $this->mark('address', $found[0]) : $found[0];
        }, $text) ?? throw new Refused('not_cleaned');
        // Folders of people. The one of the server itself says nothing about anybody.
        $text = $this->swap('~(?<=/home/)(?!container\b)[^/\s:"\']+|(?<=/Users/)(?!Shared\b)[^/\s:"\']+|(?<=:[\\\\/]Users[\\\\/])(?!Public\b)[^\\\\/\r\n:"\']+|(?<=:\\\\\\\\Users\\\\\\\\)(?!Public\b)[^\\\\/\r\n:"\']+~', 'home', $text);

        return $text;
    }

    private function swap(string $pattern, string $kind, string $text): string
    {
        // A pattern that gives up must not let the text pass as if it were clean.
        return preg_replace_callback($pattern, fn (array $found): string => $this->mark($kind, $found[0]), $text) ?? throw new Refused('not_cleaned');
    }

    private function mark(string $kind, string $value): string
    {
        $this->counts[$kind] = ($this->counts[$kind] ?? 0) + 1;
        $value = $kind === 'word' ? mb_strtolower($value) : $value;
        $number = $this->seen[$kind][$value] ??= count($this->seen[$kind] ?? []) + 1;

        return "[$kind $number]";
    }
}
