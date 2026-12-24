<?php

declare(strict_types=1);

namespace Support\Models;

use Illuminate\Database\Eloquent\Model;

final class Reply extends Model
{
    protected $table = 'support_replies';

    protected $guarded = [];
}
