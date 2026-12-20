<?php

namespace App\CustomerStats;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * W3 客户统计（product/22 §1 W3、admin-plan/A2 §3.5 survey 行）新增文件。只读。
 *
 *  GET /api/v1/internal/survey/customer-stats?company_ids=1,2     批量指标（≤200，外壳见 C0 §1.1）
 *  GET /api/v1/internal/survey/customer-stats/{cid}/inventory     问卷清单（元数据）
 *
 * 口令 X-Internal-Service-Token = INTERNAL_SERVICE_TOKEN，强制验。
 * 答卷 = 个人数据：只给条数与时间，不读 answers / others / search_text / ip / ua / user_name；
 * 问卷不给 schema / settings（题目即正文）、短链码 code（拿到就能填写 / 访问公开问卷）、owner_name（姓名）。
 */
class CustomerStatsController
{
    private const SERVICE = 'survey';

    public function __construct(private readonly StatsDb $db) {}

    public function stats(Request $request): JsonResponse
    {
        $ids = StatsApi::companyIds($request);
        if ($ids instanceof JsonResponse) {
            return $ids;
        }

        return StatsApi::guard(self::SERVICE, fn () => StatsApi::batch(self::SERVICE, $this->entries($ids)));
    }

    /**
     * @param  list<int>  $ids
     * @return array<int, array<string, mixed>>
     */
    private function entries(array $ids): array
    {
        $since30 = Carbon::now()->subDays(30);
        $live = fn ($q) => $q->whereNull('deleted_at');

        $byStatus = $this->db->countByKey('surveys', 'status', $ids, $live);
        $responses = $this->db->countBy('survey_responses', $ids);
        $responses30 = $this->db->countBy('survey_responses', $ids, fn ($q) => $q->where('submitted_at', '>=', $since30));
        $lastResponse = $this->db->maxTimeBy('survey_responses', 'submitted_at', $ids);
        $templates = $this->db->countBy('survey_templates', $ids);
        $files = $this->db->countBy('survey_files', $ids);
        $fileBytes = $this->db->sumBy('survey_files', 'size', $ids);

        $out = [];
        foreach ($ids as $cid) {
            $out[$cid] = [
                'company_id' => $cid,
                'surveys' => array_sum($byStatus[$cid]),
                'surveys_published' => (int) ($byStatus[$cid]['published'] ?? 0),
                'surveys_by_status' => (object) $byStatus[$cid],
                'responses' => $responses[$cid],
                'responses_30d' => $responses30[$cid],
                'last_response_at' => $lastResponse[$cid],
                'templates' => $templates[$cid],
                'files' => $files[$cid],
                'files_mb' => StatsApi::mb($fileBytes[$cid]),
            ];
        }

        return $out;
    }

    public function inventory(int $cid): JsonResponse
    {
        return StatsApi::guard(self::SERVICE, fn () => $this->buildInventory($cid));
    }

    private function buildInventory(int $cid): JsonResponse
    {
        $surveys = [];
        $truncated = false;
        if ($this->db->has('surveys')) {
            [$rows, $truncated] = StatsDb::limited(DB::table('surveys')->where('company_id', $cid)->whereNull('deleted_at')
                ->select(['id', 'title', 'status', 'published_version', 'owner_id', 'response_count', 'published_at', 'last_response_at', 'created_at', 'updated_at'])
                ->orderBy('id'), StatsDb::inventoryLimit());
            $sids = array_map(fn ($r) => (int) $r->id, $rows);
            $r30 = [];
            $files = [];
            if ($sids !== []) {
                if ($this->db->has('survey_responses')) {
                    $r30 = DB::table('survey_responses')->where('company_id', $cid)->whereIn('survey_id', $sids)
                        ->where('submitted_at', '>=', Carbon::now()->subDays(30))
                        ->groupBy('survey_id')->selectRaw('survey_id, COUNT(*) AS c')->pluck('c', 'survey_id')->all();
                }
                if ($this->db->has('survey_files')) {
                    $files = DB::table('survey_files')->where('company_id', $cid)->whereIn('survey_id', $sids)
                        ->groupBy('survey_id')->selectRaw('survey_id, COUNT(*) AS c, COALESCE(SUM(size),0) AS b')->get()
                        ->keyBy(fn ($r) => (int) $r->survey_id)->all();
                }
            }
            foreach ($rows as $r) {
                $f = $files[(int) $r->id] ?? null;
                $surveys[] = [
                    'id' => (int) $r->id, 'title' => $r->title, 'status' => $r->status,
                    'published_version' => (int) $r->published_version, 'owner_id' => (int) $r->owner_id,
                    'responses' => (int) $r->response_count, 'responses_30d' => (int) ($r30[(int) $r->id] ?? 0),
                    'files' => $f ? (int) $f->c : 0, 'files_mb' => StatsApi::mb($f ? (int) $f->b : 0),
                    'published_at' => StatsApi::iso($r->published_at), 'last_response_at' => StatsApi::iso($r->last_response_at),
                    'created_at' => StatsApi::iso($r->created_at), 'updated_at' => StatsApi::iso($r->updated_at),
                ];
            }
        }

        $templates = [];
        $tTruncated = false;
        if ($this->db->has('survey_templates')) {
            [$rows, $tTruncated] = StatsDb::limited(DB::table('survey_templates')->where('company_id', $cid)
                ->select(['id', 'name', 'category', 'question_count', 'use_count', 'creator_id', 'created_at', 'updated_at'])->orderBy('id'), StatsDb::inventoryLimit());
            foreach ($rows as $r) {
                $templates[] = [
                    'id' => (int) $r->id, 'name' => $r->name, 'category' => $r->category, 'question_count' => (int) $r->question_count,
                    'use_count' => (int) $r->use_count, 'creator_id' => (int) $r->creator_id,
                    'created_at' => StatsApi::iso($r->created_at), 'updated_at' => StatsApi::iso($r->updated_at),
                ];
            }
        }

        return StatsApi::ok(self::SERVICE, [
            'company_id' => $cid,
            'summary' => (object) $this->entries([$cid])[$cid],
            'truncated' => $truncated || $tTruncated,
            'surveys' => $surveys, 'surveys_truncated' => $truncated,
            'templates' => $templates, 'templates_truncated' => $tTruncated,
        ]);
    }
}
