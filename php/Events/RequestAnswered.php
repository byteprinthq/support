<?php

declare(strict_types=1);

namespace Support\Events;

/** For other extensions to listen to. A message was added that the person can read. Notes of the team never come here. */
final readonly class RequestAnswered
{
    public function __construct(
        public string $request,
        public int $person,
        public ?string $server,
        public bool $byTeam,
    ) {}
}
