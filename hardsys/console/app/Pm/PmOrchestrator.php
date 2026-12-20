<?php

namespace App\Pm;

use App\Jobs\RunPmJob;
use App\Models\HsPlan;
use App\Models\HsPmSession;
use App\Models\HsQuestion;
use App\Models\HsResearchCard;
use App\Models\HsResearchReport;
use App\Models\HsSystem;
use App\Platform\PlatformProbe;
use App\Pm\Agent\PmAgent;
use App\Pm\Plan\PlanWriter;
use App\Pm\Requirements\ChecklistLibrary;
use App\Pm\Requirements\RequirementsStore;
use App\Pm\Research\QueryScrubber;
use App\Pm\Research\ReportWriter;
use App\Pm\Research\ResearchEngine;
use App\Pm\Research\TermExtractor;
use Throwable;

/**
 * AI 产品经理的入口与状态机：start → (研究 → 报告 → 检查表扩充) → agent 循环 ⇄ 用户回答 → ≥95% → 计划书 → 批准。
 * 所有耗时工作在 RunPmJob（队列 hardsys）里跑；HTTP 侧只落库 + 投递。
 */
final class PmOrchestrator
{
    public function __construct(
        private readonly TermExtractor $terms,
        private readonly ResearchEngine $research,
        private readonly ReportWriter $report,
        private readonly RequirementsStore $requirements,
        private readonly PmAgent $agent,
        private readonly PlanWriter $plan,
        private readonly PlatformProbe $platform,
        private readonly Emitter $emit,
    ) {}

    /** @param array{reference_system_apps?: list<int>, actor_user_id?: int, domain?: string, budget?: array<string, int>} $opts */
    public function start(HsSystem $system, string $brief, array $opts = []): HsPmSession
    {
        $brief = trim($brief);
        $domain = (string) ($opts['domain'] ?? ChecklistLibrary::detectDomain($brief));
        $s = HsPmSession::query()->create([
            'system_id' => $system->id, 'company_id' => $system->company_id, 'status' => 'idle', 'phase' => 'requirements',
            'brief' => $brief, 'domain' => $domain, 'stats' => [], 'budget' => (array) ($opts['budget'] ?? []),
            'context' => ['reference_system_apps' => array_values(array_map('intval', (array) ($opts['reference_system_apps'] ?? []))), 'actor_user_id' => (int) ($opts['actor_user_id'] ?? 0)],
            'started_at' => now(),
        ]);
        $system->current_pm_session_id = $s->id;
        if (in_array($system->status, ['draft', 'planning'], true)) {
            $system->status = 'planning';
        }
        $system->save();
        $this->emit->message($s, 'user', 'text', $brief);
        $this->requirements->current($s);   // 初始化检查表
        $this->emit->card($s, 'stage', '需求完整度 0%', ['from' => 0, 'to' => 0]);
        $this->dispatch($s);

        return $s;
    }

    /** 队列里跑的一步。 */
    public function run(HsPmSession $s): void
    {
        $s->refresh();
        if (in_array($s->status, ['stopped', 'approved'], true)) {
            return;
        }
        $s->setStats(['step_started_at' => now()->getTimestamp()]);   // 保险丝计时起点：本步开跑
        $scrubber = $this->scrubber($s);
        try {
            $hasResearch = HsResearchCard::query()->where('session_id', $s->id)->exists();
            $hasReport = HsResearchReport::query()->where('session_id', $s->id)->exists();
            if (! $hasResearch) {
                $this->emit->status($s, 'researching', '术语识别');
                $terms = $this->terms->extract($s->brief, (string) $s->domain, ['system_id' => $s->system_id, 'run_id' => $s->id, 'purpose' => 'research'] + Llm::billingCtx($s));
                $this->research->createCards($s, $terms);
                $this->emit->message($s, 'assistant', 'text', '我先做功课：识别出 '.count($terms).' 个需要研究的术语（'.implode('、', array_map(fn (array $t): string => $t['term'], array_slice($terms, 0, 8))).(count($terms) > 8 ? '…' : '').'），正在联网查标准、竞品和行业做法。');
                $this->research->runAll($s, $scrubber);
            }
            $this->research->ensureMinCompetitors($s, $scrubber, TermExtractor::MIN_COMPETITORS);
            if (! $hasReport) {
                $this->emit->status($s, 'reporting', '撰写研究报告');
                $this->report->write($s);
                $req = $this->requirements->current($s);
                $adds = $this->research->expandChecklist($s, array_map(fn (array $it): string => $it['key'], $req->checklist));
                if ($adds !== []) {
                    $this->requirements->apply($s, ['add_checklist' => $adds], 'research');
                    $this->emit->log($s, '研究扩充了 '.count($adds).' 个检查项');
                }
                $this->emit->message($s, 'assistant', 'text', '研究报告写好了（右侧「研究」页可看，建议采纳清单可以勾选）。接下来我会根据研究结果补清单，再向您确认必须由您决定的点。');
            } elseif ($this->report->isStale($s)) {
                // 补研了竞品 / 旧版报告没覆盖全部研究卡：重写一版（新版本号，旧版保留）
                $this->emit->status($s, 'reporting', '研究有新结论，更新研究报告');
                $r = $this->report->write($s);
                $this->emit->message($s, 'assistant', 'text', "研究有新结论，研究报告更新为 v{$r->version}（右侧「研究」页）。");
            } elseif ($this->report->enrichThin($s)) {
                $this->emit->log($s, '研究报告结构化字段为空，已用研究卡结论回填');
            }
            if ((float) $this->requirements->current($s)->completeness >= RequirementsStore::TARGET) {
                $this->writePlan($s);

                return;
            }
            $this->emit->status($s, 'thinking', 'PM 思考中');
            $result = $this->agent->step($s, $scrubber);
            $s->refresh();
            if ($s->status === 'stopped') {
                return;
            }
            match ($result) {
                PmAgent::RESULT_ASKING => $this->emit->status($s, 'asking', '等待用户回答'),
                PmAgent::RESULT_READY => $this->writePlan($s),
                default => $this->stalled($s),
            };
        } catch (Throwable $e) {
            $this->emit->fail($s, $e->getMessage());
        }
    }

    public function answer(HsPmSession $s, HsQuestion $q, string $answer): void
    {
        $answer = trim($answer);
        $q->answer = $answer;
        $q->status = 'answered';
        $q->answered_at = now();
        $q->save();
        $this->emit->message($s, 'user', 'text', $answer, ['question_id' => $q->id, 'checklist_key' => $q->checklist_key]);
        $this->emit->emit($s, 'question', ['question_id' => $q->id, 'status' => 'answered', 'answer' => $answer]);
        $before = $this->requirements->current($s)->completeness;
        $r = $this->requirements->answer($s, $q->checklist_key, $answer);
        $s->bumpStats(['answered' => 1]);
        $this->emit->card($s, 'stage', sprintf('需求完整度 %.0f%% → %.0f%%', $before, $r->completeness), ['from' => (float) $before, 'to' => (float) $r->completeness]);
        $this->emit->emit($s, 'requirements', ['version' => $r->version, 'completeness' => (float) $r->completeness]);
        if (! HsQuestion::query()->where('session_id', $s->id)->where('status', 'pending')->exists()) {
            $this->dispatch($s);
        }
    }

    /** 用户自由输入：补充需求或「你看着办」。 */
    public function message(HsPmSession $s, string $text): void
    {
        $text = trim($text);
        $this->emit->message($s, 'user', 'text', $text);
        if (preg_match('/你看着办|按推荐|按默认|都用推荐|默认就行|够了.*生成|直接生成/u', $text)) {
            $this->defaults($s);

            return;
        }
        $this->dispatch($s);
    }

    /** 「够了，按推荐默认生成」：待答问题取推荐项，其余缺口取默认，直达 95%+ 并进入计划书。 */
    public function defaults(HsPmSession $s): void
    {
        $map = [];
        foreach (HsQuestion::query()->where('session_id', $s->id)->where('status', 'pending')->get() as $q) {
            $ans = $q->recommended ?: '按推荐默认';
            $label = $ans;
            foreach ((array) ($q->options ?? []) as $o) {
                if (($o['value'] ?? '') === $ans) {
                    $label = (string) $o['label'];
                }
            }
            $q->answer = $label;
            $q->status = 'defaulted';
            $q->answered_at = now();
            $q->save();
            $map[$q->checklist_key] = $label.($q->recommend_reason ? '（推荐理由：'.$q->recommend_reason.'）' : '');
            $this->emit->emit($s, 'question', ['question_id' => $q->id, 'status' => 'defaulted', 'answer' => $label]);
        }
        $before = $this->requirements->current($s)->completeness;
        $r = $this->requirements->applyDefaults($s, $map);
        $this->emit->card($s, 'stage', sprintf('需求完整度 %.0f%% → %.0f%%（按推荐默认）', $before, $r->completeness), ['from' => (float) $before, 'to' => (float) $r->completeness, 'defaulted' => true]);
        $this->emit->emit($s, 'requirements', ['version' => $r->version, 'completeness' => (float) $r->completeness]);
        $this->emit->message($s, 'assistant', 'text', '好，未确认的 '.count(array_filter((array) ($r->items['open_questions'] ?? []), fn (array $q): bool => ($q['source'] ?? '') === 'default')).' 项按推荐默认处理，会写进计划书第 9 节「开放问题」。开始写计划书。');
        $this->dispatch($s);
    }

    public function requestPlan(HsPmSession $s): void
    {
        if ((float) $this->requirements->current($s)->completeness < RequirementsStore::TARGET) {
            $this->defaults($s);

            return;
        }
        $this->dispatch($s);
    }

    public function approve(HsPlan $plan, int $userId): void
    {
        $plan->status = 'approved';
        $plan->approved_by = $userId;
        $plan->approved_at = now();
        $plan->save();
        HsPlan::query()->where('system_id', $plan->system_id)->whereKeyNot($plan->id)->where('status', 'approved')->update(['status' => 'superseded']);
        $system = HsSystem::query()->findOrFail($plan->system_id);
        $system->current_plan_id = $plan->id;
        if (in_array($system->status, ['draft', 'planning'], true)) {
            $system->status = 'prototyping';
        }
        $system->save();
        $s = HsPmSession::query()->find($plan->session_id);
        if ($s !== null) {
            $s->finished_at = now();
            $this->emit->status($s, 'approved', '计划书已批准');
            $this->emit->card($s, 'plan', "计划书 v{$plan->version} 已批准", ['plan_id' => $plan->id, 'approved' => true]);
        }
    }

    public function stop(HsPmSession $s): void
    {
        $s->finished_at = now();
        $this->emit->status($s, 'stopped', '用户停止');
    }

    public function dispatch(HsPmSession $s): void
    {
        $s->refresh();
        if ($s->isBusy()) {
            return;
        }
        RunPmJob::dispatch($s->id)->onQueue('hardsys');
    }

    private function writePlan(HsPmSession $s): void
    {
        $this->emit->status($s, 'planning', '撰写计划书');
        $s->phase = 'plan';
        $s->save();
        $this->plan->write($s);
        $this->emit->status($s, 'plan_ready', '计划书待批准');
    }

    private function stalled(HsPmSession $s): void
    {
        $this->emit->message($s, 'assistant', 'text', '我暂时没有新的问题可问，但完整度还没到 95%。您可以在左下角补充需求，或点「按推荐默认生成计划书」。');
        $this->emit->status($s, 'asking', '等待用户补充');
    }

    private function scrubber(HsPmSession $s): QueryScrubber
    {
        $actor = (int) (($s->context ?? [])['actor_user_id'] ?? 0);
        $names = [];
        try {
            $cn = $this->platform->companyName($s->company_id, $actor);
            if ($cn !== '') {
                $names[] = $cn;
            }
            foreach ($this->platform->searchMembers($s->company_id, $actor, null, null, 100) as $m) {
                if (! empty($m['display_name'])) {
                    $names[] = $m['display_name'];
                }
            }
            $walk = function (array $nodes) use (&$walk, &$names): void {
                foreach ($nodes as $n) {
                    if (! empty($n['name']) && mb_strlen((string) $n['name']) >= 3) {
                        $names[] = (string) $n['name'];
                    }
                    if (! empty($n['children'])) {
                        $walk((array) $n['children']);
                    }
                }
            };
            $walk($this->platform->deptTree($s->company_id, $actor));
        } catch (Throwable) {
        }

        return new QueryScrubber($names);
    }
}
