<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An operator's judgement on one MAC: ours, or not allowed on the network. */
class EndpointVerdict extends Model
{
    public const KNOWN = 'known';

    public const UNAUTHORIZED = 'unauthorized';

    /** scope_site_id of a verdict a person gave to one endpoint: it holds everywhere. */
    public const EVERYWHERE = 0;

    protected $fillable = ['mac', 'scope_site_id', 'verdict', 'label', 'note', 'user_id'];
}
