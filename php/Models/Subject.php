<?php

declare(strict_types=1);

namespace Support\Models;

use Illuminate\Database\Eloquent\Model;

final class Subject extends Model
{
    protected $table = 'support_subjects';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['questions' => 'array', 'active' => 'boolean', 'team' => 'array', 'turn' => 'boolean'];
    }
}
