<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** AI 小工具（见迁移 create_ai_tools_tables） */
class AiTool extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_DISABLED = 'disabled';

    public const VISIBILITY_PRIVATE = 'private';

    public const VISIBILITY_COMPANY = 'company';

    public const VISIBILITY_PLATFORM = 'platform';

    public const SOURCE_BUILTIN = 'builtin';

    public const SOURCE_CUSTOM = 'custom';

    public const SOURCE_MARKET = 'market';

    /** AI 按一句话生成的（第二批） */
    public const SOURCE_AI = 'ai';

    /** 从表单字段反推出来的（第三批） */
    public const SOURCE_FORM = 'form';

    public const CATEGORIES = ['recognize', 'extract', 'classify', 'generate', 'check', 'custom'];

    protected $table = 'ai_tools';

    protected $fillable = [
        'company_id', 'key', 'name', 'description', 'icon', 'category', 'visibility', 'status', 'version',
        'draft', 'source', 'source_key', 'source_tool_id', 'source_version', 'listing', 'created_by', 'updated_by',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'version' => 'integer',
        'draft' => 'array',
        'listing' => 'array',
        'source_tool_id' => 'integer',
        'source_version' => 'integer',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function versions(): HasMany
    {
        return $this->hasMany(AiToolVersion::class, 'tool_id')->orderByDesc('version');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AiToolRun::class, 'tool_id');
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED && $this->version > 0;
    }

    /** 对某成员可见：企业共享的，或自己建的私有工具 */
    public function visibleTo(int $userId): bool
    {
        return $this->visibility !== self::VISIBILITY_PRIVATE || (int) $this->created_by === $userId;
    }
}
