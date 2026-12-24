<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/** Expected, so not for the log of the panel. The page has a sentence for every reason (`why.<reason>`) in the language of the reader. */
final class Refused extends RuntimeException implements ShouldntReport
{
    /** @param array<string, string|int> $names */
    public function __construct(public readonly string $reason, private readonly int $status = 422, public readonly array $names = [], private readonly ?string $field = null)
    {
        parent::__construct($reason);
    }

    public function render(): JsonResponse
    {
        return new JsonResponse(['reason' => $this->reason, 'names' => (object) $this->names, 'field' => $this->field, 'message' => Words::say("ui.why.{$this->reason}", $this->names)], $this->status);
    }
}
