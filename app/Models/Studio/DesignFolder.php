<?php

namespace App\Models\Studio;

use App\Models\Concerns\BelongsToUser;
use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;

class DesignFolder extends Model
{
    use BelongsToUser;
    use HasPublicUuid;

    protected $table = 'studio_design_folders';

    protected $guarded = ['id'];
}
