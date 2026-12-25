<?php

namespace App\Survey;

use App\Models\Survey;
use App\Models\SurveyVersion;

/**
 * 一份问卷各个发布版的题目。答卷按它提交时那一版翻译；那一版没有留底（这个功能上线前发布的旧版）就用现在的题。
 */
final class VersionBook
{
    /** @var array<int, array<string, mixed>> */
    private array $schemas = [];

    /** @var array<int, array<string, array<string, mixed>>> */
    private array $questions = [];

    /** @param  list<int>|null  $versions  只取用得到的版本；null = 全部 */
    public function __construct(private readonly Survey $survey, ?array $versions = null)
    {
        SurveyVersion::query()->where('survey_id', $survey->id)
            ->when($versions !== null, fn ($q) => $q->whereIn('version', $versions))
            ->get()->each(function (SurveyVersion $v): void {
                $this->schemas[$v->version] = $v->schema;
            });
        if ($survey->published_schema !== null) {
            $this->schemas[$survey->published_version] = $survey->published_schema;
        }
    }

    /** @return array<string, mixed> 现在对外的题目；没发布过就是草稿 */
    public function current(): array
    {
        return $this->survey->published_schema ?? $this->survey->schema;
    }

    public function has(int $version): bool
    {
        return isset($this->schemas[$version]);
    }

    /** @return array<string, mixed> */
    public function schema(int $version): array
    {
        return $this->schemas[$version] ?? $this->current();
    }

    /** 某一版里的题 @return array<string, mixed>|null */
    public function question(int $version, string $qid): ?array
    {
        $this->questions[$version] ??= array_column($this->schema($version)['questions'] ?? [], null, 'id');

        return $this->questions[$version][$qid] ?? null;
    }

    public function passScore(int $version): float
    {
        return (float) ($this->schema($version)['exam']['passScore'] ?? 0);
    }

    /** 发布时留底。旧的已发布版还没有留底的先补上，再写新版（在发布的事务里、拿着问卷行锁调） */
    public static function keep(Survey $s, ?int $userId): void
    {
        if ($s->published_schema === null || $s->published_version < 1) {
            return;
        }
        SurveyVersion::query()->firstOrCreate(
            ['survey_id' => $s->id, 'version' => $s->published_version],
            ['company_id' => $s->company_id, 'schema' => $s->published_schema, 'published_by' => $userId, 'published_at' => $s->published_at],
        );
    }
}
