<?php

namespace App\Domain\Research;

use Illuminate\Database\Eloquent\Model;

/**
 * 联网调研笔记（表 ai_research_notes，契约 17 · A4）。
 *
 * @property int $id
 * @property int $company_id
 * @property int $session_id
 * @property ?int $user_id
 * @property string $origin
 * @property string $query
 * @property string $status
 * @property ?string $summary
 * @property ?array $findings_json
 * @property ?array $sources_json
 * @property float $points
 * @property ?string $endpoint
 * @property ?string $error
 */
class AiResearchNote extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    protected $table = 'ai_research_notes';

    protected $guarded = ['id'];

    protected $casts = [
        'company_id' => 'integer',
        'session_id' => 'integer',
        'user_id' => 'integer',
        'findings_json' => 'array',
        'sources_json' => 'array',
        'points' => 'float',
    ];

    public function toCard(): array
    {
        return [
            'id' => $this->id,
            'session_id' => $this->session_id,
            'origin' => $this->origin,
            'query' => $this->query,
            'status' => $this->status,
            'summary' => (string) ($this->summary ?? ''),
            'findings' => array_values((array) ($this->findings_json ?? [])),
            'sources' => array_values(array_map(static fn ($s): array => [
                'title' => (string) ($s['title'] ?? ''),
                'url' => (string) ($s['url'] ?? ''),
                'site_name' => $s['site_name'] ?? null,
                'date' => $s['date'] ?? null,
            ], (array) ($this->sources_json ?? []))),
            'error' => $this->error,
            'points' => (float) $this->points,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
