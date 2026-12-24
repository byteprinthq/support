<?php

declare(strict_types=1);

namespace Support\Models;

use Illuminate\Database\Eloquent\Model;

/** A word of the team for sorting requests. The person never sees it. */
final class Tag extends Model
{
    public $timestamps = false;

    protected $table = 'support_tags';

    protected $guarded = [];
}
