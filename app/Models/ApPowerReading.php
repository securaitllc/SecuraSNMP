<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ApPowerReading extends Model
{
    public $timestamps = false;

    protected $fillable = ['mac', 'name', 'power_src', 'power_constrained', 'allocated_mw', 'requested_mw', 'switch_name', 'switch_port', 'read_at'];

    protected $casts = ['power_constrained' => 'boolean', 'read_at' => 'datetime'];
}
