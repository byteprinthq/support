<?php

declare(strict_types=1);

namespace Support\Models;

use Illuminate\Database\Eloquent\Model;

/** How far somebody has read. */
final class Seen extends Model
{
    public $timestamps = false;

    protected $table = 'support_seen';

    protected $guarded = [];
}
