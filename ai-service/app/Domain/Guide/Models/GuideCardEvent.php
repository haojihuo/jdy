<?php

namespace App\Domain\Guide\Models;

use Illuminate\Database\Eloquent\Model;

class GuideCardEvent extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'ai_guide_card_events';

    protected $guarded = ['id'];

    protected $casts = ['detail' => 'array'];
}
