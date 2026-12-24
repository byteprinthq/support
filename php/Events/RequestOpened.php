<?php

declare(strict_types=1);

namespace Support\Events;

/** For other extensions to listen to. Somebody asked for help. */
final readonly class RequestOpened
{
    public function __construct(
        public string $request,
        public int $person,
        public ?string $server,
    ) {}
}
