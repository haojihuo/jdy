<?php

namespace App\Docgen\Notify;

use App\Models\DgJob;
use App\Models\DgJobItem;
use App\Models\DgRule;
use App\Models\DgTrigger;
use App\Support\Jdy2Notify;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * jdy2 新增文件（G7 2026-12-19，缺口第 10 项「不发通知」）：单据生成的站内信。
 *
 *   - 生成任务结束、有没成的：手工生成 → 通知点生成的人；自动生成 → 通知来源单据的发起人和企业管理员（重试要管理员点）。写明原因。
 *   - 自动生成还没排成任务就没成（条件缺值、层数到上限、套餐限制……）：同上。
 *   - 生成出来的是草稿（规则选了「存为草稿」）：通知草稿的填写人去补全提交。
 *
 * 一个任务 / 一条触发只发一次（键 dg:<企业>:job:<号>:fail / dg:<企业>:trigger:<号> / dg:<企业>:job:<号>:draft）。
 * 发不出去只记日志，不影响生成。调用方已经在这家企业的上下文里。
 */
final class DocgenNotifier
{
    private const PATH = '「系统配置」里选中来源表单，点右上角「自动化」，在这条规则的「执行记录」';

    private const WHERE = '企业管理员可以在'.self::PATH.'里看原因，改好后点重试。';

    public static function jobFinished(DgJob $job): void
    {
        try {
            $rule = is_array($job->rule_snapshot) ? $job->rule_snapshot : [];
            $cid = (int) $job->company_id;
            $name = self::ruleName($rule);
            $ok = (int) $job->ok_count;
            $bad = (int) $job->fail_count;
            $auto = $job->trigger_type === DgJob::TRIGGER_AUTO;

            if ($bad > 0 && $auto && DgJobItem::query()->where('job_id', $job->id)
                ->whereIn('status', [DgJobItem::STATUS_FAILED, DgJobItem::STATUS_UNCERTAIN])->where(static fn ($q) => $q->whereNull('error')->orWhere('error', '!=', DgJobItem::RULE_OFF))->doesntExist()) {
                $bad = 0;   // 是人把规则停了，不算出错，不提醒
            }
            if ($bad > 0) {
                $first = DgJobItem::query()->where('job_id', $job->id)
                    ->whereIn('status', [DgJobItem::STATUS_FAILED, DgJobItem::STATUS_UNCERTAIN])
                    ->orderBy('seq')->value('error');
                $why = trim((string) ($first ?? '')) !== '' ? mb_substr(trim((string) $first), 0, 200) : '原因没有记下来';
                $trigger = $auto ? DgTrigger::query()->where('job_id', $job->id)->orderByDesc('id')->first() : null;
                if ($trigger !== null && $trigger->kind === DgTrigger::KIND_SUBMITTED) {
                    self::submittedFailed($trigger, $rule, "有 {$bad} 张单据没有生成".($ok > 0 ? "（成功 {$ok} 张）" : '').'。原因：'.$why);
                    $bad = 0; // 已经告诉管理员了，下面那条不再发
                }
            }
            if ($bad > 0) {
                $users = $auto ? [(int) ($trigger->initiator_id ?? 0)] : [(int) $job->triggered_by];
                $what = $auto ? '自动生成' : '你点的生成';
                $src = $trigger !== null && trim((string) $trigger->record_title) !== '' ? '（来源单据：'.trim((string) $trigger->record_title).'）' : '';
                $content = "{$what}「{$name}」{$src}有 {$bad} 张没生成成功".($ok > 0 ? "，成功 {$ok} 张" : '')."。原因：{$why}。"
                    .($auto ? self::WHERE : '到来源表单的列表里重新点「生成单据」，没成的那几张可以再试。');
                Jdy2Notify::send($cid, $users, $auto, "单据没生成成功：{$name}", $content,
                    self::runsLink($rule, $auto ? (int) $job->rule_id : 0, (int) ($trigger->id ?? 0)), "dg:{$cid}:job:{$job->id}:fail", '单据生成', 'important');
            }

            if ($ok > 0 && (string) ($rule['config']['submit_mode'] ?? 'submit') === 'draft') {
                $actors = DgJobItem::query()->where('job_id', $job->id)->where('status', DgJobItem::STATUS_DONE)
                    ->pluck('actor_user_id')->map(static fn ($u): int => (int) $u)->filter()->unique()->values()->all();
                if ($actors === [] && (int) $job->triggered_by > 0) {
                    $actors = [(int) $job->triggered_by];
                }
                Jdy2Notify::send($cid, $actors, false, "有新的草稿待提交：{$name}",
                    "按规则「{$name}」".($auto ? '自动' : '')."生成了 {$ok} 张草稿，还没有提交。请打开目标表单，找到草稿补全后提交。",
                    self::columnLink($rule, 'target'), "dg:{$cid}:job:{$job->id}:draft", '单据生成');
            }
        } catch (Throwable $e) {
            Log::warning('docgen.notify.failed', ['job_id' => $job->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /** 自动生成还没排成任务就没成：通知来源单据的发起人和企业管理员 */
    public static function triggerFailed(DgTrigger $trigger, string $reason): void
    {
        try {
            $cid = (int) $trigger->company_id;
            $model = DgRule::query()->find($trigger->rule_id);
            $rule = $model !== null ? [
                'name' => (string) $model->name,
                'source_system_id' => (int) $model->source_system_id,
                'source_column_id' => (int) $model->source_column_id,
            ] : [];
            if ($trigger->kind === DgTrigger::KIND_SUBMITTED) {
                self::submittedFailed($trigger, $rule, '原因：'.mb_substr($reason, 0, 200));

                return;
            }
            $name = self::ruleName($rule);
            $src = trim((string) $trigger->record_title) !== '' ? '（来源单据：'.trim((string) $trigger->record_title).'）' : '';
            Jdy2Notify::send($cid, [(int) $trigger->initiator_id], true, "自动生成没成功：{$name}",
                "自动生成「{$name}」{$src}没有成功。原因：".mb_substr($reason, 0, 200).'。'.self::WHERE,
                self::runsLink($rule, (int) $trigger->rule_id, (int) $trigger->id), "dg:{$cid}:trigger:{$trigger->id}:".(int) $trigger->retry_no, '单据生成', 'important');
        } catch (Throwable $e) {
            Log::warning('docgen.notify.failed', ['trigger_id' => $trigger->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /** 「表单提交后」的触发被上限拦下来（排队满了、分享链接太密）：一条规则一小时提醒管理员一次。拦下来的可能成百上千条，提醒过就不再调通知接口 */
    public static function blocked(DgTrigger $trigger, string $code, string $reason): void
    {
        $key = "docgen:blocked:{$trigger->company_id}:{$trigger->rule_id}:{$code}:".now()->format('YmdH');
        try {
            if (! Cache::add($key, 1, 7200)) {
                return;
            }
        } catch (Throwable) {
            // 缓存不可用：照样提醒，对方按键去重
        }
        self::triggerFailed($trigger, $reason);
    }

    /**
     * 「表单提交后」的规则没执行成：只告诉企业管理员（提交的人管不了规则，他的单子也已经提交成功），
     * 同一条规则一小时最多一条，免得规则配错时刷屏；每一条失败在执行记录里都看得到。
     *
     * @param  array<string, mixed>  $rule
     */
    private static function submittedFailed(DgTrigger $trigger, array $rule, string $why): void
    {
        $cid = (int) $trigger->company_id;
        $name = self::ruleName($rule);
        $src = trim((string) $trigger->record_title) !== '' ? '（单据：'.trim((string) $trigger->record_title).'）' : '';
        // 只发站内信；同一个键对方只收一次，正好一条规则一小时一条。被上限拦下来的单独算，不会被普通失败挤掉
        $code = (string) ($trigger->reason_code ?? '');
        Jdy2Notify::deliver([
            'company_id' => $cid, 'user_ids' => [], 'to_admins' => true, 'wechat' => false,
            'title' => mb_substr("自动化没执行成功：{$name}", 0, 100),
            'content' => mb_substr("自动化规则「{$name}」{$src}没有执行成功，提交的单子不受影响。{$why}。请在".self::PATH."里看原因，改好后点重试。同一条规则".($code === DgTrigger::CODE_PLAN_EXPIRED ? '一天' : '一小时')."内只提醒一次。", 0, 2000),
            'link' => self::runsLink($rule, (int) $trigger->rule_id, (int) $trigger->id), 'level' => 'important', 'source' => '自动化',
            'idempotency_key' => "dg:{$cid}:rule:{$trigger->rule_id}:fail:".($code !== '' && $code !== DgTrigger::CODE_UNAVAILABLE ? $code.':' : '').now()->format($code === DgTrigger::CODE_PLAN_EXPIRED ? 'Ymd' : 'YmdH'),
        ]);
    }

    /** @param  array<string, mixed>  $rule */
    private static function ruleName(array $rule): string
    {
        $name = trim((string) ($rule['name'] ?? ''));

        return $name !== '' ? $name : '单据生成规则';
    }

    /**
     * 直接打开这条规则的执行记录。不是管理员的人点开就是普通的列表（页面自己判断）。规则已经删掉的没有链接。
     *
     * @param  array<string, mixed>  $rule
     */
    private static function runsLink(array $rule, int $ruleId, int $triggerId): string
    {
        $link = self::columnLink($rule, 'source');

        return $link === '' || $ruleId <= 0 ? $link : $link."&automation=1&ruleId={$ruleId}".($triggerId > 0 ? "&triggerId={$triggerId}" : '');
    }

    /** @param  array<string, mixed>  $rule */
    private static function columnLink(array $rule, string $side): string
    {
        $sys = (int) ($rule[$side.'_system_id'] ?? 0);
        $col = (int) ($rule[$side.'_column_id'] ?? 0);

        return $sys > 0 && $col > 0 ? "/cube/system-manage?systemId={$sys}&columnId={$col}" : '';
    }
}
