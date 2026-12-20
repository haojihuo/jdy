<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsResearchReport extends Model
{
    protected $table = 'hs_research_reports';

    protected $guarded = [];

    protected $casts = ['session_id' => 'int', 'version' => 'int', 'data' => 'array', 'selections' => 'array', 'review' => 'array'];
}
