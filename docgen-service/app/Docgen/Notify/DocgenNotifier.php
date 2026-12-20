<?php

namespace App\Docgen\Notify;

use App\Models\DgJob;
use App\Models\DgJobItem;
use App\Models\DgRule;
use App\Models\DgTrigger;
use App\Support\Jdy2Notify;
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
    public static function jobFinished(DgJob $job): void
    {
        try {
            $rule = is_array($job->rule_snapshot) ? $job->rule_snapshot : [];
            $cid = (int) $job->company_id;
            $name = self::ruleName($rule);
            $ok = (int) $job->ok_count;
            $bad = (int) $job->fail_count;
            $auto = $job->trigger_type === DgJob::TRIGGER_AUTO;

            if ($bad > 0) {
                $first = DgJobItem::query()->where('job_id', $job->id)
                    ->whereIn('status', [DgJobItem::STATUS_FAILED, DgJobItem::STATUS_UNCERTAIN])
                    ->orderBy('seq')->value('error');
                $why = trim((string) ($first ?? '')) !== '' ? mb_substr(trim((string) $first), 0, 200) : '原因没有记下来';
                $trigger = $auto ? DgTrigger::query()->where('job_id', $job->id)->orderByDesc('id')->first() : null;
                $users = $auto ? [(int) ($trigger->initiator_id ?? 0)] : [(int) $job->triggered_by];
                $what = $auto ? '自动生成' : '你点的生成';
                $src = $trigger !== null && trim((string) $trigger->record_title) !== '' ? '（来源单据：'.trim((string) $trigger->record_title).'）' : '';
                $content = "{$what}「{$name}」{$src}有 {$bad} 张没生成成功".($ok > 0 ? "，成功 {$ok} 张" : '')."。原因：{$why}。"
                    .($auto ? '企业管理员可以打开来源表单的「单据生成」规则，在「最近的自动生成」里看原因、改好后点重试。' : '可以打开来源表单的「单据生成」查看并重试。');
                Jdy2Notify::send($cid, $users, $auto, "单据没生成成功：{$name}", $content,
                    self::columnLink($rule, 'source'), "dg:{$cid}:job:{$job->id}:fail", '单据生成', 'important');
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
            $name = self::ruleName($rule);
            $src = trim((string) $trigger->record_title) !== '' ? '（来源单据：'.trim((string) $trigger->record_title).'）' : '';
            Jdy2Notify::send($cid, [(int) $trigger->initiator_id], true, "自动生成没成功：{$name}",
                "自动生成「{$name}」{$src}没有成功。原因：".mb_substr($reason, 0, 200).'。企业管理员可以打开来源表单的「单据生成」规则，在「最近的自动生成」里看原因、改好后点重试。',
                $rule !== [] ? self::columnLink($rule, 'source') : '', "dg:{$cid}:trigger:{$trigger->id}:".(int) $trigger->retry_no, '单据生成', 'important');
        } catch (Throwable $e) {
            Log::warning('docgen.notify.failed', ['trigger_id' => $trigger->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /** @param  array<string, mixed>  $rule */
    private static function ruleName(array $rule): string
    {
        $name = trim((string) ($rule['name'] ?? ''));

        return $name !== '' ? $name : '单据生成规则';
    }

    /** @param  array<string, mixed>  $rule */
    private static function columnLink(array $rule, string $side): string
    {
        $sys = (int) ($rule[$side.'_system_id'] ?? 0);
        $col = (int) ($rule[$side.'_column_id'] ?? 0);

        return $sys > 0 && $col > 0 ? "/cube/system-manage?systemId={$sys}&columnId={$col}" : '';
    }
}
