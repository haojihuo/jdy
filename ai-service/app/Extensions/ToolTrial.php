<?php

namespace App\Extensions;

use Illuminate\Database\Eloquent\Model;

/** 一次「试过、人点了都对」的凭据，发布时按指纹核对 */
class ToolTrial extends Model
{
    protected $table = 'ext_tool_trials';

    protected $fillable = ['company_id', 'tool_id', 'run_id', 'fingerprint', 'confirmed_by', 'revoked_at'];

    protected $casts = ['company_id' => 'integer', 'tool_id' => 'integer', 'run_id' => 'integer', 'confirmed_by' => 'integer', 'revoked_at' => 'datetime'];
}
