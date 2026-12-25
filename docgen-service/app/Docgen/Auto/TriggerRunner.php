<?php

namespace App\Docgen\Auto;

use App\Docgen\Generate\JobRunner;
use App\Docgen\Generate\JobStarter;
use App\Docgen\Generate\Planner;
use App\Docgen\Notify\DocgenNotifier; // jdy2-g7: notify
use App\Docgen\Notify\RuleNotifier;
use App\Docgen\Platform\PlatformUnavailable;
use App\Docgen\Rules\RuleConfig;
use App\Docgen\Tenancy\CompanyContext;
use App\Models\DgJob;
use App\Models\DgJobItem;
use App\Models\DgLink;
use App\Models\DgRule;
use App\Models\DgTrigger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 自动生成的第二步：把 dg_triggers 里等处理的一条一条看——该不该生成、生成哪几张——该生成的排成生成任务。
 * 真正建单还是 JobRunner 做，和手工生成走同一条路（防重复键、关系、失败重试都一样）。
 *
 * 一条触发的结局：
 *   queued   排了任务（任务做完以后 JobRunner::settle 把它改成 done 或 failed）
 *   skipped  不用生成：不满足生成条件、已经生成过、规则停用了
 *   failed   没成，要人看：必须有值的字段空着、不知道以谁的名义、来源单据删了、连续生成层数到上限……
 *            规则列表的「最近的自动生成」里看得到原因，改好以后可以点重试
 *   pending  暂时问不到平台：过 auto_retry_seconds 再试，试 auto_max_tries 次还不行就记成 failed
 *
 * 中途断了不会多生成：认领以后 worker 没了，过一会儿会被重新认领；任务的防重复凭证是「触发号 + 第几次重试」，
 * 重做时拿到的是上回排好的那个任务。
 */
class TriggerRunner
{
    public function __construct(
        private readonly CompanyContext $context,
        private readonly Planner $planner,
        private readonly JobStarter $starter,
        private readonly RuleNotifier $notifier,
        private readonly PlanGate $plan,
    ) {}

    private int $streak = 0;

    /**
     * 认领一条等处理的触发：审批触发的先来，「表单提交后」的排在后面；同一类里企业之间轮流。
     * 【跨企业】只取触发号和企业号，取到以后立刻进入那家企业的上下文（run）。
     */
    public function claim(): ?DgTrigger
    {
        $before = now()->subSeconds((int) config('docgen.auto_retry_seconds'));
        $ready = static fn ($q) => $q->where('status', DgTrigger::STATUS_PENDING)
            ->where(static fn ($w) => $w->whereNull('locked_at')->orWhere('locked_at', '<', $before));
        $kinds = [DgTrigger::KIND_FLOW];
        if (Automation::running()) {
            // 总开关关着、暂停、或没对这家企业开：「表单提交后」的先放着不处理
            $this->streak >= Turns::YIELD_AFTER ? array_unshift($kinds, DgTrigger::KIND_SUBMITTED) : $kinds[] = DgTrigger::KIND_SUBMITTED;
        }
        $only = Automation::companies();
        foreach ($kinds as $kind) {
            for ($try = 0; $try < 5; $try++) {
                $next = Turns::next($ready(DgTrigger::acrossCompanies())->where('kind', $kind)
                    ->when($kind === DgTrigger::KIND_SUBMITTED && $only !== [], static fn ($q) => $q->whereIn('company_id', $only)), 'trigger:'.$kind);
                if ($next === null) {
                    break;
                }
                // 条件更新：几个 worker 看中同一条，只有一个改得到，别的换下一条
                if ($ready(DgTrigger::acrossCompanies()->whereKey($next->id))->update(['locked_at' => now(), 'updated_at' => now()]) === 1) {
                    $this->streak = $kind === DgTrigger::KIND_FLOW ? $this->streak + 1 : 0;

                    return DgTrigger::acrossCompanies()->whereKey($next->id)->first();
                }
            }
        }

        return null;
    }

    /**
     * 补收尾：任务已经做完、触发还停在「排队中」的（刚做完那一刻进程断了，或两个 worker 前后脚）。
     * 把结果记回去、该发的通知补上；单据不会再生成，通知按键去重，补几次都只收到一条。
     * 【跨企业】只取触发号、企业号、任务号。
     */
    public function settleLost(int $limit = 20): int
    {
        $lost = DgTrigger::acrossCompanies()->from('dg_triggers as t')->join('dg_jobs as j', 'j.id', '=', 't.job_id')
            ->where('t.status', DgTrigger::STATUS_QUEUED)->whereColumn('j.company_id', 't.company_id')
            ->whereIn('j.status', [DgJob::STATUS_DONE, DgJob::STATUS_PARTIAL, DgJob::STATUS_FAILED])
            // 刚做完的留给正在收尾的那个进程
            ->where(static fn ($q) => $q->whereNull('j.finished_at')->orWhere('j.finished_at', '<', now()->subSeconds(60)))
            ->orderBy('t.id')->limit($limit)->get(['t.id', 't.company_id', 't.job_id']);
        foreach ($lost as $row) {
            $this->context->run((int) $row->company_id, function () use ($row): void {
                try {
                    if (($job = DgJob::query()->find($row->job_id)) !== null && $job->isFinished()) {
                        DocgenNotifier::jobFinished($job);
                        self::jobSettled($job);
                    }
                } catch (Throwable $e) {
                    Log::error('docgen.auto.settle_failed', ['company_id' => (int) $row->company_id, 'trigger_id' => (int) $row->id, 'error' => class_basename($e)]);
                }
            });
        }

        return $lost->count();
    }

    public function run(DgTrigger $trigger): void
    {
        $this->context->run((int) $trigger->company_id, function () use ($trigger): void {
            try {
                $this->process($trigger);
            } catch (PlatformUnavailable|ConnectionException) {
                $this->later($trigger, PlatformUnavailable::MESSAGE.'，稍后再试');
            } catch (Throwable $e) {
                // 异常原文里可能带着单据内容（数据库报错会带出值），只记类型和位置
                Log::error('docgen.auto.trigger_crashed', ['company_id' => $trigger->company_id, 'trigger_id' => $trigger->id,
                    'error' => $e::class, 'code' => (string) $e->getCode(), 'at' => basename($e->getFile()).':'.$e->getLine()]);
                $this->later($trigger, '处理时出错，稍后再试');
            }
        });
    }

    private function process(DgTrigger $trigger): void
    {
        if ($trigger->stage === DgTrigger::STAGE_NOTIFY) {
            $this->notify($trigger);

            return;
        }
        $submitted = $trigger->kind === DgTrigger::KIND_SUBMITTED;
        // 上回已经排好任务、没来得及记下来就断了：接上
        $job = DgJob::query()->where('run_token', $trigger->runToken())->first();
        if ($job !== null) {
            $this->attach($trigger, $job);

            return;
        }

        $rule = DgRule::query()->find($trigger->rule_id);
        if ($rule === null) {
            $this->finish($trigger, DgTrigger::STATUS_SKIPPED, '规则已经删除，没有生成');

            return;
        }

        // jdy2-close: trigger —— 关着的系统：该生成单据的记没成，恢复以后可以点重试；只发通知的不补发
        if (($shut = app(\App\Docgen\Platform\ShutSystems::class)->why((int) $rule->updated_by, [(int) $rule->source_system_id => '来源', (int) $rule->target_system_id => '目标'])) !== null) {
            $retry = $shut['state'] === 'closed' && RuleConfig::generates($rule->config) && $rule->status === DgRule::STATUS_ENABLED;
            $this->finish($trigger, $retry ? DgTrigger::STATUS_FAILED : DgTrigger::STATUS_SKIPPED, $shut['message'].($retry ? '；恢复该系统以后可以点重试' : ''));

            return;
        }

        if (\App\Release\CompanyFrozen::why((int) $trigger->company_id) !== null) { // jdy2-freeze: trigger —— 不补做
            $this->finish($trigger, DgTrigger::STATUS_SKIPPED, '企业已冻结，没有生成');

            return;
        }

        // 连续自动生成的层数上限：几条规则来回生成（带条件的回头路）时兜底
        $max = (int) config($submitted ? 'docgen.submit_max_depth' : 'docgen.auto_max_depth');
        if ($submitted) {
            if ($rule->status !== DgRule::STATUS_ENABLED || ! RuleConfig::onSubmit($rule->config)) {
                $this->finish($trigger, DgTrigger::STATUS_SKIPPED, '规则已经停用或改了触发时机，没有执行');

                return;
            }
            if (($why = $this->plan->stopped((int) $trigger->company_id, $rule)) !== null) {
                // 只发通知的：过了时候再通知没有意义，续费后不补发，也不用提醒；要生成单据的记没成，续费后可以重试
                RuleConfig::generates($rule->config)
                    ? $this->finish($trigger, DgTrigger::STATUS_FAILED, $why.'。续费以后，新提交的单子会照常执行；停着期间没生成的，可以在执行记录里点重试', DgTrigger::CODE_PLAN_EXPIRED)
                    : $this->finish($trigger, DgTrigger::STATUS_SKIPPED, $why.'。续费以后，新提交的单子会照常通知；停着期间的不补发', DgTrigger::CODE_PLAN_EXPIRED);

                return;
            }
            // 别的规则生成的单子：关系要等那边收尾才记下来，没记下来之前数不出是第几层，等一等
            if ($trigger->source === 'docgen' && ! DgLink::query()->where('dst_system_id', $trigger->source_system_id)
                ->where('dst_column_id', $trigger->source_column_id)->where('dst_record_id', $trigger->source_record_id)->exists()) {
                $this->later($trigger, '还查不到这张单是由哪张单生成的');

                return;
            }
        }
        if ($this->depth((int) $trigger->source_system_id, (int) $trigger->source_column_id, (string) $trigger->source_record_id, $max) >= $max) {
            $this->finish($trigger, DgTrigger::STATUS_FAILED, "这张单据已经是连续生成的第 {$max} 层，为防止几条规则来回生成，自动生成停在这里；".self::byHand($rule), DgTrigger::CODE_DEPTH_LIMIT);

            return;
        }
        $root = RootCap::rootOf($trigger);
        if ($root !== $trigger->root_key) {
            $trigger->forceFill(['root_key' => $root])->save();
        }
        $this->rememberOwner($rule);
        if (! RuleConfig::generates($rule->config)) {
            $this->notify($trigger, $rule);

            return;
        }

        $finisher = (int) ($trigger->finisher_id ?? 0);
        $plan = $this->planner->planAuto($rule, (string) $trigger->source_record_id, $finisher > 0 ? $finisher : null,
            $submitted ? $trigger->ended_at : null);   // 提交触发的，「生成时的时间」按提交那一刻算：排队、暂停、跨过零点都不影响
        if ($plan['title'] !== '') {
            $trigger->record_title = mb_substr($plan['title'], 0, 60);
        }
        // 审计：这一步以系统身份读了来源单据（不按某个人的数据范围），请求挂在规则最后修改人名下
        AutoAudit::write('auto_read', [
            'company_id' => (int) $trigger->company_id,
            'trigger_id' => (int) $trigger->id,
            'rule_id' => (int) $rule->id,
            'rule_updated_by' => (int) $rule->updated_by,
            'read_as' => 'system',
            'request_user_id' => (int) $rule->updated_by,
            'source_system_id' => (int) $rule->source_system_id,
            'source_column_id' => (int) $rule->source_column_id,
            'source_record_id' => (string) $trigger->source_record_id,
            'target_system_id' => (int) $rule->target_system_id,
            'target_column_id' => (int) $rule->target_column_id,
            'outcome' => (string) $plan['outcome'],
            'planned_items' => count($plan['items']),
        ]);
        switch ($plan['outcome']) {
            case Planner::SKIP:
                if ($submitted && $plan['already'] && RuleConfig::notify($rule->config)['enabled']) {
                    // 单据上回已经生成好了（重试）：接着把通知发掉
                    $this->notify($trigger, $rule);

                    return;
                }
                $this->finish($trigger, DgTrigger::STATUS_SKIPPED, $plan['message']);

                return;
            case Planner::FAIL:
                $this->finish($trigger, DgTrigger::STATUS_FAILED, $plan['message']);

                return;
            case Planner::LATER:
                $this->later($trigger, $plan['message']);

                return;
        }

        if ($root !== null && ($used = RootCap::reserve($trigger, $root, count($plan['items']))) !== null) {
            $limit = RootCap::limit($root);
            $this->finish($trigger, DgTrigger::STATUS_FAILED, (RootCap::isBatch($root) ? '同一批生成的单子，后面连锁自动生成的单据合计' : '同一张最初的单子，连锁自动生成的单据')."最多 {$limit} 张；已经有 {$used} 张，这一步还要 ".count($plan['items'])
                .' 张，超过了，停在这里没有生成。请检查是不是几条规则在互相触发；'.self::byHand($rule), DgTrigger::CODE_ROOT_LIMIT);

            return;
        }

        try {
            $started = $this->starter->start($rule, $plan['items'], $trigger->runToken(), 0, DgJob::TRIGGER_AUTO);
        } catch (\App\Support\Billing\BillingDenied $e) {
            // 套餐：billing 一时不可用（批量）→ 过一会儿再试；功能没开 / 份数用完 → 这次不生成，原因写明
            if ($e->status === 503) {
                $this->later($trigger, '计费服务暂时不可用，稍后再试');
            } else {
                $this->finish($trigger, DgTrigger::STATUS_FAILED, '套餐限制：'.$e->getMessage());
            }

            return;
        }
        if ($started['job'] === null) {
            // 算完到排任务之间被别的任务抢先了，或者规则刚被改过：下一轮重新算
            $this->later($trigger, $started['message']);

            return;
        }
        $this->attach($trigger, $started['job']);
    }

    /** 趁配规则的人还在，记下他叫什么：人被移出企业以后就查不到名字了，提醒里要写清是谁 */
    private function rememberOwner(DgRule $rule): void
    {
        if ((string) $rule->owner_name === '' && ($name = $this->notifier->ownerName($rule)) !== '') {
            $rule->forceFill(['owner_name' => mb_substr($name, 0, 60)])->saveQuietly();
        }
    }

    /** 到了上限以后怎么手工补：没开手工生成的规则，列表上没有「生成单据」按钮，要先勾上 */
    private static function byHand(DgRule $rule): string
    {
        return '确实需要的话，'.(($rule->config['manual']['enabled'] ?? true) ? '' : '先在这条规则里勾上「也允许成员自己点生成单据」并保存，再')
            .'到来源表单的列表里勾选这张单，点「生成单据」';
    }

    /** 这条触发对上了一个生成任务：任务已经做完就直接记结果，没做完记成 queued 等它 */
    private function attach(DgTrigger $trigger, DgJob $job): void
    {
        $trigger->job_id = (int) $job->id;
        if ($job->isFinished()) {
            [$status, $reason] = self::outcomeOf($job);
            if ($status === DgTrigger::STATUS_DONE && self::mustNotify($trigger, $job)) {
                $this->notify($trigger);

                return;
            }
            $this->finish($trigger, $status, $reason);

            return;
        }
        $this->finish($trigger, DgTrigger::STATUS_QUEUED, null);
        // 写回之前任务可能刚好被另一个 worker 做完了，它那时还找不到这条触发：再看一眼，做完了就在这里收尾
        $job->refresh();
        if ($job->isFinished() && DgTrigger::query()->whereKey($trigger->id)->value('status') === DgTrigger::STATUS_QUEUED) {
            self::jobSettled($job);
        }
    }

    /**
     * 发通知那一步。只发通知的规则直接到这里；要生成单据的，单据都生成好了才到。
     * 先把 stage 记成 notify：中途断了重来、人点重试，都从这里接着做，不会再生成一遍。
     */
    private function notify(DgTrigger $trigger, ?DgRule $rule = null): void
    {
        $rule ??= DgRule::query()->find($trigger->rule_id);
        $made = $trigger->job_id !== null || ($rule !== null && RuleConfig::generates($rule->config));
        $prefix = $made ? '单据已经生成；' : '';
        if ($rule === null || $rule->status !== DgRule::STATUS_ENABLED || ! RuleConfig::onSubmit($rule->config) || ! RuleConfig::notify($rule->config)['enabled']) {
            $trigger->notify_status = 'skipped';
            $this->finish($trigger, $made ? DgTrigger::STATUS_DONE : DgTrigger::STATUS_SKIPPED, $prefix.'规则已经停用、删除或关掉了通知，没有发通知');

            return;
        }
        // jdy2-close: notify —— 单据已经生成、通知还没发时系统关了：不发，也不补发
        if (($shut = app(\App\Docgen\Platform\ShutSystems::class)->why((int) $rule->updated_by, [(int) $rule->source_system_id => '来源', (int) $rule->target_system_id => '目标'])) !== null) {
            $trigger->notify_status = 'skipped';
            $this->finish($trigger, $made ? DgTrigger::STATUS_DONE : DgTrigger::STATUS_SKIPPED, $prefix.$shut['message']);

            return;
        }
        if (\App\Release\CompanyFrozen::why((int) $trigger->company_id) !== null) { // jdy2-freeze: notify
            $trigger->notify_status = 'skipped';
            $this->finish($trigger, $made ? DgTrigger::STATUS_DONE : DgTrigger::STATUS_SKIPPED, $prefix.'企业已冻结，没有发通知');

            return;
        }
        $trigger->forceFill(['stage' => DgTrigger::STAGE_NOTIFY, 'notify_status' => 'pending', 'locked_at' => now()])->save();

        $source = $this->planner->forNotify($rule, (string) $trigger->source_record_id);
        if ($source['title'] !== '') {
            $trigger->record_title = mb_substr($source['title'], 0, 60);
        }
        if ($source['outcome'] === Planner::LATER) {
            $this->later($trigger, $prefix.$source['message']);

            return;
        }
        if ($source['outcome'] !== Planner::GO) {
            $skip = $source['outcome'] === Planner::SKIP;
            $trigger->notify_status = $skip ? 'skipped' : 'failed';
            $this->finish($trigger, $skip ? DgTrigger::STATUS_SKIPPED : DgTrigger::STATUS_FAILED, $prefix.$source['message']);

            return;
        }
        $targets = $made ? DgLink::query()->where('rule_id', $rule->id)->where('src_record_id', $trigger->source_record_id)
            ->where('status', DgLink::STATUS_ACTIVE)->orderBy('id')->limit(2)->pluck('dst_record_id')->all() : [];
        $sent = $this->notifier->send($rule, $trigger, $source['src'], $source['detail'], $targets, static function () use ($trigger): void {
            // 续上认领时间，免得别的 worker 以为没人管
            DgTrigger::query()->whereKey($trigger->id)->update(['locked_at' => now()]);
        });
        $trigger->notify_progress = $sent['progress'];
        AutoAudit::write('auto_notify', [
            'company_id' => (int) $trigger->company_id, 'trigger_id' => (int) $trigger->id, 'rule_id' => (int) $rule->id, 'read_as' => 'system',
            'source_record_id' => (string) $trigger->source_record_id, 'outcome' => $sent['outcome'], 'recipients' => $sent['count'],
        ]);
        $trigger->forceFill(['notify_count' => $sent['count'], 'notify_note' => $sent['note'] !== '' ? mb_substr($sent['note'], 0, 200) : null]);
        if ($sent['outcome'] === 'more') {
            // 人多：一次只发一批，剩下的放回去排队，中间让别的触发先来
            $trigger->forceFill(['status' => DgTrigger::STATUS_PENDING, 'reason' => null, 'locked_at' => null])->save();

            return;
        }
        if ($sent['outcome'] === 'later') {
            $this->later($trigger, $prefix.'通知没有发完：'.$sent['note']);

            return;
        }
        $trigger->notify_status = $sent['outcome'];
        $this->finish($trigger, $sent['outcome'] === 'sent' ? DgTrigger::STATUS_DONE : DgTrigger::STATUS_FAILED,
            $sent['outcome'] === 'sent' ? ($sent['note'] !== '' ? $sent['note'] : null) : $prefix.'通知没有发：'.$sent['note']);
    }

    private static function mustNotify(DgTrigger $trigger, DgJob $job): bool
    {
        return $trigger->kind === DgTrigger::KIND_SUBMITTED && $trigger->notify_status !== 'sent'
            && RuleConfig::notify($job->rule_snapshot['config'] ?? null)['enabled'];
    }

    /**
     * 生成任务结束（或被重新排队）时，把对应的触发改成相应的结局。JobRunner::settle 调。
     * 已经在这家企业的上下文里。
     */
    public static function jobSettled(DgJob $job): void
    {
        if ($job->trigger_type !== DgJob::TRIGGER_AUTO) {
            return;
        }
        [$status, $reason] = $job->isFinished() ? self::outcomeOf($job) : [DgTrigger::STATUS_QUEUED, null];
        if ($status === DgTrigger::STATUS_DONE) {
            $trigger = DgTrigger::query()->where('job_id', $job->id)->where('status', '!=', DgTrigger::STATUS_PENDING)->first();
            if ($trigger !== null && self::mustNotify($trigger, $job)) {
                // 单据生成好了，该发通知：放回等处理，worker 下一圈接着做。状态变过了（别人已经收过尾）就不动
                DgTrigger::query()->whereKey($trigger->id)->where('status', $trigger->status)
                    ->update(['status' => DgTrigger::STATUS_PENDING, 'stage' => DgTrigger::STAGE_NOTIFY, 'notify_status' => 'pending', 'reason' => null, 'reason_code' => null, 'tries' => 0, 'locked_at' => null, 'updated_at' => now()]);

                return;
            }
        }
        DgTrigger::query()->where('job_id', $job->id)
            ->whereIn('status', [DgTrigger::STATUS_QUEUED, DgTrigger::STATUS_DONE, DgTrigger::STATUS_FAILED])
            ->update(['status' => $status, 'reason' => $reason, 'reason_code' => null, 'updated_at' => now()]);
    }

    /** 单据都生成了，但有草稿的必填项没自动填、要人补：在办理记录里说一句；没有就是 null */
    private static function draftNotes(int $jobId): ?string
    {
        $notes = $jobId <= 0 ? collect() : DgJobItem::query()->where('job_id', $jobId)->where('status', DgJobItem::STATUS_DONE)->orderBy('seq')->get()
            ->map(static fn (DgJobItem $i): ?string => JobRunner::notesOf($i))->filter()->unique();

        return $notes->isEmpty() ? null : mb_substr($notes->implode('；'), 0, 480);
    }

    /** @return array{0: string, 1: string|null}  [触发的结局, 原因] */
    private static function outcomeOf(DgJob $job): array
    {
        if ($job->status === DgJob::STATUS_DONE) {
            return [DgTrigger::STATUS_DONE, self::draftNotes((int) $job->id)];
        }
        $bad = DgJobItem::query()->where('job_id', $job->id)
            ->whereIn('status', [DgJobItem::STATUS_FAILED, DgJobItem::STATUS_UNCERTAIN])
            ->orderBy('seq')->get(['status', 'error']);
        if ($bad->isNotEmpty() && $bad->every(static fn (DgJobItem $i): bool => $i->error === DgJobItem::RULE_OFF)) {
            return [DgTrigger::STATUS_SKIPPED, '排好以后规则被停用或删除，'.((int) $job->ok_count > 0 ? "已经生成 {$job->ok_count} 张，剩下 {$bad->count()} 张没有生成" : '没有生成')];
        }
        $first = $bad->first();
        $reason = $first === null ? '生成没有完成' : (string) ($first->error ?? '生成没有完成');
        if ($bad->count() > 1) {
            $reason .= '（共 '.$bad->count().' 张没成）';
        }

        return [DgTrigger::STATUS_FAILED, mb_substr($reason, 0, 480)];
    }

    /**
     * 这张单据是连着生成出来的第几层：沿着「它是由哪张单据生成的」往上数，数到头或数到上限为止。
     * 手工生成的那一层也算（只要是规则生成的关系）。
     */
    private function depth(int $systemId, int $columnId, string $recordId, int $max): int
    {
        $depth = 0;
        while ($depth < $max) {
            $parent = DgLink::query()
                ->where('dst_column_id', $columnId)->where('dst_record_id', $recordId)->where('dst_system_id', $systemId)
                ->orderBy('id')->first(['src_system_id', 'src_column_id', 'src_record_id']);
            if ($parent === null) {
                break;
            }
            $depth++;
            $systemId = (int) $parent->src_system_id;
            $columnId = (int) $parent->src_column_id;
            $recordId = (string) $parent->src_record_id;
        }

        return $depth;
    }

    private function finish(DgTrigger $trigger, string $status, ?string $reason, ?string $code = null): void
    {
        // 单据生成好了、后面发通知那一步又写了别的话：「草稿哪一栏要补」不能被盖掉
        $notes = $status === DgTrigger::STATUS_DONE ? self::draftNotes((int) $trigger->job_id) : null;
        if ($notes !== null && ! str_contains((string) $reason, $notes)) {
            $reason = $notes.((string) $reason !== '' ? '；'.$reason : '');
        }
        $trigger->forceFill([
            'status' => $status,
            'reason' => $reason !== null && $reason !== '' ? mb_substr($reason, 0, 480) : null,
            'reason_code' => $code,
            'locked_at' => null,
        ])->save();
        // jdy2-g7: 自动生成还没排成任务就没成，通知发起人和企业管理员（排成任务的由 JobRunner::settle 通知）
        if ($status === DgTrigger::STATUS_FAILED && (empty($trigger->job_id) || $trigger->stage === DgTrigger::STAGE_NOTIFY)) {
            DocgenNotifier::triggerFailed($trigger, (string) $reason);
        }
    }

    /** 这一回没处理成（问不到平台、被抢先）：留在 pending，过一会儿再试；试太多次就不试了 */
    private function later(DgTrigger $trigger, string $message): void
    {
        $tries = (int) $trigger->tries + 1;
        if ($tries >= (int) config('docgen.auto_max_tries')) {
            $trigger->forceFill(['tries' => $tries] + ($trigger->stage === DgTrigger::STAGE_NOTIFY ? ['notify_status' => 'failed'] : []))->save();
            $this->finish($trigger, DgTrigger::STATUS_FAILED, ($message !== '' ? $message : '暂时处理不了').'；试了 '.$tries.' 次都没成，可以稍后点重试', DgTrigger::CODE_UNAVAILABLE);

            return;
        }
        // locked_at 留着当「上次试的时间」，claim() 过 auto_retry_seconds 才会再认领；
        // 连着不成就越等越久（往后写），平台停几十分钟也等得到，不会一批一批记成失败
        $every = (int) config('docgen.auto_retry_seconds');
        $wait = min(600, $every * 2 ** max(0, $tries - 3));
        $trigger->forceFill([
            'tries' => $tries,
            'reason' => $message !== '' ? mb_substr($message, 0, 480) : null,
            'locked_at' => now()->addSeconds($wait - $every),
        ])->save();
    }
}
