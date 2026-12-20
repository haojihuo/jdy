<?php

namespace App\Domain\Rules;

use Illuminate\Database\Eloquent\Model;

/**
 * 一条生成规则（契约 17 · A7）。company_id 为 null 是平台规则，否则是企业规则。
 *
 * @property int $id
 * @property int|null $company_id
 * @property string|null $template_code  从哪个模板加的（RuleTemplates 的 code）
 * @property string $type
 * @property string $title
 * @property string|null $content
 * @property array|null $params
 * @property array|null $stages
 * @property bool $mandatory
 * @property bool $enabled
 * @property int $sort
 */
class GenerationRule extends Model
{
    protected $table = 'ai_gen_rules';

    protected $fillable = [
        'company_id', 'template_code', 'type', 'title', 'content', 'params', 'stages',
        'mandatory', 'enabled', 'sort', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'params' => 'array',
        'stages' => 'array',
        'mandatory' => 'boolean',
        'enabled' => 'boolean',
        'sort' => 'integer',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function isPlatform(): bool
    {
        return $this->company_id === null;
    }

    /** 统一给提示词、机检、接口用的数组形状 */
    public function toRule(): array
    {
        return [
            'id' => (int) $this->id,
            'scope' => $this->isPlatform() ? 'platform' : 'company',
            'type' => (string) $this->type,
            'title' => (string) $this->title,
            'content' => (string) ($this->content ?? ''),
            'params' => is_array($this->params) ? $this->params : [],
            'stages' => is_array($this->stages) ? array_values($this->stages) : [],
            'mandatory' => $this->isPlatform() && (bool) $this->mandatory,
            'enabled' => (bool) $this->enabled,
            'sort' => (int) $this->sort,
        ];
    }
}
