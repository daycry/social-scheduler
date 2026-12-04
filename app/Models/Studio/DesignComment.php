<?php

namespace App\Models\Studio;

use App\Models\Concerns\HasPublicUuid;
use Illuminate\Database\Eloquent\Model;

class DesignComment extends Model
{
    use HasPublicUuid;

    protected $table = 'studio_design_comments';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['resolved_at' => 'datetime', 'revision' => 'integer'];
    }
}
