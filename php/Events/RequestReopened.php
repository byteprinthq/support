<?php

declare(strict_types=1);

namespace Support\Events;

/** For other extensions to listen to. A solved request is open again. */
final readonly class RequestReopened
{
    public function __construct(
        public string $request,
        public int $person,
        public ?string $server,
    ) {}
}
