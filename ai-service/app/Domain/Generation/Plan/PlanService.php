<?php

namespace App\Domain\Generation\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Modify\ModifyService;
use App\Domain\Generation\SessionService;
use App\Models\AiGenBlueprint;
use App\Models\AiGenPlan;
use App\Models\AiGenProposal;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 计划的一生（契约 43 · 2.3）：capture / ensure → （rebase）→ confirm / abandon / expire。
 *
 * 铁律：这里只调用 ModifyService::interpret()（纯内存试应用）和只读查询；不写 ai_gen_blueprints、
 * 不写 working_json、不调任何平台写接口。写的只有 ai_gen_plans（和 PlanGuard 拦下时的一条回复消息）。
 *
 * 接入点 D3-1～D3-5 没接之前靠 ensure() 懒建：第一次读原型 / 读方案时补建，并按方案状态补标计划状态。
 */
class PlanService
{
    public function __construct(
        private readonly BlueprintRepository $blueprints,
        private readonly SessionService $sessions,
    ) {}

    // ---------- 建 ----------

    /**
     * D3-2：ProposalService::generate() 建出方案后立刻存计划。
     */
    public function capture(AiGenSession $session, AiGenProposal $proposal, Blueprint $current, ?Blueprint $candidate = null, ?AiGenProposal $previous = null): ?AiGenPlan
    {
        if (! EditMode::enabled() || self::isConfirmCard($proposal)) {
            return null;
        }

        try {
            $existing = $this->find($session, $proposal);
            if ($existing !== null) {
                return $existing;
            }
            $this->expireOthers($session, $proposal);
            $record = $this->blueprints->latestRecord($session);

            return $this->build($session, $proposal, $current, $record?->id, $candidate);
        } catch (Throwable $e) {
            // 计划建不出来不影响方案本身：读原型时 ensure() 会再试
            Log::warning('ai.plan.capture_failed', ['session_id' => $session->id, 'proposal_id' => $proposal->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /**
     * 拿计划；没有就懒建（过渡办法）。同时按方案状态补标计划状态、按 ttl 判过期。
     * 返回 null = 这份方案没有计划（确认卡、找不到基准、建不出来）。
     */
    public function ensure(AiGenSession $session, AiGenProposal $proposal): ?AiGenPlan
    {
        // 总开关关掉：当没有计划（原型 404、方案卡不带摘要、不拦「就这样做」、resolve / form_key 422）
        if (! EditMode::enabled() || self::isConfirmCard($proposal) || (int) $proposal->session_id !== (int) $session->id) {
            return null;
        }

        $plan = $this->find($session, $proposal);

        // 这份方案的计划存在、但企业或会话对不上（脏数据）：当不存在，也不另建一份（契约 43 · 10 S4）
        if ($plan === null && AiGenPlan::query()->where('proposal_id', $proposal->id)->exists()) {
            Log::warning('ai.plan.owner_mismatch', ['session_id' => $session->id, 'proposal_id' => $proposal->id]);

            return null;
        }

        if ($plan === null) {
            // 基准：创建时间不晚于方案的最近一个蓝图版本。那之后蓝图又变过（还没人看过原型）：
            // 直接以当前蓝图为基准建（应用不了就标 ops_unappliable），不让没看过的人碰上「请再看一眼」
            $baseRecord = AiGenBlueprint::query()
                ->where('session_id', $session->id)
                ->where('created_at', '<=', $proposal->created_at)
                ->orderByDesc('version')
                ->first();
            $latest = $this->blueprints->latestRecord($session);
            if ($baseRecord === null || $latest === null) {
                return null;
            }
            if ($proposal->isPending() && $latest->version > $baseRecord->version) {
                $baseRecord = $latest;
            }
            try {
                $plan = $this->build($session, $proposal, Blueprint::fromArray($baseRecord->blueprint_json), $baseRecord->id, null);
            } catch (Throwable $e) {
                Log::warning('ai.plan.ensure_failed', ['session_id' => $session->id, 'proposal_id' => $proposal->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

                return null;
            }
            if ($plan === null) {
                return null;
            }
            if ($plan->isDraft()) {
                // 同一会话同一时刻最多一份草稿
                $this->expireOthers($session, $proposal);
            }
        }

        return $this->sync($plan, $proposal);
    }

    /** 方案状态 → 计划状态（D3-4/D3-5 没接时在这里补）；草稿放太久 → 过期 */
    private function sync(AiGenPlan $plan, AiGenProposal $proposal): AiGenPlan
    {
        if ($plan->isDraft()) {
            match ($proposal->status) {
                AiGenProposal::STATUS_ACCEPTED => $plan->update(['status' => AiGenPlan::STATUS_CONFIRMED, 'applied_blueprint_id' => $proposal->applied_blueprint_id, 'confirmed_at' => $proposal->updated_at]),
                AiGenProposal::STATUS_REJECTED => $plan->update(['status' => AiGenPlan::STATUS_ABANDONED]),
                AiGenProposal::STATUS_SUPERSEDED => $this->expire($plan, AiGenPlan::EXPIRED_SUPERSEDED),
                default => null,
            };
        }
        $ttl = max(1, (int) config('ai_models.plan.ttl_days', 7));
        if ($plan->isDraft() && $plan->created_at !== null && $plan->created_at->lt(now()->subDays($ttl))) {
            $this->expire($plan, AiGenPlan::EXPIRED_TIMEOUT);
        }
        // 结束了 7 天的计划清掉候选蓝图全文
        if (! $plan->isDraft() && $plan->candidate_json !== null && $plan->updated_at !== null && $plan->updated_at->lt(now()->subDays($ttl))) {
            $plan->update(['candidate_json' => null]);
        }

        return $plan;
    }

    /**
     * @param  Blueprint|null  $candidate  已经试应用好的候选蓝图；null 就现试一次
     */
    private function build(AiGenSession $session, AiGenProposal $proposal, Blueprint $base, ?int $baseRecordId, ?Blueprint $candidate): ?AiGenPlan
    {
        $previous = $this->previousPlan($session, $proposal);
        $resolutions = $this->carriedResolutions($previous);

        $candidate ??= $this->dryRun($session, $proposal, $base);
        $status = match ($proposal->status) {
            AiGenProposal::STATUS_ACCEPTED => AiGenPlan::STATUS_CONFIRMED,
            AiGenProposal::STATUS_REJECTED => AiGenPlan::STATUS_ABANDONED,
            AiGenProposal::STATUS_SUPERSEDED => AiGenPlan::STATUS_EXPIRED,
            default => AiGenPlan::STATUS_DRAFT,
        };
        $reason = $status === AiGenPlan::STATUS_EXPIRED ? AiGenPlan::EXPIRED_SUPERSEDED : null;

        if ($candidate === null) {
            // 在基准上都应用不了：留一份空原型，标过期，客户只能「重新出一版 / 不要了」
            $status = $status === AiGenPlan::STATUS_DRAFT ? AiGenPlan::STATUS_EXPIRED : $status;
            $reason ??= AiGenPlan::EXPIRED_OPS_UNAPPLIABLE;
            $preview = ['headline' => '这版方案和现在的系统对不上了。', 'counts' => ['forms' => 0, 'items' => 0, 'add' => 0, 'change' => 0, 'delete' => 0, 'invalid' => 0],
                'since_previous' => null, 'invalid' => [], 'cards' => [], 'folded_related' => 0, 'links' => [], 'forms' => (object) [], 'order' => [],
                'coverage' => ['blueprint' => 'read', 'unresolved' => [], 'note' => null], 'losses' => [], 'unmet' => []];

            return AiGenPlan::query()->create([
                'company_id' => (int) $session->company_id,
                'session_id' => $session->id,
                'proposal_id' => $proposal->id,
                'version' => (int) $proposal->version,
                'status' => $status,
                'expired_reason' => $reason,
                'base_blueprint_id' => $baseRecordId,
                'base_hash' => self::hashOf($base),
                'preview_json' => $preview,
                'preview_hash' => sha1('empty'),
                'created_by' => $proposal->created_by,
            ]);
        }

        [$refsBefore, $refsAfter, $preview] = $this->compose($session, $proposal, $base, $candidate, $resolutions, $previous);
        $since = $preview['since_previous'];

        return AiGenPlan::query()->create([
            'company_id' => (int) $session->company_id,
            'session_id' => $session->id,
            'proposal_id' => $proposal->id,
            'version' => (int) $proposal->version,
            'status' => $status,
            'expired_reason' => $reason,
            'base_blueprint_id' => $baseRecordId,
            'base_hash' => self::hashOf($base),
            'candidate_json' => json_encode($candidate->toArray(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'refs_before_json' => $refsBefore,
            'refs_after_json' => $refsAfter,
            'preview_json' => $preview,
            'preview_hash' => PlanPreview::hash($preview),
            'since_previous_json' => $since,
            'created_by' => $proposal->created_by,
        ]);
    }

    /** @return array{0: array, 1: array, 2: array} */
    private function compose(AiGenSession $session, AiGenProposal $proposal, Blueprint $base, Blueprint $candidate, array $resolutions, ?AiGenPlan $previous, array $platformEdges = [], array $ownResolutions = []): array
    {
        $refsBefore = ReferenceIndex::of($base);
        if ($platformEdges !== []) {
            $refsBefore = ReferenceIndex::merge($refsBefore, $platformEdges);
        }
        // 新单据的预计填写项按方案的 add_field 先搭出来，只给原型看（试用 S1）
        $candidate = PlannedFields::apply($candidate, $base, is_array($proposal->ops_json) ? $proposal->ops_json : []);
        // 源头删了的带值规则落地后会被清掉：原型照落地后的样子画（试用 S2 / 挪）
        [$candidate, $deadCarries] = PlannedFields::withoutDeadCarries($candidate, $base);
        $refsAfter = ReferenceIndex::of($candidate);
        $published = EditMode::published($session);
        $diff = PlanDiff::compute($base, $candidate, $refsBefore, $refsAfter, $published, $resolutions, $deadCarries);
        $preview = PlanPreview::build($diff, $refsBefore, $refsAfter, $published, $proposal, $ownResolutions);
        if ($previous !== null && is_array($previous->preview_json)) {
            $preview = PlanPreview::withSincePrevious($preview, $previous->preview_json, (int) $previous->version);
        }

        return [$refsBefore, $refsAfter, $preview];
    }

    /**
     * 纯内存试应用：和 ProposalService::accept() 同一条 interpret。
     */
    public function dryRun(AiGenSession $session, AiGenProposal $proposal, Blueprint $base): ?Blueprint
    {
        $ops = is_array($proposal->ops_json) ? $proposal->ops_json : [];
        if ($ops === []) {
            return null;
        }
        $modify = app(ModifyService::class);
        [$catalog, $flowCatalog] = $modify->catalogs($session);
        // 挂 / 摘 AI 小工具才需要工具目录（要问套餐，会连网）；其余不问
        $needsTools = array_intersect(array_map(static fn ($o): string => (string) ($o['op'] ?? ''), $ops), ['bind_ai_tool', 'unbind_ai_tool']) !== [];
        $tools = $needsTools ? $modify->toolsFor($session) : [];
        $out = $modify->interpret($base, ['reply' => '', 'needs_clarification' => false, 'ops' => $ops], $catalog, $flowCatalog, $proposal->selection_json ?? [], $tools);
        if (! $out['validation']->passed() || $out['value'] === null) {
            return null;
        }
        $bp = $out['value']['patched']['blueprint'] ?? null;

        return $bp instanceof Blueprint ? $bp : null;
    }

    // ---------- 读原型 ----------

    /**
     * GET …/preview：读之前懒建、判过期、按当前蓝图重算。
     *
     * @return array{plan: AiGenPlan, data: array<string, mixed>}|null
     */
    public function preview(AiGenSession $session, AiGenProposal $proposal): ?array
    {
        $plan = $this->ensure($session, $proposal);
        if ($plan === null) {
            return null;
        }
        $stale = false;
        if ($plan->isDraft()) {
            $stale = $this->rebase($session, $proposal, $plan)['changed'];
            $plan->refresh();
        }

        return ['plan' => $plan, 'data' => $this->present($session, $proposal, $plan, $stale)];
    }

    /** @return array<string, mixed> */
    public function present(AiGenSession $session, AiGenProposal $proposal, AiGenPlan $plan, bool $stale = false): array
    {
        $preview = is_array($plan->preview_json) ? $plan->preview_json : [];
        // 越权复查 P-1：条数不再并进原型（原型不分人；条数按人只走 /impact）
        if (is_array($plan->platform_refs_json['coverage'] ?? null)) {
            $preview['coverage'] = array_replace($preview['coverage'] ?? [], $plan->platform_refs_json['coverage']);
            $preview['coverage']['note'] = PlanPreview::coverageNote($preview['coverage']);
        }
        $preview = $this->withResolved($preview, $plan);
        $preview['since_previous'] = $plan->since_previous_json ?? ($preview['since_previous'] ?? null);

        return ['plan' => PlanPreview::planSection($plan, $proposal, $preview, EditMode::published($session), $stale)] + $preview;
    }

    /**
     * 重算：当前蓝图和基准不一样时，在当前蓝图上重新试应用。
     *
     * @return array{changed: bool, expired: bool, count: int}
     */
    public function rebase(AiGenSession $session, AiGenProposal $proposal, AiGenPlan $plan): array
    {
        $none = ['changed' => false, 'expired' => false, 'count' => 0];
        $working = $session->working_json;
        if (! $plan->isDraft() || (is_array($working) && $working !== [])) {
            return $none;
        }
        $current = $this->blueprints->latest($session);
        $hash = self::hashOf($current);
        if (hash_equals($plan->base_hash, $hash)) {
            return $none;
        }
        $candidate = $this->dryRun($session, $proposal, $current);
        if ($candidate === null) {
            $this->expire($plan, AiGenPlan::EXPIRED_OPS_UNAPPLIABLE);

            return ['changed' => false, 'expired' => true, 'count' => 0];
        }
        $previous = $this->previousPlan($session, $proposal);
        $platform = is_array($plan->platform_refs_json['edges'] ?? null) ? $plan->platform_refs_json['edges'] : [];
        [$refsBefore, $refsAfter, $preview] = $this->compose($session, $proposal, $current, $candidate, $this->carriedResolutions($previous), $previous, $platform);
        $newHash = PlanPreview::hash($preview);
        $changed = ! hash_equals($plan->preview_hash, $newHash);
        $count = 0;
        if ($changed) {
            $preview = PlanPreview::withChangedSinceView($preview, $plan->preview_json ?? []);
            $count = PlanPreview::changedSinceViewCount($preview);
        }
        $plan->update([
            'base_blueprint_id' => $this->blueprints->latestRecord($session)?->id,
            'base_hash' => $hash,
            'candidate_json' => json_encode($candidate->toArray(), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            'refs_before_json' => $refsBefore,
            'refs_after_json' => $refsAfter,
            'preview_json' => $preview,
            'preview_hash' => $newHash,
            'preview_version' => $changed ? $plan->preview_version + 1 : $plan->preview_version,
            'impact_json' => null,
        ]);
        Log::info('ai.plan.rebased', ['plan_id' => $plan->id, 'changed' => $changed, 'count' => $count]);

        return ['changed' => $changed, 'expired' => false, 'count' => $count];
    }

    // ---------- 动作 ----------

    /**
     * D3-3：ProposalService::accept() 在试应用之后、ChangeGuard 之前调。过渡期由 ChatController::accept 先调。
     * 返回 null = 放行；否则返回与 accept() 失败分支同形的数组（已落一条回复消息）。
     *
     * @return array<string, mixed>|null
     */
    public function blockAccept(AiGenProposal $proposal, ?string $previewHash = null): ?array
    {
        $session = $proposal->session;
        if ($session === null) {
            return null;
        }
        $plan = $this->ensure($session, $proposal);
        if ($plan === null) {
            // 计划行存在、但企业或会话对不上（脏数据）：按契约 S4 一律 404，不退回老逻辑放行（越权复查 P-4）
            if (EditMode::enabled() && ! self::isConfirmCard($proposal) && (int) $proposal->session_id === (int) $session->id
                && AiGenPlan::query()->where('proposal_id', $proposal->id)->exists()) {
                Log::warning('ai.plan.accept_owner_mismatch', ['session_id' => $session->id, 'proposal_id' => $proposal->id]);

                throw \App\Http\Controllers\PlanController::notFound();
            }

            return null;
        }
        $rebased = $plan->isDraft() ? $this->rebase($session, $proposal, $plan) : ['changed' => false, 'count' => 0];
        $plan->refresh();
        // 复测 N5：重画发生在之前读原型时，这里就按原型上标出来的项数说，和前端闪的一样多
        $count = $rebased['changed'] ? (int) $rebased['count'] : PlanPreview::changedSinceViewCount(is_array($plan->preview_json) ? $plan->preview_json : []);
        $block = PlanGuard::check($plan, $previewHash, $rebased['changed'], $count);
        if ($block === null) {
            return null;
        }
        Log::info('ai.plan.accept_blocked', ['plan_id' => $plan->id, 'code' => $block['code']]);
        $reply = $block['message'];
        $message = $this->sessions->recordMessage($session, $session->stage, 'system', $reply);
        $message->update(['proposal_id' => $proposal->id]);
        $this->tagMessage($message);

        return [
            'proposal' => $proposal->fresh(),
            'record' => null,
            'reply' => $reply,
            'ops' => $proposal->ops_json ?? [],
            'notes' => [],
            'resume_stage' => null,
            'rejected' => [array_filter([
                'code' => $block['code'],
                'message' => $block['message'],
                'severity' => 'error',
                'focus_form' => $block['focus_form'] ?? null,
                'preview_hash' => $block['preview_hash'] ?? null,
            ], static fn ($v): bool => $v !== null)],
            'focus_form' => $block['focus_form'] ?? null,
            'preview_hash' => $block['preview_hash'] ?? null,
        ];
    }

    /**
     * D3-4：ExecutionReport::build() 之后、commit 之前。把「和原型对账」插进回复、写进 audit.plan。
     *
     * @param  array{reply: string, audit: array}  $report
     * @return array{reply: string, audit: array}
     */
    public function reconcile(AiGenProposal $proposal, Blueprint $current, Blueprint $after, mixed $diff, array $report): array
    {
        $session = $proposal->session;
        $plan = $session !== null && EditMode::enabled() ? $this->find($session, $proposal) : null;
        if ($plan === null || ! is_array($plan->preview_json)) {
            return $report;
        }
        $result = PlanReconciler::reconcile($plan->id, $plan->preview_json, $current, $after, EditMode::published($session));
        // 复测 F10：方案卡承诺核对出的「没做到」也进对账：有一条对不上，对账段就不打勾、不说「都改好了」
        $broken = array_values(array_filter(is_array($report['audit']['promises_unmet'] ?? null) ? $report['audit']['promises_unmet'] : [], 'is_string'));
        if ($broken !== []) {
            $result['audit']['promises_unmet'] = $broken;
        }
        // 复测 F11 · 原则②：出卡时存进原型「做不到」清单的「X 这条落不了地 / 不会生效」，同意后一律以最终核对（Verdict）为准：
        // 原型清单里讲方案条目的那几句全拿掉，真没做到的已经在 promises_unmet 里（同一句话），不再出现前后两种说法
        $titles = array_values(array_filter(array_map(static fn ($i): string => is_array($i) ? \App\Domain\Generation\Modify\Verdict::title($i) : '', is_array($proposal->plan_json['items'] ?? null) ? $proposal->plan_json['items'] : [])));
        if (is_array($result['audit']['unmet'] ?? null)) {
            $result['audit']['unmet'] = array_values(array_filter($result['audit']['unmet'], static fn ($l): bool => \App\Domain\Generation\Modify\Verdict::itemOf((string) $l, $titles) === null
                && ! str_contains((string) $l, '这条按现在的做法落不了地') && ! str_contains((string) $l, '这条同意后也不会生效')));
        }
        // 复测 F12（HK12 一般 5）：对账段说「还有 1 件」，「没做到的」和状态行却是 2 处——件数以回复里最终那份「没做到的」为准（一个出处）
        $final = array_values(array_filter(is_array($report['audit']['unmet'] ?? null) ? $report['audit']['unmet'] : [], 'is_string'));
        // 复测 F24（HK24 · H24-S3）：原型里出卡时记下的「这次还没配上自动生成」，最终那份「没做到的」（以 Verdict 为准）里没有，就是同意后已经配上了，不再说
        $own = array_values(array_filter(is_array($result['audit']['unmet'] ?? null) ? $result['audit']['unmet'] : [], static fn ($l): bool => is_string($l)
            && (in_array($l, $final, true) || (! str_starts_with($l, '定时统计：') && ! str_contains($l, '这次还没配上自动生成')))));
        $result['audit']['unmet'] = array_values(array_unique([...$final, ...$own]));
        // 「没做到的」已经在回复里说过的，对账段只指过去，不重复一遍
        $text = PlanReconciler::text($result['audit'], EditMode::published($session), (string) $report['reply']);
        $report['reply'] = PlanReconciler::insertInto((string) $report['reply'], $text);
        $report['audit']['plan'] = $result['audit'];
        // 复测 F11 · 原则②：对账段里没对上的那几处，流水线检查完那句话（recheckText 读 audit.unmet）也要说，不能再说「对上了」
        foreach ($result['audit']['by_form'] ?? [] as $f) {
            foreach ((array) ($f['missing'] ?? []) as $m) {
                $line = (string) ($f['name'] ?? '').'：'.(string) ($m['text'] ?? '');
                if (trim((string) ($m['text'] ?? '')) !== '' && ! in_array($line, $report['audit']['unmet'] ?? [], true)) {
                    $report['audit']['unmet'][] = $line;
                }
            }
        }
        foreach ((array) ($result['audit']['unmet'] ?? []) as $l) {
            if (is_string($l) && ! in_array($l, $report['audit']['unmet'] ?? [], true)) {
                $report['audit']['unmet'][] = $l;
            }
        }
        $plan->update(['reconcile_json' => $result['audit']]);

        return $report;
    }

    /** D3-4：落版本成功之后。过渡期由 ChatController::accept 在成功后调 */
    public function confirm(AiGenProposal $proposal, ?AiGenBlueprint $record, ?int $userId = null): void
    {
        $session = $proposal->session;
        $plan = $session !== null ? $this->find($session, $proposal) : null;
        if ($plan === null || $plan->status === AiGenPlan::STATUS_CONFIRMED) {
            return;
        }
        $update = ['status' => AiGenPlan::STATUS_CONFIRMED, 'applied_blueprint_id' => $record?->id, 'confirmed_by' => $userId, 'confirmed_at' => now()];
        // D3-4 没接时补算对账结果（只存，不改回复）
        if ($plan->reconcile_json === null && $record !== null && $plan->base_blueprint_id !== null) {
            $base = AiGenBlueprint::query()->where('session_id', $session->id)->whereKey($plan->base_blueprint_id)->first();
            if ($base !== null && is_array($plan->preview_json)) {
                $update['reconcile_json'] = PlanReconciler::reconcile($plan->id, $plan->preview_json, Blueprint::fromArray($base->blueprint_json), Blueprint::fromArray($record->blueprint_json), EditMode::published($session))['audit'];
            }
        }
        $plan->update($update);
        Log::info('ai.plan.confirmed', ['plan_id' => $plan->id, 'blueprint_id' => $record?->id]);
    }

    /** D3-5：reject() 里调 */
    public function abandon(AiGenProposal $proposal): void
    {
        $session = $proposal->session;
        $plan = $session !== null ? $this->find($session, $proposal) : null;
        if ($plan !== null && $plan->isDraft()) {
            $plan->update(['status' => AiGenPlan::STATUS_ABANDONED]);
            Log::info('ai.plan.abandoned', ['plan_id' => $plan->id]);
        }
    }

    /**
     * 处理会失效项：校验并记下选择，返回要走 refine 的那句固定的话（同步调用、老入口用）。
     * 走回合时用 resolveSentence() 先校验，回合真开起来再 recordResolution()；回合失败用 forgetResolution() 撤销（越权复查 P-3）。
     *
     * @return string|null null = item_id / choice 不合法（控制器回 422）
     */
    public function resolve(AiGenSession $session, AiGenProposal $proposal, string $itemId, string $choice, ?int $userId): ?string
    {
        $sentence = $this->resolveSentence($session, $proposal, $itemId, $choice);
        if ($sentence !== null) {
            $this->recordResolution($session, $proposal, $itemId, $choice, $userId);
        }

        return $sentence;
    }

    /** 记下这一项选了哪个办法（下一版计划会继承）。已记过的不覆盖 */
    public function recordResolution(AiGenSession $session, AiGenProposal $proposal, string $itemId, string $choice, ?int $userId): void
    {
        $plan = $this->find($session, $proposal);
        if ($plan === null) {
            return;
        }
        $done = is_array($plan->resolutions_json) ? $plan->resolutions_json : [];
        if (isset($done[$itemId])) {
            return;
        }
        $done[$itemId] = ['item_id' => $itemId, 'choice' => $choice, 'at' => now()->toIso8601String(), 'by' => $userId];
        $plan->update(['resolutions_json' => $done]);
    }

    /** 回合失败 / 没出新版：撤掉这次选择，用户可以重选 */
    public function forgetResolution(AiGenSession $session, AiGenProposal $proposal, string $itemId): void
    {
        $plan = $this->find($session, $proposal);
        $done = is_array($plan?->resolutions_json) ? $plan->resolutions_json : [];
        if ($plan === null || ! isset($done[$itemId])) {
            return;
        }
        unset($done[$itemId]);
        $plan->update(['resolutions_json' => $done === [] ? null : $done]);
        Log::info('ai.plan.resolve_rolled_back', ['plan_id' => $plan->id]);
    }

    /**
     * 只校验、拼句子，不写库。
     *
     * @return string|null null = item_id / choice 不合法
     */
    public function resolveSentence(AiGenSession $session, AiGenProposal $proposal, string $itemId, string $choice): ?string
    {
        $plan = $this->ensure($session, $proposal);
        if ($plan === null || ! $plan->isDraft()) {
            return null;
        }
        $item = null;
        foreach ($plan->preview_json['invalid'] ?? [] as $i) {
            if (($i['id'] ?? null) === $itemId) {
                $item = $i;
            }
        }
        $done = is_array($plan->resolutions_json) ? $plan->resolutions_json : [];
        if ($item === null || isset($done[$itemId]) || ! in_array($choice, array_column($item['options'] ?? [], 'key'), true)) {
            return null;
        }
        $names = static fn (string $k): string => (string) ($plan->preview_json['forms'][$k]['name'] ?? $plan->refs_before_json['forms'][$k]['name'] ?? '');
        return ResolveSentences::for($item, $choice, $names);
    }

    /** refine 带 form_key：必须是本计划 forms 里的 key；返回单据名，不合法返回 null */
    public function formName(AiGenSession $session, AiGenProposal $proposal, string $formKey): ?string
    {
        $plan = $this->ensure($session, $proposal);
        $forms = is_array($plan?->preview_json['forms'] ?? null) ? $plan->preview_json['forms'] : [];

        return isset($forms[$formKey]) ? (string) $forms[$formKey]['name'] : null;
    }

    /**
     * GET …/impact：数据条数 + 平台读回。连网，慢；结果 60 秒缓存。
     *
     * @return array<string, mixed>|null
     */
    public function impact(AiGenSession $session, AiGenProposal $proposal, int $userId): ?array
    {
        $plan = $this->ensure($session, $proposal);
        if ($plan === null) {
            return null;
        }
        $impact = app(DataImpact::class)->fetch($session, $plan, $userId);
        $platform = app(PlatformRefs::class)->fetch($session, $plan, $userId);

        // 读回多出会失效项：并进计划，同样阻断「就这样做」
        $invalidAdded = [];
        if ($platform['fresh'] && $platform['edges'] !== [] && $plan->isDraft()) {
            $candidate = $plan->candidate();
            $base = AiGenBlueprint::query()->where('session_id', $session->id)->whereKey((int) $plan->base_blueprint_id)->first();
            if ($candidate !== null && $base !== null) {
                $before = array_column($plan->preview_json['invalid'] ?? [], 'id');
                $previous = $this->previousPlan($session, $proposal);
                [$refsBefore, , $preview] = $this->compose($session, $proposal, Blueprint::fromArray($base->blueprint_json), Blueprint::fromArray($candidate),
                    $this->carriedResolutions($previous), $previous, $platform['edges'], is_array($plan->resolutions_json) ? $plan->resolutions_json : []);
                $added = array_values(array_filter($preview['invalid'], static fn (array $i): bool => ! in_array($i['id'], $before, true)));
                if ($added !== []) {
                    $plan->update(['refs_before_json' => $refsBefore, 'preview_json' => $preview, 'preview_hash' => PlanPreview::hash($preview)]);
                    $invalidAdded = $added;
                }
            }
        }
        $plan->refresh();

        return [
            'plan_id' => $plan->id,
            'preview_hash' => $plan->preview_hash,
            'fetched_at' => $impact['fetched_at'],
            'records' => $impact['records'],
            'items' => $impact['items'],
            'flows' => $impact['flows'],
            'platform' => [
                // R2：平台上手工配的单据生成规则读没读到（PlatformRefs::docRules）
                'coverage' => ['platform_forms' => $platform['coverage'], 'doc_rules' => (string) ($plan->platform_refs_json['coverage']['doc_rules'] ?? 'not_checked')],
                'edges_added' => count($platform['edges']),
                'invalid_added' => $invalidAdded,
            ],
            'can_accept' => $plan->isDraft() && ($plan->preview_json['invalid'] ?? []) === [],
        ];
    }

    // ---------- 给方案卡、提示词 ----------

    /**
     * proposal.plan：方案卡「按单据分组」用的摘要。没有计划返回 null。
     *
     * @return array<string, mixed>|null
     */
    public function summary(AiGenProposal $proposal): ?array
    {
        $session = $proposal->session;
        if ($session === null) {
            return null;
        }
        $plan = $this->ensure($session, $proposal);
        if ($plan === null) {
            return null;
        }
        $data = $this->present($session, $proposal, $plan);
        $groups = [];
        foreach ($data['cards'] ?? [] as $card) {
            if ($card['related_only']) {
                continue;
            }
            $items = [];
            foreach (PlanPreview::flatFields($data['forms'][$card['form']]['fields'] ?? []) as $f) {
                if ($f['status'] !== 'same' && isset($f['text'])) {
                    $items[] = ['status' => $f['status'], 'text' => $f['text']];
                }
            }
            if ($items === []) {
                foreach ($card['lines'] as $line) {
                    $items[] = ['status' => 'change', 'text' => $line];
                }
            }
            $groups[] = ['form' => $card['form'], 'name' => $card['name'], 'is_new' => $card['is_new'], 'related_only' => false,
                'changed_since_previous' => $card['changed_since_previous'], 'items' => $items];
        }

        return [
            'id' => $plan->id,
            'status' => $plan->status,
            'version' => $plan->version,
            'preview_hash' => $plan->preview_hash,
            'headline' => $data['headline'] ?? '',
            'groups' => $groups,
            'counts' => $data['counts'] ?? [],
            'invalid_count' => count($data['invalid'] ?? []),
            'invalid' => array_map(static fn (array $i): array => array_intersect_key($i, array_flip(['id', 'form', 'label', 'text', 'options', 'resolved'])), $data['invalid'] ?? []),
            'losses' => $data['losses'] ?? [],
            'can_accept' => $data['plan']['can_accept'],
            'blocked_by' => $data['plan']['blocked_by'],
            'since_previous_summary' => $data['since_previous']['summary'] ?? null,
            'coverage_note' => $data['coverage']['note'] ?? null,
        ];
    }

    /**
     * 写进 ProposalPrompt 的「谁用了谁」：让模型知道删了源头谁会受影响。只列跨单据和会失效类的关系。
     */
    public function referenceText(Blueprint $current): string
    {
        $index = ReferenceIndex::of($current);
        $lines = [];
        foreach ($index['edges'] as $e) {
            if (($e['cross_form'] ?? false) || in_array($e['kind'], ['formula', 'approval_member', 'approval_condition'], true)) {
                $lines[] = '- '.$e['label'];
            }
            if (count($lines) >= 60) {
                break;
            }
        }

        return $lines === [] ? '' : implode("\n", array_values(array_unique($lines)));
    }

    // ---------- 消息打标 ----------

    /** 没有回合的写消息（同步接口）：补写 edit_mode */
    public function tagMessage(\App\Models\AiGenMessage $message): void
    {
        $session = $message->session;
        $mode = $session !== null ? EditMode::tag($session) : null;
        if ($mode !== null && $message->edit_mode === null && $message->role !== 'user') {
            $message->update(['edit_mode' => $mode]);
        }
    }

    // ---------- 内部 ----------

    public function find(AiGenSession $session, AiGenProposal $proposal): ?AiGenPlan
    {
        return AiGenPlan::query()
            ->where('company_id', (int) $session->company_id)
            ->where('session_id', $session->id)
            ->where('proposal_id', $proposal->id)
            ->first();
    }

    private function previousPlan(AiGenSession $session, AiGenProposal $proposal): ?AiGenPlan
    {
        if ((int) $proposal->version <= 1) {
            return null;
        }
        $prev = AiGenProposal::query()
            ->where('session_id', $session->id)
            ->where('version', (int) $proposal->version - 1)
            ->where('id', '<', $proposal->id)
            ->orderByDesc('id')
            ->first();
        if ($prev === null) {
            return null;
        }

        return $this->find($session, $prev) ?? $this->ensure($session, $prev);
    }

    /** 上一版（及更早）选过的处理办法：item_id → choice @return array<string, string> */
    private function carriedResolutions(?AiGenPlan $previous): array
    {
        $out = [];
        foreach (is_array($previous?->resolutions_json) ? $previous->resolutions_json : [] as $id => $r) {
            $out[(string) $id] = (string) ($r['choice'] ?? '');
        }

        return $out;
    }

    /** 本计划自己的 resolved 标记 */
    private function withResolved(array $preview, AiGenPlan $plan): array
    {
        $done = is_array($plan->resolutions_json) ? $plan->resolutions_json : [];
        foreach ($preview['invalid'] ?? [] as $i => $item) {
            $r = $done[$item['id']] ?? null;
            $preview['invalid'][$i]['resolved'] = is_array($r) ? ['choice' => (string) $r['choice'], 'at' => $r['at'] ?? null] : null;
        }

        return $preview;
    }

    private function expireOthers(AiGenSession $session, AiGenProposal $proposal): void
    {
        AiGenPlan::query()
            ->where('company_id', (int) $session->company_id)
            ->where('session_id', $session->id)
            ->where('status', AiGenPlan::STATUS_DRAFT)
            ->where('proposal_id', '!=', $proposal->id)
            ->update(['status' => AiGenPlan::STATUS_EXPIRED, 'expired_reason' => AiGenPlan::EXPIRED_SUPERSEDED]);
    }

    private function expire(AiGenPlan $plan, string $reason): void
    {
        $plan->update(['status' => AiGenPlan::STATUS_EXPIRED, 'expired_reason' => $reason]);
        Log::info('ai.plan.expired', ['plan_id' => $plan->id, 'reason' => $reason]);
    }

    public static function isConfirmCard(AiGenProposal $proposal): bool
    {
        return ($proposal->analysis_json['kind'] ?? 'plan') === 'confirm_destructive';
    }

    public static function hashOf(Blueprint $bp): string
    {
        return sha1(PlanDiff::canon($bp->toArray()));
    }
}
