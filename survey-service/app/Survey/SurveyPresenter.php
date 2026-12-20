<?php

namespace App\Survey;

use App\Models\Survey;
use App\Models\SurveyResponse;

final class SurveyPresenter
{
    /** 列表项（不带 schema 全文） @return array<string, mixed> */
    public static function brief(Survey $s, bool $canManage): array
    {
        $schema = $s->schema;
        $qn = count(array_filter($schema['questions'] ?? [], fn ($q) => QuestionType::isAnswerable($q['type'] ?? '')));
        $state = $s->openState();

        return [
            'id' => $s->id,
            'code' => $s->code,
            'title' => $s->title,
            'description' => (string) ($schema['description'] ?? ''),
            'status' => $s->status,
            'open' => $state['open'],
            'open_reason' => $state['reason'],
            'theme_color' => (string) ($schema['theme']['color'] ?? '#4f6bff'),
            'cover' => $schema['cover'] ?? null,
            'question_count' => $qn,
            'response_count' => $s->response_count,
            'published_version' => $s->published_version,
            'has_unpublished_changes' => $s->published_schema !== null && $s->published_schema !== $s->schema,
            'access' => $s->settings['access'] ?? 'public',
            'is_exam' => ExamScorer::enabled($schema),
            'owner_id' => $s->owner_id,
            'owner_name' => $s->owner_name,
            'can_manage' => $canManage,
            'share_url' => $s->shareUrl(),
            'published_at' => $s->published_at?->toDateTimeString(),
            'last_response_at' => $s->last_response_at?->toDateTimeString(),
            'created_at' => $s->created_at?->toDateTimeString(),
            'updated_at' => $s->updated_at?->toDateTimeString(),
        ];
    }

    /** 详情（编辑器用：草稿 schema + settings） @return array<string, mixed> */
    public static function full(Survey $s, bool $canManage): array
    {
        return self::brief($s, $canManage) + [
            'schema' => $s->schema,
            'settings' => $s->settings,
            'published_schema' => $s->published_schema,
        ];
    }

    /**
     * 填写端拿到的问卷（发布版）。
     *
     * @return array<string, mixed>
     */
    public static function forFill(Survey $s, bool $includeQuestions = true): array
    {
        $schema = $s->published_schema ?? $s->schema;
        $out = [
            'code' => $s->code,
            'title' => (string) ($schema['title'] ?? $s->title),
            'description' => (string) ($schema['description'] ?? ''),
            'cover' => $schema['cover'] ?? null,
            'theme' => $schema['theme'] ?? [],
            'ending' => $schema['ending'] ?? [],
            'version' => $s->published_version,
            'requires_login' => $s->requiresLogin(),
            'question_count' => count(array_filter($schema['questions'] ?? [], fn ($q) => QuestionType::isAnswerable($q['type'] ?? ''))),
            'exam' => ExamScorer::enabled($schema) ? [
                'enabled' => true,
                'timeLimit' => (int) ($schema['exam']['timeLimit'] ?? 0),
                'passScore' => (float) ($schema['exam']['passScore'] ?? 0),
                'reveal' => (string) ($schema['exam']['reveal'] ?? 'score'),
                'totalScore' => ExamScorer::totalScore($schema),
            ] : null,
        ];
        if ($includeQuestions) {
            $exam = ExamScorer::enabled($schema);
            // 标准答案 / 解析绝不下发到填写端，只保留分值用于展示「本题 x 分」
            $out['questions'] = array_map(function ($q) use ($exam) {
                if (! array_key_exists('exam', $q)) {
                    return $q;
                }
                $score = $exam && ($q['exam']['answer'] ?? null) !== null ? (float) ($q['exam']['score'] ?? 0) : 0;
                unset($q['exam']);
                if ($score > 0) {
                    $q['exam'] = ['score' => $score];
                }

                return $q;
            }, $schema['questions'] ?? []);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function response(SurveyResponse $r, ?array $schema = null): array
    {
        $out = [
            'id' => $r->id,
            'survey_id' => $r->survey_id,
            'version' => $r->version,
            'answers' => $r->answers,
            'others' => $r->others ?? [],
            'user_id' => $r->user_id,
            'user_name' => $r->user_name,
            'device_id' => $r->device_id,
            'ip' => $r->ip,
            'ua' => $r->ua,
            'duration_sec' => $r->duration_sec,
            'score' => $r->score,
            'exam_result' => $r->exam_result,
            'timed_out' => (bool) $r->timed_out,
            'started_at' => $r->started_at?->toDateTimeString(),
            'submitted_at' => $r->submitted_at->toDateTimeString(),
        ];
        if ($schema !== null) {
            $texts = [];
            foreach ($schema['questions'] ?? [] as $q) {
                if (! QuestionType::isAnswerable($q['type'])) {
                    continue;
                }
                $texts[$q['id']] = AnswerFormatter::toText($q, $r->answers[$q['id']] ?? null, $r->others[$q['id']] ?? []);
            }
            $out['texts'] = $texts;
        }

        return $out;
    }
}
