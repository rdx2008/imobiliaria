<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class LostReason extends Model
{
    use BelongsToTenant;

    protected $fillable = [];
}
