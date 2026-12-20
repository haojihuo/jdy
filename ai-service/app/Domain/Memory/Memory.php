<?php

namespace App\Domain\Memory;

use Illuminate\Database\Eloquent\Model;

/**
 * 用户要 AI 记住的一条偏好（契约 30 · 2.6）。
 *
 * @property int $id
 * @property int $company_id
 * @property string $scope
 * @property int|null $session_id
 * @property string $content
 * @property bool $enabled
 * @property string $source
 */
class Memory extends Model
{
    public const SCOPE_COMPANY = 'company';

    public const SCOPE_SESSION = 'session';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_CHAT = 'chat';

    protected $table = 'ai_memories';

    protected $fillable = ['company_id', 'scope', 'session_id', 'content', 'enabled', 'source', 'created_by', 'updated_by'];

    protected $casts = [
        'company_id' => 'integer',
        'session_id' => 'integer',
        'enabled' => 'boolean',
        'created_by' => 'integer',
        'updated_by' => 'integer',
    ];

    public function isCompany(): bool
    {
        return $this->scope === self::SCOPE_COMPANY;
    }

    /** @return array<string, mixed> */
    public function toView(): array
    {
        return [
            'id' => (int) $this->id,
            'scope' => (string) $this->scope,
            'session_id' => $this->session_id,
            'content' => (string) $this->content,
            'enabled' => (bool) $this->enabled,
            'source' => (string) $this->source,
            'created_by' => $this->created_by,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
