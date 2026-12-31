<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The moment a site's endpoints were accepted as the starting list. */
class EndpointBaseline extends Model
{
    protected $fillable = ['site_id', 'user_id', 'endpoints', 'baselined_at'];

    protected $casts = ['baselined_at' => 'datetime'];
}
