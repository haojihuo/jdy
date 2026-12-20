<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HsResearchCard extends Model
{
    protected $table = 'hs_research_cards';

    protected $guarded = [];

    protected $casts = ['session_id' => 'int', 'questions' => 'array', 'findings' => 'array', 'read_hashes' => 'array', 'searches' => 'int', 'reads' => 'int', 'rounds' => 'int'];
}
