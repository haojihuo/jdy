<?php

namespace App\Models;

use App\Docgen\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * 任务里要生成的每一张单据。
 *
 * @property int $id
 * @property int $company_id
 * @property int $job_id
 * @property int $seq
 * @property string $link_key
 * @property int $attempt
 * @property int $actor_user_id
 * @property string $source_record_id
 * @property int|null $source_row_no
 * @property string|null $source_row_hash
 * @property int $source_row_occ
 * @property array $payload
 * @property string $status
 * @property int $tries
 * @property string|null $target_record_id
 * @property array|null $approval
 * @property string|null $error
 */
class DgJobItem extends Model
{
    use BelongsToCompany;

    public const STATUS_PENDING = 'pending';

    public const STATUS_RUNNING = 'running';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    /** 上一次建单中途断了，建没建成不知道：不自动重试，等人确认 */
    /** 任务排好以后规则被停用、删除：没做的几张记这句话。自动生成的据此记成「已跳过」，不当成出错 */
    public const RULE_OFF = '规则已停用或删除，没有生成';

    public const STATUS_UNCERTAIN = 'uncertain';

    protected $table = 'dg_job_items';

    protected $guarded = ['id'];

    protected $casts = [
        'payload' => 'array',
        'approval' => 'array',
        'job_id' => 'integer',
        'seq' => 'integer',
        'attempt' => 'integer',
        'actor_user_id' => 'integer',
        'source_row_no' => 'integer',
        'source_row_occ' => 'integer',
        'tries' => 'integer',
    ];

    /** 交给表单服务内部建单入口的防重复键：同一张单据、同一轮尝试永远是同一个键 */
    public function idemKey(): string
    {
        return 'dg:'.$this->link_key.':a'.max(1, (int) $this->attempt);
    }
}
