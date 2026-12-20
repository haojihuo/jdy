<?php

namespace App\Modules\Flow\Http;

use App\Modules\Flow\Support\Api;
use App\Modules\Flow\Support\Audit;
use App\Modules\Flow\Support\Ctx;
use App\Modules\Flow\Support\FlowException;
use App\Modules\Flow\Support\J;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * 平台端流程资源：审核岗位（含成员）、题库（含题目）、试卷、培训资料、合同模板（P2 §3.3 / §7.2）。
 * 按编码 upsert；被已发布流程引用的资源不物理删除，只能停用（status=DISABLED）。
 */
class AdminResourceController extends FlowController
{
    /** 资源 → [表, 可写字段（JSON 字段带 *）, 校验] */
    private const RES = [
        'review-posts' => ['pf_review_posts', ['name', 'leader_user_id', 'status'], ['name' => 'required|string|max:100', 'leader_user_id' => 'nullable|integer', 'status' => 'nullable|in:ACTIVE,DISABLED', 'members' => 'nullable|array', 'members.*.user_id' => 'required|integer', 'members.*.user_name' => 'nullable|string|max:64']],
        'exam-banks' => ['pf_exam_banks', ['name'], ['name' => 'required|string|max:100', 'questions' => 'nullable|array', 'questions.*.type' => 'required|in:single,multi,judge', 'questions.*.stem' => 'required|string|max:2000', 'questions.*.options' => 'nullable|array', 'questions.*.answer' => 'required|array', 'questions.*.score' => 'nullable|integer|min:1|max:100']],
        'exam-papers' => ['pf_exam_papers', ['name', '*rules', 'pass_score', 'time_limit_min', 'max_attempts', 'status'], ['name' => 'required|string|max:100', 'rules' => 'required|array|min:1', 'rules.*.bank_code' => 'required|string', 'rules.*.count' => 'required|integer|min:1', 'pass_score' => 'required|integer|min:1', 'time_limit_min' => 'nullable|integer|min:1|max:600', 'max_attempts' => 'nullable|integer|min:1|max:20', 'status' => 'nullable|in:ACTIVE,DISABLED']],
        'trainings' => ['pf_trainings', ['name', '*items', 'status'], ['name' => 'required|string|max:100', 'items' => 'required|array|min:1', 'items.*.id' => 'required|string|max:64', 'items.*.title' => 'required|string|max:200', 'items.*.url' => 'nullable|string|max:500', 'items.*.min_seconds' => 'nullable|integer|min:0', 'status' => 'nullable|in:ACTIVE,DISABLED']],
        'contract-templates' => ['pf_contract_templates', ['name', 'file_id', 'status'], ['name' => 'required|string|max:100', 'file_id' => 'nullable|string|max:64', 'status' => 'nullable|in:ACTIVE,DISABLED']],
    ];

    private function res(string $res): array
    {
        return self::RES[$res] ?? throw FlowException::notFound('资源类型不存在');
    }

    public function index(string $res): JsonResponse
    {
        [$table] = $this->res($res);
        $rows = DB::table($table)->orderBy('code')->get()->map(fn ($r) => $this->present($res, $r))->all();

        return Api::ok($rows);
    }

    public function show(string $res, string $code): JsonResponse
    {
        [$table] = $this->res($res);
        $row = DB::table($table)->where('code', $code)->first() ?? throw FlowException::notFound();

        return Api::ok($this->present($res, $row, true));
    }

    /** PUT {res}/{code}：新建或更新 */
    public function save(Request $r, string $res, string $code): JsonResponse
    {
        [$table, $cols, $rules] = $this->res($res);
        if (! preg_match('/^[A-Z][A-Z0-9_]{1,47}$/', $code)) {
            throw FlowException::invalid(['code' => ['编码只能是大写字母、数字、下划线，字母开头']]);
        }
        $in = $r->validate($rules);
        $row = ['updated_at' => now()];
        foreach ($cols as $c) {
            $json = str_starts_with($c, '*');
            $c = ltrim($c, '*');
            if (array_key_exists($c, $in)) {
                $row[$c] = $json ? J::enc($in[$c]) : $in[$c];
            }
        }
        $before = DB::table($table)->where('code', $code)->first();
        DB::transaction(function () use ($table, $code, $row, $before, $res, $in): void {
            if ($before === null) {
                DB::table($table)->insert($row + ['code' => $code, 'created_at' => now()]);
            } else {
                if ($table === 'pf_contract_templates' && array_key_exists('file_id', $row) && $row['file_id'] !== $before->file_id) {
                    $row['version'] = (int) $before->version + 1; // 换文件即新版本，已签的按旧版本留档
                }
                DB::table($table)->where('code', $code)->update($row);
            }
            $id = (int) DB::table($table)->where('code', $code)->value('id');
            if ($res === 'review-posts' && array_key_exists('members', $in)) {
                DB::table('pf_review_post_members')->where('post_id', $id)->delete();
                foreach ((array) $in['members'] as $m) {
                    DB::table('pf_review_post_members')->insertOrIgnore(['post_id' => $id, 'user_id' => (int) $m['user_id'], 'user_name' => $m['user_name'] ?? null, 'created_at' => now(), 'updated_at' => now()]);
                }
            }
            if ($res === 'exam-banks' && array_key_exists('questions', $in)) {
                // 整体替换题目；进行中的作答已在开始时把题目快照进作答记录，不受影响
                DB::table('pf_exam_questions')->where('bank_id', $id)->delete();
                foreach ((array) $in['questions'] as $q) {
                    DB::table('pf_exam_questions')->insert(['bank_id' => $id, 'type' => $q['type'], 'stem' => $q['stem'], 'options' => J::enc($q['options'] ?? []),
                        'answer' => J::enc($q['answer']), 'score' => (int) ($q['score'] ?? 1), 'created_at' => now(), 'updated_at' => now()]);
                }
            }
        });
        $after = DB::table($table)->where('code', $code)->first();
        Audit::log(Ctx::userId($r), 'resource.save', $res, $code, $before, $after, Ctx::ip($r));

        return Api::ok($this->present($res, $after, true));
    }

    private function present(string $res, object $row, bool $full = false): array
    {
        $out = (array) $row;
        foreach (['rules', 'items'] as $k) {
            if (isset($out[$k]) && is_string($out[$k])) {
                $out[$k] = J::dec($out[$k]);
            }
        }
        if ($res === 'review-posts') {
            $out['members'] = DB::table('pf_review_post_members')->where('post_id', $row->id)->get(['user_id', 'user_name'])->map(fn ($m) => (array) $m)->all();
        }
        if ($res === 'exam-banks') {
            $q = DB::table('pf_exam_questions')->where('bank_id', $row->id);
            $out['question_count'] = (clone $q)->count();
            if ($full) {
                $out['questions'] = $q->orderBy('id')->get()->map(fn ($x) => ['id' => (int) $x->id, 'type' => $x->type, 'stem' => $x->stem,
                    'options' => J::dec($x->options), 'answer' => J::dec($x->answer), 'score' => (int) $x->score])->all();
            }
        }

        return $out;
    }
}
