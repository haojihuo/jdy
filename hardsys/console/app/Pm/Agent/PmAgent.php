<?php

namespace App\Pm\Agent;

use App\Llm\ChatMessage;
use App\Llm\ChatRequest;
use App\Models\HsMessage;
use App\Models\HsPmSession;
use App\Models\HsQuestion;
use App\Models\HsRequirement;
use App\Models\HsResearchCard;
use App\Models\HsResearchReport;
use App\Models\HsUpload;
use App\Pm\Emitter;
use App\Pm\Llm;
use App\Pm\Requirements\RequirementsStore;
use App\Pm\Research\Budget;
use App\Pm\Research\QueryScrubber;
use Throwable;

/**
 * AI 产品经理主脑（方案 §3.1 / 里程碑第 2 批第 4 条）。
 * 一「步」= 从当前状态出发，循环「研究 → 更新清单 → 决定继续查还是去问」直到 ask_user / finish / 保险丝。
 * 主脑 glm-5.3（阶段 pm_brain primary），第二意见 kimi-k3（QuestionGate reviewer）。
 */
final class PmAgent
{
    public const MAX_ITER_PER_STEP = 14;

    public const RESULT_ASKING = 'asking';

    public const RESULT_READY = 'ready';

    public const RESULT_STALLED = 'stalled';

    public function __construct(
        private readonly Llm $llm,
        private readonly PmTools $tools,
        private readonly QuestionGate $gate,
        private readonly RequirementsStore $requirements,
        private readonly Emitter $emit,
    ) {}

    /** @return string RESULT_* */
    public function step(HsPmSession $s, QueryScrubber $scrubber): string
    {
        $req = $this->requirements->current($s);
        $messages = [ChatMessage::system($this->systemPrompt($s)), ChatMessage::user($this->statePrompt($s, $req))];
        $nudges = 0;
        for ($i = 0; $i < self::MAX_ITER_PER_STEP; $i++) {
            if (($why = Budget::exceeded($s)) !== null) {
                $this->emit->log($s, "PM 循环停止：{$why}", 'warn');

                return $this->stalledFallback($s, $req, $scrubber);
            }
            $s->loop_count++;
            $s->save();
            $resp = $this->llm->chat($s, 'pm_brain', ChatRequest::of($messages)->with(['tools' => PmTools::schemas(), 'toolChoice' => 'auto']), 'primary', 'brain');
            $messages[] = $resp->toAssistantMessage();

            if (! $resp->hasToolCalls()) {
                $text = trim($resp->content);
                if ($text !== '') {
                    $this->emit->message($s, 'assistant', 'text', mb_substr($text, 0, 4000));
                }
                $req = $this->requirements->current($s);
                if ((float) $req->completeness >= RequirementsStore::TARGET) {
                    return self::RESULT_READY;
                }
                if (++$nudges > 2) {
                    return $this->stalledFallback($s, $req, $scrubber);
                }
                $messages[] = ChatMessage::user('请继续工作：要么调用工具研究 / 更新需求清单，要么用 ask_user 向用户提问，要么在完整度 ≥ 95% 时 finish。不要只输出文字。');

                continue;
            }

            foreach ($resp->toolCalls as $tc) {
                $name = (string) ($tc['function']['name'] ?? '');
                $args = json_decode((string) ($tc['function']['arguments'] ?? '{}'), true);
                $args = is_array($args) ? $args : [];
                $id = (string) ($tc['id'] ?? uniqid('call_'));

                if ($name === 'ask_user') {
                    $req = $this->requirements->current($s);
                    $gated = $this->gate->filter($s, (array) ($args['questions'] ?? []), $req);
                    foreach ($gated['dropped'] as $d) {
                        $this->emit->log($s, "问题被过滤：{$d['question']} —— {$d['reason']}", 'debug');
                    }
                    if ($gated['kept'] === []) {
                        $messages[] = ChatMessage::tool($id, json_encode(['accepted' => 0, 'dropped' => $gated['dropped'], 'hint' => '这些问题都不该问（已答 / 可查 / 无依据）。请继续研究或问别的检查项。'], JSON_UNESCAPED_UNICODE));

                        continue;
                    }
                    $this->saveQuestions($s, $gated['kept']);

                    return self::RESULT_ASKING;
                }
                if ($name === 'finish') {
                    $req = $this->requirements->current($s);
                    if ((float) $req->completeness >= RequirementsStore::TARGET) {
                        $this->emit->message($s, 'assistant', 'text', mb_substr((string) ($args['summary'] ?? '需求挖掘完成。'), 0, 2000));

                        return self::RESULT_READY;
                    }
                    $messages[] = ChatMessage::tool($id, json_encode(['accepted' => false, 'completeness' => (float) $req->completeness, 'target' => RequirementsStore::TARGET, 'gaps' => array_map(fn (array $g): string => "{$g['key']}（权重 {$g['weight']}，置信 {$g['confidence']}）", array_slice($this->requirements->gaps($req), 0, 8)), 'hint' => '完整度不够，请针对 gaps 继续研究或提问。'], JSON_UNESCAPED_UNICODE));

                    continue;
                }
                $result = $this->tools->call($s, $name, $args, $scrubber);
                $messages[] = ChatMessage::tool($id, mb_substr($result, 0, 60000));
            }
        }
        $this->emit->log($s, '本步达到最大循环次数', 'warn');

        return $this->stalledFallback($s, $this->requirements->current($s), $scrubber);
    }

    /** 主脑既不问也不收口时的兜底：直接按最大缺口生成选择题。 */
    private function stalledFallback(HsPmSession $s, HsRequirement $req, QueryScrubber $scrubber): string
    {
        if ((float) $req->completeness >= RequirementsStore::TARGET) {
            return self::RESULT_READY;
        }
        $gaps = array_slice($this->requirements->gaps($req), 0, 4);
        if ($gaps === []) {
            return self::RESULT_READY;
        }
        $system = '你是产品经理。针对下列检查项各出一道选择题（2~4 个互斥选项 + 推荐项与理由），why 写清依据。只输出 JSON：{"questions":[{"checklist_key":"","question":"","why":"","options":[{"value":"","label":"","note":""}],"recommended":"","recommend_reason":""}]}';
        $user = "系统需求：{$s->brief}\n检查项：\n".json_encode(array_map(fn (array $g): array => ['key' => $g['key'], 'label' => $g['label'], 'ask' => $g['ask'] ?? ''], $gaps), JSON_UNESCAPED_UNICODE);
        try {
            $j = $this->llm->json($s, 'pm_brain', ChatRequest::prompt($user, $system)->with(['maxTokens' => 3000, 'effort' => 'high']), 'primary', 'fallback_questions');
            $gated = $this->gate->filter($s, (array) ($j['questions'] ?? []), $req);
            if ($gated['kept'] !== []) {
                $this->saveQuestions($s, $gated['kept']);

                return self::RESULT_ASKING;
            }
        } catch (Throwable $e) {
            $this->emit->log($s, '兜底提问失败：'.mb_substr($e->getMessage(), 0, 200), 'error');
        }

        return self::RESULT_STALLED;
    }

    /** @param list<array<string, mixed>> $kept */
    private function saveQuestions(HsPmSession $s, array $kept): void
    {
        $round = (int) HsQuestion::query()->where('session_id', $s->id)->max('round') + 1;
        foreach ($kept as $k) {
            $q = HsQuestion::query()->create([
                'session_id' => $s->id, 'checklist_key' => $k['checklist_key'], 'question' => $k['question'], 'why' => $k['why'],
                'options' => $k['options'] ?: null, 'recommended' => $k['recommended'], 'recommend_reason' => $k['recommend_reason'], 'round' => $round,
            ]);
            $this->emit->message($s, 'assistant', 'question', $q->question, [
                'question_id' => $q->id, 'checklist_key' => $q->checklist_key, 'why' => $q->why, 'options' => $q->options ?? [],
                'recommended' => $q->recommended, 'recommend_reason' => $q->recommend_reason, 'round' => $round, 'status' => 'pending',
            ]);
        }
        $s->bumpStats(['questions' => count($kept)]);
        $this->emit->stats($s);
    }

    private function systemPrompt(HsPmSession $s): string
    {
        return <<<'SYS'
你是「写死系统」的 AI 产品经理，正在为一家企业挖掘一套业务系统的需求。你的工作方式是 agent 循环：研究 → 更新结构化需求清单 → 决定继续研究还是去问用户。慢没关系，精准最重要。

硬规则：
1. 每个问题必须挂到检查表的某一项（checklist_key）并写清「为什么问」（依据：标准条款 / 竞品做法 / 检查表项 / 行业要点）。不许问用户已经答过的、不许问研究就能查到的、不许问与这套系统无关的。
2. 先问权重高、置信度低的；选择题优先（给互斥选项 + 推荐项 + 推荐理由），开放题只在给不出选项时问；一次 1~5 问。
3. 用户的组织 / 人员 / 已有表单可以读（read_platform_org / read_platform_forms）用来设计，但这些名字绝不能放进 search 的搜索词。
4. 研究结论与用户回答都要及时用 update_requirements 写进清单（roles / entities / flows / pages / integrations / nfr / open_questions），每条带 confidence 与 source；检查项确认了就把 confidence 提到 1.0 并写 answer。标准强制条款、竞品普遍做法可以直接作为推断（source=research，confidence 0.7~0.9）。
5. 完整度 = Σ(权重×置信度)/Σ权重 − 开放问题扣分，目标 95%。到 95% 调用 finish；不到就继续研究或提问。用户说「你看着办」「按推荐」之类，系统会自动取默认值，你不用处理。
6. 不要编造：没有来源的不要当事实；不确定就问或标低置信。
7. 输出语言：中文。
SYS;
    }

    private function statePrompt(HsPmSession $s, HsRequirement $req): string
    {
        $parts = [];
        $parts[] = "## 系统需求（用户原话）\n{$s->brief}";
        $parts[] = "## 领域\n".($s->domain ?: 'generic');

        $ctx = (array) ($s->context ?? []);
        if (! empty($ctx['reference_system_apps'])) {
            $parts[] = "## 用户勾选的参考系统（平台已有 CUBE 系统 id）\n".json_encode($ctx['reference_system_apps'], JSON_UNESCAPED_UNICODE).'（可用 read_platform_forms 读结构）';
        }
        $uploads = HsUpload::query()->where('system_id', $s->system_id)->get(['id', 'filename', 'kind', 'size']);
        if ($uploads->isNotEmpty()) {
            $parts[] = "## 用户上传的材料（用 read_pdf 读）\n".$uploads->map(fn (HsUpload $u): string => "- #{$u->id} {$u->filename}（{$u->kind}）")->implode("\n");
        }

        $cards = HsResearchCard::query()->where('session_id', $s->id)->get();
        if ($cards->isNotEmpty()) {
            $lines = [];
            foreach ($cards as $c) {
                $lines[] = "### {$c->term}（{$c->kind}，{$c->status}）\n".($c->summary ?: '');
                foreach (array_slice((array) $c->findings, 0, 12) as $f) {
                    $lines[] = "- {$f['id']} {$f['claim']}".(($f['verified'] ?? false) ? '' : '（未互证）');
                }
            }
            $parts[] = "## 已完成的研究\n".implode("\n", $lines);
        }
        $report = HsResearchReport::query()->where('session_id', $s->id)->orderByDesc('version')->first();
        if ($report !== null) {
            $adopt = (array) (($report->data ?? [])['adopt'] ?? []);
            $sel = (array) ($report->selections ?? []);
            if ($adopt !== []) {
                $parts[] = '## 研究报告建议采纳清单（用户勾选：采纳 '.json_encode($sel['adopt_ids'] ?? [], JSON_UNESCAPED_UNICODE).' / 不要 '.json_encode($sel['reject_ids'] ?? [], JSON_UNESCAPED_UNICODE).")\n".implode("\n", array_map(fn (array $a): string => "- {$a['id']} {$a['item']}", array_slice($adopt, 0, 40)));
            }
        }

        $c = $this->requirements->completeness($req);
        $parts[] = sprintf("## 当前完整度 %.1f%%（目标 %.0f%%，开放问题 %d 条）\n按类别：%s", $req->completeness, RequirementsStore::TARGET, $c['open'], json_encode($c['by_category'], JSON_UNESCAPED_UNICODE));
        $parts[] = "## 需求清单（items）\n".json_encode($req->items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $gapLines = array_map(fn (array $g): string => sprintf('- %s | %s | 权重 %d | 置信 %.2f | %s', $g['key'], $g['label'], $g['weight'], $g['confidence'], $g['answer'] ? '答：'.$g['answer'] : ($g['ask'] ?? '')), $req->checklist);
        $parts[] = "## 检查表（key | 检查项 | 权重 | 置信 | 已有答案或提问角度）\n".implode("\n", $gapLines);

        $qa = HsQuestion::query()->where('session_id', $s->id)->orderBy('id')->get();
        if ($qa->isNotEmpty()) {
            $parts[] = "## 历史问答\n".$qa->map(fn (HsQuestion $q): string => "- [{$q->checklist_key}] Q: {$q->question}".($q->answer !== null ? " → A: {$q->answer}" : "（{$q->status}）"))->implode("\n");
        }
        $chat = HsMessage::query()->where('session_id', $s->id)->whereIn('kind', ['text'])->orderByDesc('id')->limit(20)->get()->reverse();
        if ($chat->isNotEmpty()) {
            $parts[] = "## 对话记录（最近）\n".$chat->map(fn (HsMessage $m): string => ($m->role === 'user' ? '用户' : 'PM').'：'.mb_substr((string) $m->content, 0, 600))->implode("\n");
        }
        $parts[] = '## 现在请决定下一步：继续研究（search / fetch / lookup_standard / compare_products / read_platform_*）、更新清单（update_requirements）、提问（ask_user）或收口（finish）。';

        return implode("\n\n", $parts);
    }
}
