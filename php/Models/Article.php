<?php

declare(strict_types=1);

namespace Support\Models;

use Illuminate\Database\Eloquent\Model;

/** Help the owner wrote once for everybody. */
final class Article extends Model
{
    protected $table = 'support_articles';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }
}
