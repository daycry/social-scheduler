<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Brand extends Model
{
    use BelongsToUser, HasFactory;
    use HasPublicUuid;

    protected $fillable = ['name', 'description', 'timezone', 'avatar_media_id'];
}
