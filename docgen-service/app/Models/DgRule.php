<?php

namespace App\Models;

use App\Docgen\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * 生成规则。config 的结构见 App\Docgen\Rules\RuleConfig。
 *
 * @property int $id
 * @property int $company_id
 * @property string $name
 * @property string $status
 * @property int $version
 * @property int $source_system_id
 * @property int $source_column_id
 * @property int $source_definition_id
 * @property int $target_system_id
 * @property int $target_column_id
 * @property int $target_definition_id
 * @property string $split_mode
 * @property string|null $source_subform_id
 * @property array $config
 * @property int $created_by
 * @property int $updated_by
 * @property \Illuminate\Support\Carbon|null $auto_since  自动生成从什么时候起算；为空 = 没开
 * @property \Illuminate\Support\Carbon|null $writeback_since  「流程通过 / 被拒绝时」的回写从什么时候起算；为空 = 没有这类回写
 */
class DgRule extends Model
{
    use BelongsToCompany, SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ENABLED = 'enabled';

    public const STATUS_DISABLED = 'disabled';

    public const SPLIT_RECORD = 'record';

    public const SPLIT_ROW = 'row';

    /** 并单：勾选的几条来源单据合成一张目标单据，一条来源占目标子表的一行（config.merge） */
    public const SPLIT_GROUP = 'group';

    protected $table = 'dg_rules';

    protected $guarded = ['id'];

    protected $casts = [
        'config' => 'array',
        'version' => 'integer',
        'source_system_id' => 'integer',
        'source_column_id' => 'integer',
        'source_definition_id' => 'integer',
        'target_system_id' => 'integer',
        'target_column_id' => 'integer',
        'target_definition_id' => 'integer',
        'created_by' => 'integer',
        'updated_by' => 'integer',
        'auto_since' => 'datetime',
        'writeback_since' => 'datetime',
    ];

    protected static function booted(): void
    {
        // 换了人保存：记着的名字作废，下次执行时再记新的（owner_name = 最后保存的人叫什么，人走了以后还说得清是谁）
        static::saving(static function (self $rule): void {
            if ($rule->exists && $rule->isDirty('updated_by')) {
                $rule->owner_name = null;
            }
        });
    }

    /** 任务里存的规则快照：执行只看快照，不回头读规则 */
    public function snapshot(): array
    {
        return [
            'id' => (int) $this->id,
            'version' => (int) $this->version,
            'name' => (string) $this->name,
            'source_system_id' => (int) $this->source_system_id,
            'source_column_id' => (int) $this->source_column_id,
            'source_definition_id' => (int) $this->source_definition_id,
            'target_system_id' => (int) $this->target_system_id,
            'target_column_id' => (int) $this->target_column_id,
            'target_definition_id' => (int) $this->target_definition_id,
            'split_mode' => (string) $this->split_mode,
            'source_subform_id' => $this->source_subform_id,
            'config' => $this->config ?? [],
        ];
    }
}
