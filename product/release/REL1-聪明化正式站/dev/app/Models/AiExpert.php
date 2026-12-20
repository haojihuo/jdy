<?php

namespace App\Models;

use App\Domain\Expert\KnowledgePack;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class AiExpert extends Model
{
    use SoftDeletes;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_DISABLED = 'disabled';

    protected $table = 'ai_experts';

    protected $fillable = [
        'company_id',
        'code',
        'name',
        'description',
        'icon',
        'domain',
        'routing_hints_json',
        'persona',
        'status',
        'sort_order',
        'created_by',
    ];

    protected $casts = [
        'company_id' => 'integer',
        'routing_hints_json' => 'array',
        'sort_order' => 'integer',
    ];

    public function knowledge(): HasMany
    {
        return $this->hasMany(AiExpertKnowledge::class, 'expert_id');
    }

    public function packs(): HasMany
    {
        return $this->hasMany(AiExpertPack::class, 'expert_id');
    }

    /** 平台内置专家全租户共享，租户私有专家只有自己看得见 */
    public function isBuiltin(): bool
    {
        return $this->company_id === null;
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function currentPack(): ?AiExpertPack
    {
        return $this->packs()->where('is_current', true)->first()
            ?? $this->packs()->orderByDesc('version')->first();
    }

    public function packOfVersion(?int $version): ?AiExpertPack
    {
        if ($version === null) {
            return $this->currentPack();
        }

        return $this->packs()->where('version', $version)->first() ?? $this->currentPack();
    }

    public function knowledgePack(?int $version = null): KnowledgePack
    {
        return KnowledgePack::fromArray($this->packOfVersion($version)?->pack_json);
    }

    /**
     * 这个企业能用到的专家：平台内置的 + 自己建的。
     *
     * 路由与下拉都走这一个作用域，免得某处漏掉内置专家、某处漏掉私有专家。
     */
    public function scopeVisibleTo(Builder $query, int $companyId): Builder
    {
        return $query->where(function (Builder $q) use ($companyId): void {
            $q->whereNull('company_id')->orWhere('company_id', $companyId);
        });
    }
}
