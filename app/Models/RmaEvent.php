<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RmaEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['rma_id', 'user_id', 'user_name', 'kind', 'status', 'note', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];
}
