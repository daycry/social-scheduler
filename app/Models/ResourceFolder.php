<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ResourceFolder extends Model
{
    use BelongsToUser, HasPublicUuid, SoftDeletes;

    protected $fillable = ['user_id', 'brand_id', 'parent_id', 'name'];
}
