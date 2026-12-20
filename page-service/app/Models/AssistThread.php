<?php

namespace App\Models;

use App\Page\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 一个页面的助手对话：事件编到第几号（last_seq）、变到第几次（last_rev）、累计用量。
 *
 * @property int $id
 * @property int $company_id
 * @property int $page_id
 * @property int $last_seq
 * @property int $last_rev
 * @property int $calls
 * @property int $input_tokens
 * @property int $output_tokens
 * @property float $points
 */
class AssistThread extends Model
{
    use BelongsToCompany;

    protected $table = 'pg_assist_threads';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'page_id' => 'integer',
        'last_seq' => 'integer',
        'last_rev' => 'integer',
        'calls' => 'integer',
        'input_tokens' => 'integer',
        'output_tokens' => 'integer',
        'points' => 'float',
    ];
}
