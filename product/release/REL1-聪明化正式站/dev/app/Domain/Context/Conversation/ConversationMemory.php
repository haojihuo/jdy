<?php

namespace App\Domain\Context\Conversation;

use Illuminate\Database\Eloquent\Model;

/**
 * 一个 AI 对话的记忆（表 ai_conversation_memories，R3）。没有行 = 还没整理过、也没清空过。
 *
 * @property int $id
 * @property int $company_id
 * @property string $kind
 * @property int $ref_id
 * @property ?string $summary
 * @property ?array $facts_json
 * @property int $folded_until
 * @property int $folded_count
 * @property int $cleared_after
 * @property int $compress_count
 * @property float $points_total
 * @property ?string $last_model
 */
class ConversationMemory extends Model
{
    protected $table = 'ai_conversation_memories';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'ref_id' => 'integer',
        'facts_json' => 'array',
        'folded_until' => 'integer',
        'folded_count' => 'integer',
        'cleared_after' => 'integer',
        'compress_count' => 'integer',
        'points_total' => 'float',
        'compressed_at' => 'datetime',
        'cleared_at' => 'datetime',
    ];

    /** @return array{constraints: list<string>, decisions: list<string>} */
    public function facts(): array
    {
        $f = (array) ($this->facts_json ?? []);
        $list = static fn ($v): array => array_values(array_filter(array_map(static fn ($s): string => is_scalar($s) ? trim((string) $s) : '', (array) $v), static fn (string $s): bool => $s !== ''));

        return ['constraints' => $list($f['constraints'] ?? []), 'decisions' => $list($f['decisions'] ?? [])];
    }

    /** 从哪一条之后算「还没整理」：整理过的、清空掉的都不再算 */
    public function base(): int
    {
        return max((int) $this->folded_until, (int) $this->cleared_after);
    }
}
