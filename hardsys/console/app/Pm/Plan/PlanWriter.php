<?php

namespace App\Pm\Plan;

use App\Llm\ChatMessage;
use App\Llm\ChatRequest;
use App\Models\HsPlan;
use App\Models\HsPmSession;
use App\Models\HsQuestion;
use App\Models\HsResearchReport;
use App\Models\HsSystem;
use App\Pm\Emitter;
use App\Pm\Llm;
use App\Pm\Requirements\RequirementsStore;
use Throwable;

/**
 * 计划书（方案 §2 第 4 步 / §3.2）：固定九节 Markdown + 同构 JSON，功能条目引用需求编号 [RL-01] [EN-02]…
 * glm-5.3 写 → kimi-k3 挑刺 → 分歧时 qwen3.8-max 第三票。用户改 Markdown → AI 回填 JSON 并报冲突（sync）。
 */
final class PlanWriter
{
    public const SECTIONS = [
        'goals' => '1. 目标与范围', 'roles' => '2. 角色与权限', 'entities' => '3. 业务对象与关系', 'flows' => '4. 核心流程',
        'pages' => '5. 页面清单', 'integrations' => '6. 对平台 / 低代码的集成点', 'nfr' => '7. 非功能', 'milestones' => '8. 里程碑', 'open_questions' => '9. 开放问题',
    ];

    public function __construct(private readonly Llm $llm, private readonly RequirementsStore $requirements, private readonly Emitter $emit) {}

    public function write(HsPmSession $s): HsPlan
    {
        $req = $this->requirements->current($s);
        $report = HsResearchReport::query()->where('session_id', $s->id)->orderByDesc('version')->first();
        $qa = HsQuestion::query()->where('session_id', $s->id)->whereIn('status', ['answered', 'defaulted'])->get();

        $system = $this->writerSystem();
        $user = $this->writerUser($s, $req, $report, $qa);
        $this->emit->log($s, '开始撰写计划书');
        $messages = [ChatMessage::system($system), ChatMessage::user($user)];
        $draft = $this->llm->json($s, 'plan', ChatRequest::of($messages)->with(['maxTokens' => 30000]), 'primary', 'plan_write');
        $draft = $this->normalize($draft, $req);

        // 主笔一出稿就先落库（status=draft）：评审 / 修订 / 仲裁还要十几分钟，Job 超时或模型挂了也不丢稿；结束时再把同一行更新成 reviewed
        HsPlan::query()->where('system_id', $s->system_id)->where('status', '!=', 'approved')->update(['status' => 'superseded']);
        $version = (int) HsPlan::query()->where('system_id', $s->system_id)->max('version') + 1;
        $plan = HsPlan::query()->create([
            'system_id' => $s->system_id, 'session_id' => $s->id, 'version' => $version,
            'markdown' => $draft['markdown'], 'data' => $draft['data'], 'status' => 'draft', 'review' => null,
        ]);
        HsSystem::query()->whereKey($s->system_id)->update(['current_plan_id' => $plan->id]);
        $this->emit->log($s, "计划书 v{$version} 初稿已保存，开始评审");

        $review = $this->review($s, $draft, $req);
        $verdict = (string) ($review['verdict'] ?? 'pass');
        $high = array_values(array_filter((array) ($review['issues'] ?? []), fn (array $i): bool => ($i['severity'] ?? '') === 'high'));
        $arbiter = null;
        if ($verdict === 'revise' && $high !== []) {
            $this->emit->log($s, '评审提出 '.count($high).' 个高严重度问题，修订一次');
            $messages[] = ChatMessage::assistant(json_encode($draft, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            $messages[] = ChatMessage::user("评审意见如下，请修订并重新输出完整 JSON（markdown + data）：\n".json_encode($high, JSON_UNESCAPED_UNICODE));
            $revised = $this->normalize($this->llm->json($s, 'plan', ChatRequest::of($messages)->with(['maxTokens' => 30000]), 'primary', 'plan_revise'), $req);
            $review2 = $this->review($s, $revised, $req);
            if (($review2['verdict'] ?? 'pass') === 'revise' && array_filter((array) ($review2['issues'] ?? []), fn (array $i): bool => ($i['severity'] ?? '') === 'high')) {
                // 两家仍有分歧 → 第三票
                $arbiter = $this->arbitrate($s, $draft, $revised, $review, $review2);
                $draft = ($arbiter['pick'] ?? 'revised') === 'original' ? $draft : $revised;
                $review = $review2 + ['first_round' => $review];
            } else {
                $draft = $revised;
                $review = $review2 + ['first_round' => $review];
            }
        }
        $review['arbiter'] = $arbiter;

        $plan->markdown = $draft['markdown'];
        $plan->data = $draft['data'];
        $plan->status = 'reviewed';
        $plan->review = $review;
        $plan->save();
        $this->emit->emit($s, 'plan', ['id' => $plan->id, 'version' => $version, 'status' => $plan->status, 'issues' => count((array) ($review['issues'] ?? []))]);
        $this->emit->card($s, 'plan', "计划书 v{$version}", ['plan_id' => $plan->id, 'issues' => count((array) ($review['issues'] ?? [])), 'verdict' => $review['verdict'] ?? 'pass']);

        return $plan;
    }

    /**
     * 用户编辑 Markdown → 回填 JSON 并指出冲突。
     *
     * 这是网关同步请求（桥接超时 10 分钟），所以只让模型输出「改动过的节」而不是重写九节 JSON：
     * 真实计划书 1.2 万字时整份 JSON 重写要 30000 tokens、远超 150 s；只回改动节一两分钟就够。
     * 引用了不存在的需求编号属于程序能核的事，不靠模型。
     */
    public function sync(HsPmSession $s, HsPlan $plan, string $markdown, ?int $userId): HsPlan
    {
        $old = (array) $plan->data;
        $system = '你是计划书的一致性检查员。用户直接修改了计划书 Markdown（下面给出旧 JSON 与新 Markdown）。'
            .'任务一：找出新 Markdown 相对旧 JSON 发生改动的节，只输出这些节的新 JSON（结构与旧 JSON 同一节一致；合法键名：'.implode(', ', array_keys(self::SECTIONS)).'），没改动的节不要输出。'
            .'任务二：列出新 Markdown 与旧 JSON 之间的冲突（用户改了但与其它节矛盾、删掉了被别处引用的角色 / 实体 / 页面、引用了不存在的需求编号、与已确认的用户回答相悖等）；没有冲突就给空数组。'
            .'只输出 JSON：{"changed":{"节键名":节的新 JSON},"conflicts":[{"section":"节名","markdown_says":"","json_had":"","issue":"矛盾点","suggestion":"建议"}]}。不要客套话。';
        $user = "旧 JSON：\n".json_encode($old, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n\n新 Markdown：\n".$markdown;
        $j = $this->llm->json($s, 'plan', ChatRequest::prompt($user, $system)->with(['maxTokens' => 12000, 'effort' => 'high']), 'primary', 'plan_sync');

        // 兼容两种回法：changed（只回改动节）或 data（整份 / 部分），都按节合并到旧 JSON 上
        $changed = is_array($j['changed'] ?? null) ? $j['changed'] : (is_array($j['data'] ?? null) ? $j['data'] : []);
        $data = $old;
        foreach (self::SECTIONS as $key => $title) {
            if (array_key_exists($key, $changed) && is_array($changed[$key])) {
                $data[$key] = $changed[$key];
            }
        }
        $conflicts = array_slice(array_values(array_filter((array) ($j['conflicts'] ?? []), 'is_array')), 0, 50);

        // 程序核：引用了需求清单里不存在的编号
        $ids = [];
        foreach ($this->requirements->current($s)->items as $list) {
            foreach ((array) $list as $it) {
                $ids[] = $it['id'];
            }
        }
        preg_match_all('/\[((?:RL|EN|FL|PG|IN|NF|OQ)-[\w.]+)\]/', $markdown, $m);
        $bad = array_values(array_diff(array_unique($m[1]), $ids));
        if ($bad !== [] && ! array_filter($conflicts, fn (array $c): bool => str_contains((string) ($c['issue'] ?? ''), '不存在的需求编号'))) {
            $conflicts[] = ['section' => '全文', 'markdown_says' => implode(', ', $bad), 'json_had' => '需求清单无此编号', 'issue' => '引用了不存在的需求编号：'.implode(', ', $bad), 'suggestion' => '改为真实编号或删掉引用'];
        }

        HsPlan::query()->where('system_id', $plan->system_id)->where('status', '!=', 'approved')->update(['status' => 'superseded']);
        $new = HsPlan::query()->create([
            'system_id' => $plan->system_id, 'session_id' => $plan->session_id, 'version' => (int) HsPlan::query()->where('system_id', $plan->system_id)->max('version') + 1,
            'markdown' => $markdown, 'data' => $data, 'status' => 'draft', 'conflicts' => $conflicts, 'review' => ['edited_by' => $userId, 'based_on' => $plan->id],
        ]);
        HsSystem::query()->whereKey($plan->system_id)->update(['current_plan_id' => $new->id]);
        $this->emit->emit($s, 'plan', ['id' => $new->id, 'version' => $new->version, 'status' => 'draft', 'conflicts' => count($conflicts)]);
        $this->emit->card($s, 'plan', "计划书 v{$new->version}（用户编辑）", ['plan_id' => $new->id, 'conflicts' => count($conflicts)]);

        return $new;
    }

    // ------------------------------------------------------------------

    private function writerSystem(): string
    {
        return <<<'SYS'
你是资深产品经理，为企业写一份可以直接交给开发的《系统计划书》。只输出 JSON：{"markdown":"...","data":{...}}。
Markdown 固定九节（二级标题，编号与名称必须一字不差）：
## 1. 目标与范围（做什么、明确不做什么）
## 2. 角色与权限（映射到平台角色 super_admin / admin / employee、部门、指定人；数据范围 all / dept / self）
## 3. 业务对象与关系（实体、关键字段、主数据来源：自建 / 平台表单 / 平台组织）
## 4. 核心流程（每条流程：泳道文字版 + 状态机）
## 5. 页面清单（菜单树、每页功能点、按钮级权限）
## 6. 对平台 / 低代码的集成点（读哪些表、写哪些表、触发什么）
## 7. 非功能（并发、数据量、审计、导入导出、打印、消息）
## 8. 里程碑（第一版做哪些、后续迭代）
## 9. 开放问题（没挖到的部分及默认处理）
data 同构 JSON：{"goals":{"in_scope":[],"out_of_scope":[]},"roles":[{"name":"","platform_mapping":"","data_scope":"","permissions":[],"refs":[]}],"entities":[{"name":"","fields":[{"name":"","type":"","note":""}],"master_data":"","refs":[]}],"flows":[{"name":"","steps":[{"actor":"","action":"","next":""}],"states":[],"refs":[]}],"pages":[{"menu":"","name":"","features":[],"actions":[{"action":"","roles":[]}],"refs":[]}],"integrations":[{"target":"","read":[],"write":[],"trigger":"","refs":[]}],"nfr":[{"item":"","value":"","refs":[]}],"milestones":[{"version":"","items":[]}],"open_questions":[{"item":"","default":"","refs":[]}]}
硬规则：
- 每条功能 / 角色 / 实体 / 流程都要引用需求编号（如 [RL-01] [EN-02] [FL-01] [PG-03]，来自需求清单 items 的 id），Markdown 里写在条目末尾，JSON 里放 refs。没有对应编号的内容不要凭空加。
- 第 9 节必须列出所有 source=default 的开放问题及其默认处理。
- 不要客套话，不要解释。
SYS;
    }

    private function writerUser(HsPmSession $s, $req, ?HsResearchReport $report, $qa): string
    {
        $parts = ["## 系统需求（用户原话）\n{$s->brief}", "## 需求清单 items\n".json_encode($req->items, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        $answers = array_values(array_filter(array_map(fn (array $it): ?array => $it['answer'] ? ['key' => $it['key'], 'label' => $it['label'], 'answer' => $it['answer'], 'source' => $it['source']] : null, $req->checklist)));
        $parts[] = "## 检查表已确认项\n".json_encode($answers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($qa->isNotEmpty()) {
            $parts[] = "## 用户问答\n".$qa->map(fn (HsQuestion $q): string => "- Q: {$q->question} → A: {$q->answer}".($q->status === 'defaulted' ? '（按推荐默认）' : ''))->implode("\n");
        }
        if ($report !== null) {
            $d = (array) ($report->data ?? []);
            $sel = (array) ($report->selections ?? []);
            $parts[] = "## 研究报告素材\n标准条款：".json_encode($d['standards'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n竞品矩阵：".json_encode($d['matrix'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n行业要点：".json_encode($d['practices'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n建议采纳：".json_encode($d['adopt'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n用户勾选：采纳 ".json_encode($sel['adopt_ids'] ?? []).' 不要 '.json_encode($sel['reject_ids'] ?? []);
        }

        return implode("\n\n", $parts);
    }

    /** 补齐结构，确保 markdown 九节齐全（缺的补空节）。 @return array{markdown: string, data: array<string, mixed>} */
    private function normalize(array $j, $req): array
    {
        $md = (string) ($j['markdown'] ?? '');
        $data = is_array($j['data'] ?? null) ? $j['data'] : [];
        foreach (self::SECTIONS as $key => $title) {
            if (! preg_match('/^##\s*'.preg_quote(substr($title, 0, 2), '/').'/mu', $md)) {
                $md .= "\n\n## {$title}\n\n（待补充）";
            }
            $data[$key] ??= $key === 'goals' ? ['in_scope' => [], 'out_of_scope' => []] : [];
        }
        // 自动把 open_questions 里 default 来源的条目补进第 9 节（模型漏写时）
        $defaults = array_values(array_filter((array) ($req->items['open_questions'] ?? []), fn (array $q): bool => ($q['source'] ?? '') === 'default'));
        foreach ($defaults as $d) {
            if (! str_contains($md, (string) $d['id']) && ! str_contains($md, mb_substr((string) $d['text'], 0, 20))) {
                $md .= "\n- {$d['text']} [{$d['id']}]";
                $data['open_questions'][] = ['item' => $d['text'], 'default' => $d['default'] ?? '', 'refs' => [$d['id']]];
            }
        }

        return ['markdown' => trim($md), 'data' => $data];
    }

    /** @return array<string, mixed> */
    private function review(HsPmSession $s, array $draft, $req): array
    {
        $system = '你是严苛的计划书评审（另一家模型，独立意见）。检查：九节是否齐全；每条功能是否引用了需求编号且编号真实存在；角色数据范围是否与用户回答一致；流程状态机是否闭合；是否有凭空捏造的功能；第 9 节是否列全默认项。只输出 JSON：{"verdict":"pass|revise","issues":[{"section":"","issue":"","severity":"high|medium|low","fix":""}]}。只有会导致返工的才标 high。';
        $ids = [];
        foreach ($req->items as $list) {
            foreach ((array) $list as $it) {
                $ids[] = $it['id'];
            }
        }
        $user = '合法需求编号：'.implode(', ', $ids)."\n\n计划书 Markdown：\n".mb_substr($draft['markdown'], 0, 40000)."\n\n同构 JSON：\n".mb_substr(json_encode($draft['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 30000);
        try {
            // effort=high：评审是列举题，kimi-k3 在 max 档会把额度全花在思考上（研究报告核对那一步实测 finish=length）
            $j = $this->llm->json($s, 'plan', ChatRequest::prompt($user, $system)->with(['maxTokens' => 6000, 'effort' => 'high']), 'reviewer', 'plan_review');
        } catch (Throwable $e) {
            return ['verdict' => 'pass', 'issues' => [], 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
        // 程序核：引用了不存在的编号
        preg_match_all('/\[((?:RL|EN|FL|PG|IN|NF|OQ)-[\w.]+)\]/', $draft['markdown'], $m);
        $bad = array_values(array_diff(array_unique($m[1]), $ids));
        $issues = array_slice((array) ($j['issues'] ?? []), 0, 40);
        if ($bad !== []) {
            $issues[] = ['section' => '全文', 'issue' => '引用了不存在的需求编号：'.implode(', ', $bad), 'severity' => 'high', 'fix' => '改为真实编号或删掉引用'];
        }

        return ['verdict' => $bad !== [] ? 'revise' : (string) ($j['verdict'] ?? 'pass'), 'issues' => $issues, 'refs_used' => count(array_unique($m[1])), 'refs_bad' => $bad];
    }

    /** @return array<string, mixed> */
    private function arbitrate(HsPmSession $s, array $original, array $revised, array $review1, array $review2): array
    {
        $system = '你是仲裁人（第三家模型）。两版计划书与两轮评审意见如下，判断哪一版更应该交付，以及剩余 high 问题是否真的会导致返工。只输出 JSON：{"pick":"original|revised","reason":"","remaining_high_valid":true|false}';
        $user = "原版（节选）：\n".mb_substr($original['markdown'], 0, 15000)."\n\n修订版（节选）：\n".mb_substr($revised['markdown'], 0, 15000)."\n\n第一轮评审：".json_encode($review1['issues'] ?? [], JSON_UNESCAPED_UNICODE)."\n第二轮评审：".json_encode($review2['issues'] ?? [], JSON_UNESCAPED_UNICODE);
        try {
            $j = $this->llm->json($s, 'plan', ChatRequest::prompt($user, $system)->with(['maxTokens' => 2000]), 'arbiter', 'plan_arbiter');

            return ['pick' => in_array($j['pick'] ?? '', ['original', 'revised'], true) ? $j['pick'] : 'revised', 'reason' => mb_substr((string) ($j['reason'] ?? ''), 0, 500), 'remaining_high_valid' => (bool) ($j['remaining_high_valid'] ?? false)];
        } catch (Throwable $e) {
            return ['pick' => 'revised', 'reason' => '仲裁失败：'.mb_substr($e->getMessage(), 0, 200)];
        }
    }
}
