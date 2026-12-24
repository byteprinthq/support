<?php

declare(strict_types=1);

namespace Support\Events;

/** For other extensions to listen to. A request is solved: by the person, by the team, or because nobody wrote any more (how: person, team, quiet). */
final readonly class RequestSolved
{
    public function __construct(
        public string $request,
        public int $person,
        public ?string $server,
        public string $how,
    ) {}
}
