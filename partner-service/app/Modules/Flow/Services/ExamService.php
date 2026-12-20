<?php

namespace App\Modules\Flow\Services;

use App\Modules\Flow\Runtime\Engine;
use App\Modules\Flow\Support\FlowException;
use App\Modules\Flow\Support\J;
use Illuminate\Support\Facades\DB;

/**
 * 考试 / 培训（简版，P2 Q11）：单选 / 多选 / 判断，按规则随机抽题，及格分，限时，次数限制；培训 = 资料列表 + 最短学习时长 + 确认。
 * 考试节点通过条件：本节点内通过的不同成员数 ≥ min_people（默认 1）；who = super_admin 时只认超管作答。
 * 可考次数用完仍未达标 → 走「未通过」出口。
 */
class ExamService
{
    public function __construct(private readonly Engine $engine) {}

    /**
     * 节点上的考试设置优先于试卷默认值（R3 P2：设计器存的及格分 / 限时 / 次数 / 谁来考原来不生效）。
     * 设计器字段：taker = admin（企业超管）| members（指定人数的成员）；后端旧字段 who = super_admin | any 也认。
     *
     * @return array{who:string, pass_score:int, time_limit_min:int, max_attempts:int, min_people:int}
     */
    public static function settings(array $cfg, ?object $paper): array
    {
        $who = (string) ($cfg['who'] ?? match ($cfg['taker'] ?? null) { 'admin' => 'super_admin', 'members' => 'any', default => 'any' });
        $num = static fn (string $k, int $dft, int $min) => isset($cfg[$k]) && is_numeric($cfg[$k]) ? max($min, (int) $cfg[$k]) : $dft;

        return [
            'who' => $who === 'super_admin' ? 'super_admin' : 'any',
            'pass_score' => $num('pass_score', (int) ($paper->pass_score ?? 60), 0),
            // 0 = 不限时；作答记录必须有截止时间，按 24 小时封顶
            'time_limit_min' => $num('time_limit_minutes', (int) ($paper->time_limit_min ?? 30), 0) ?: 1440,
            'max_attempts' => $num('max_attempts', (int) ($paper->max_attempts ?? 3), 1),
            // 超管本人考时只要 1 人通过
            'min_people' => $who === 'super_admin' ? 1 : $num('min_people', 1, 1),
        ];
    }

    /** 企业端：开始一次考试（返回题目，不含答案） */
    public function start(object $instRow, int $runId, int $userId, string $companyRole): array
    {
        return $this->engine->tx(function () use ($instRow, $runId, $userId, $companyRole) {
            $inst = $this->engine->lock((int) $instRow->id);
            $run = $this->engine->openEnterpriseRun($inst, $runId, null);
            $node = $this->engine->node($inst, $run->node_id);
            if ($run->node_type !== 'exam' || ($node['config']['mode'] ?? 'exam') !== 'exam') {
                throw FlowException::state($run->node_type, ['exam'], '这个节点不是考试');
            }
            $paper = DB::table('pf_exam_papers')->where('code', (string) ($node['config']['paper_code'] ?? ''))->first();
            if ($paper === null) {
                throw FlowException::notFound('试卷不存在');
            }
            $set = self::settings((array) $node['config'], $paper);
            // 自然人申请（company_id=0）由本人参加，不看企业角色
            if ($set['who'] === 'super_admin' && (int) $inst->company_id > 0 && $companyRole !== 'super_admin') {
                throw FlowException::staffForbidden('这场考试需要企业超级管理员本人参加');
            }
            $open = DB::table('pf_exam_attempts')->where('node_run_id', $runId)->where('user_id', $userId)->whereNull('submitted_at')->where('deadline_at', '>', now())->first();
            if ($open !== null) {
                return $this->presentAttempt($open, false);
            }
            $used = DB::table('pf_exam_attempts')->where('instance_id', $inst->id)->where('paper_id', $paper->id)->where('user_id', $userId)->count();
            if ($used >= $set['max_attempts']) {
                throw FlowException::state('NO_ATTEMPTS_LEFT', [], '考试次数已用完');
            }
            $qids = [];
            foreach (J::dec($paper->rules) as $r) {
                $bank = DB::table('pf_exam_banks')->where('code', (string) $r['bank_code'])->first();
                if ($bank === null) {
                    continue;
                }
                $pool = DB::table('pf_exam_questions')->where('bank_id', $bank->id)->pluck('id')->all();
                shuffle($pool);
                $qids = array_merge($qids, array_slice($pool, 0, (int) $r['count']));
            }
            if ($qids === []) {
                throw FlowException::state('EMPTY_PAPER', [], '试卷没有题目');
            }
            $id = (int) DB::table('pf_exam_attempts')->insertGetId([
                'paper_id' => $paper->id, 'instance_id' => $inst->id, 'node_run_id' => $runId, 'company_id' => $inst->company_id, 'user_id' => $userId,
                'question_ids' => J::enc(array_map('intval', $qids)), 'started_at' => now(), 'deadline_at' => now()->addMinutes($set['time_limit_min']),
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->engine->event($inst, 'exam_started', ['type' => 'company', 'id' => $userId], $runId, ['attempt_id' => $id]);

            return $this->presentAttempt(DB::table('pf_exam_attempts')->where('id', $id)->first(), false);
        });
    }

    public function attempt(int $attemptId, int $companyId, int $userId): object
    {
        $a = DB::table('pf_exam_attempts')->where('id', $attemptId)->where('company_id', $companyId)->first();
        if ($a === null || (int) $a->user_id !== $userId) {
            throw FlowException::notFound('作答不存在');
        }

        return $a;
    }

    public function answer(object $a, array $answers): array
    {
        if ($a->submitted_at !== null || strtotime((string) $a->deadline_at) < time()) {
            throw FlowException::state('CLOSED', [], '这次作答已结束');
        }
        DB::table('pf_exam_attempts')->where('id', $a->id)->update(['answers' => J::enc($answers), 'updated_at' => now()]);

        return ['attempt_id' => (int) $a->id, 'saved' => true];
    }

    public function submit(object $a, ?array $answers, string $companyRole): array
    {
        return $this->engine->tx(function () use ($a, $answers, $companyRole) {
            $inst = $this->engine->lock((int) $a->instance_id);
            $a = DB::table('pf_exam_attempts')->where('id', $a->id)->lockForUpdate()->first();
            if ($a->submitted_at !== null) {
                throw FlowException::duplicate('已经交卷');
            }
            // 超时交卷允许 1 分钟网络宽限，按已保存的答案判分
            $late = strtotime((string) $a->deadline_at) + 60 < time();
            $ans = $late || $answers === null ? J::dec($a->answers) : $answers;
            $paper = DB::table('pf_exam_papers')->where('id', $a->paper_id)->first();
            $qs = DB::table('pf_exam_questions')->whereIn('id', J::dec($a->question_ids))->get();
            $score = 0;
            $total = 0;
            foreach ($qs as $q) {
                $total += (int) $q->score;
                $right = array_map('strval', J::dec($q->answer));
                $given = array_map('strval', (array) ($ans[(string) $q->id] ?? $ans[$q->id] ?? []));
                sort($right);
                sort($given);
                if ($given !== [] && $right === $given) {
                    $score += (int) $q->score;
                }
            }
            $run = DB::table('pf_node_runs')->where('id', $a->node_run_id)->first();
            $node = $run !== null ? $this->engine->node($inst, $run->node_id) : null;
            $set = self::settings((array) ($node['config'] ?? []), $paper);
            $passed = $score >= $set['pass_score'];
            DB::table('pf_exam_attempts')->where('id', $a->id)->update(['answers' => J::enc($ans), 'score' => $score, 'passed' => $passed, 'submitted_at' => now(), 'updated_at' => now()]);
            $actor = ['type' => 'company', 'id' => (int) $a->user_id];
            $this->engine->event($inst, 'exam_submitted', $actor, (int) $a->node_run_id, ['attempt_id' => (int) $a->id, 'score' => $score, 'passed' => $passed]);
            $nodeResult = null;
            $usedByMe = DB::table('pf_exam_attempts')->where('instance_id', $inst->id)->where('paper_id', $paper->id)->where('user_id', $a->user_id)->count();
            if ($run !== null && $node !== null && in_array($run->status, ['waiting', 'active'], true) && in_array($inst->status, ['draft', 'running'], true)) {
                $need = $set['min_people'];
                $q = DB::table('pf_exam_attempts')->where('node_run_id', $run->id)->where('passed', true);
                $passedPeople = (int) $q->distinct()->count('user_id');
                $vars = ['exam.'.$node['id'].'.score' => $score, 'exam.'.$node['id'].'.passed' => $passedPeople >= $need];
                if ($passedPeople >= $need) {
                    $this->engine->complete($inst, (int) $run->id, 'pass', ['passed_people' => $passedPeople, 'best_score' => $score], $actor, $vars);
                    $nodeResult = 'pass';
                } elseif (! $passed && $need === 1) {
                    if ($usedByMe >= $set['max_attempts']) {
                        $this->engine->complete($inst, (int) $run->id, 'fail', ['passed_people' => $passedPeople, 'last_score' => $score], $actor, $vars);
                        $nodeResult = 'fail';
                    } else {
                        $this->engine->setVars($inst, $vars);
                    }
                } else {
                    $this->engine->setVars($inst, $vars);
                }
            }

            return ['attempt_id' => (int) $a->id, 'score' => $score, 'total' => $total, 'pass_score' => $set['pass_score'], 'passed' => $passed, 'node_result' => $nodeResult,
                // 页面据此提示「还可以再考 N 次」，不能一律显示「次数已用完」
                'remaining_attempts' => max(0, $set['max_attempts'] - $usedByMe)];
        });
    }

    public function presentAttempt(object $a, bool $withAnswers): array
    {
        $qs = DB::table('pf_exam_questions')->whereIn('id', J::dec($a->question_ids))->get()->keyBy('id');
        $items = [];
        foreach (J::dec($a->question_ids) as $qid) {
            $q = $qs[$qid] ?? null;
            if ($q === null) {
                continue;
            }
            $row = ['id' => (int) $q->id, 'type' => $q->type, 'stem' => $q->stem, 'options' => J::dec($q->options), 'score' => (int) $q->score];
            if ($withAnswers) {
                $row['answer'] = J::dec($q->answer);
            }
            $items[] = $row;
        }

        return ['attempt_id' => (int) $a->id, 'started_at' => $a->started_at, 'deadline_at' => $a->deadline_at, 'submitted_at' => $a->submitted_at,
            'score' => $a->score, 'passed' => $a->passed === null ? null : (bool) $a->passed, 'answers' => (object) J::dec($a->answers), 'questions' => $items];
    }

    // ---------------- 培训 ----------------

    private function trainingRun(object $instRow, int $runId): array
    {
        $inst = $this->engine->lock((int) $instRow->id);
        $run = $this->engine->openEnterpriseRun($inst, $runId, null);
        $node = $this->engine->node($inst, $run->node_id);
        if ($run->node_type !== 'exam' || ($node['config']['mode'] ?? 'exam') !== 'training') {
            throw FlowException::state($run->node_type, ['exam(training)'], '这个节点不是培训');
        }
        $t = DB::table('pf_trainings')->where('code', (string) $node['config']['training_code'])->first();
        if ($t === null) {
            throw FlowException::notFound('培训不存在');
        }

        return [$inst, $run, $node, $t];
    }

    public function progress(object $instRow, int $runId, int $userId, string $itemId, int $seconds): array
    {
        return $this->engine->tx(function () use ($instRow, $runId, $userId, $itemId, $seconds) {
            [$inst, $run, $node, $t] = $this->trainingRun($instRow, $runId);
            $items = array_column(J::dec($t->items), null, 'id');
            if (! isset($items[$itemId])) {
                throw FlowException::invalid(['item_id' => ['资料不存在']]);
            }
            $where = ['training_id' => $t->id, 'company_id' => $inst->company_id, 'user_id' => $userId, 'item_id' => $itemId];
            $row = DB::table('pf_training_progress')->where($where)->first();
            // 单次上报最多计 10 分钟，防刷
            $add = max(0, min(600, $seconds));
            if ($row === null) {
                DB::table('pf_training_progress')->insert($where + ['seconds' => $add, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                DB::table('pf_training_progress')->where('id', $row->id)->update(['seconds' => (int) $row->seconds + $add, 'updated_at' => now()]);
            }

            return $this->trainingState($t, (int) $inst->company_id, $userId);
        });
    }

    public function confirm(object $instRow, int $runId, int $userId, string $itemId): array
    {
        return $this->engine->tx(function () use ($instRow, $runId, $userId, $itemId) {
            [$inst, $run, $node, $t] = $this->trainingRun($instRow, $runId);
            $items = array_column(J::dec($t->items), null, 'id');
            if (! isset($items[$itemId])) {
                throw FlowException::invalid(['item_id' => ['资料不存在']]);
            }
            $where = ['training_id' => $t->id, 'company_id' => $inst->company_id, 'user_id' => $userId, 'item_id' => $itemId];
            $row = DB::table('pf_training_progress')->where($where)->first();
            $min = (int) ($items[$itemId]['min_seconds'] ?? 0);
            if ((int) ($row->seconds ?? 0) < $min) {
                throw FlowException::state('NOT_ENOUGH_TIME', [], "这份资料至少学习 {$min} 秒");
            }
            if ($row === null) {
                DB::table('pf_training_progress')->insert($where + ['seconds' => 0, 'confirmed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
            } else {
                DB::table('pf_training_progress')->where('id', $row->id)->update(['confirmed_at' => now(), 'updated_at' => now()]);
            }
            $state = $this->trainingState($t, (int) $inst->company_id, $userId);
            if ($state['done']) {
                $this->engine->complete($inst, (int) $run->id, 'pass', ['training' => $t->code, 'user_id' => $userId], ['type' => 'company', 'id' => $userId],
                    ['exam.'.$node['id'].'.passed' => true]);
                $state['node_result'] = 'pass';
            }

            return $state;
        });
    }

    public function trainingState(object $t, int $companyId, int $userId): array
    {
        $prog = DB::table('pf_training_progress')->where('training_id', $t->id)->where('company_id', $companyId)->where('user_id', $userId)->get()->keyBy('item_id');
        $items = [];
        $done = true;
        foreach (J::dec($t->items) as $it) {
            $p = $prog[$it['id']] ?? null;
            $ok = $p !== null && $p->confirmed_at !== null;
            $done = $done && $ok;
            $items[] = $it + ['seconds' => (int) ($p->seconds ?? 0), 'confirmed' => $ok];
        }

        return ['training_code' => $t->code, 'name' => $t->name, 'items' => $items, 'done' => $done && $items !== []];
    }
}
