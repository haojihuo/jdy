<?php

namespace App\Docgen\Generate;

use App\Docgen\Billing\DocgenBilling;
use App\Docgen\Merge\MergeLinks;
use App\Docgen\Rules\RuleConfig;
use App\Models\DgJob;
use App\Models\DgJobItem;
use App\Models\DgLink;
use App\Models\DgRule;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * 把一次「生成」落成任务 + 明细。只落库，不建单；建单由 worker 做（JobRunner）。
 *
 * 防重复有三层，这里是前两层：
 *   1. 同一个 run_token（同一次点击、重发的请求）只会有一个任务；
 *   2. 建明细前锁住规则这一行，再查一遍「这张单据有没有生效的关系 / 有没有别的任务正在做」，有就不排；
 *   3. （JobRunner + 表单服务）同一张单据的建单请求带同一个防重复键，表单服务只建一次。
 *
 * 并单（几条来源记录合成一张）多一步：在同一把锁里给这几条来源记录占位（MergeLinks::reserve），
 * 目标单据建出来之前，别人不能把其中哪一条并进另一张（规则允许重复进的除外）。
 *
 * 套餐（契约 §3）：排任务前查 f_docgen、按张数预留 docgen_docs（DocgenBilling）；不够 / 没开 / 批量时 billing 不可用
 * 都抛 BillingDenied（手工生成原样回给前端；自动生成由 TriggerRunner 记成失败或稍后再试）。没排成任务就把预留放掉。
 */
class JobStarter
{
    public function __construct(
        private readonly Planner $planner,
        private readonly DocgenBilling $billing,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $items  Planner 算出来、用户选中的那些（自动生成时是该生成的全部）
     * @param  int  $userId  点「生成」的人；自动生成没有这个人，传 0
     * @param  string  $triggerType  manual 手工 / auto 流程结束后自动
     * @return array{job: DgJob|null, created: bool, message: string}
     */
    public function start(DgRule $rule, array $items, string $runToken, int $userId, string $triggerType = DgJob::TRIGGER_MANUAL): array
    {
        $existing = DgJob::query()->where('run_token', $runToken)->first();
        if ($existing !== null) {
            return ['job' => $existing, 'created' => false, 'message' => ''];
        }

        $reservation = $this->billing->reserveJob((int) $rule->company_id, $runToken, count($items), $userId);
        $started = $this->place($rule, $items, $runToken, $userId, $triggerType);
        if (! $started['created'] || $started['job'] === null) {
            $this->billing->release((int) $rule->company_id, $reservation);
        } elseif ($reservation !== null) {
            DgJob::query()->whereKey($started['job']->id)->update(['billing_reservation_id' => $reservation]);
            $started['job']->billing_reservation_id = $reservation;
        }

        return $started;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{job: DgJob|null, created: bool, message: string}
     */
    private function place(DgRule $rule, array $items, string $runToken, int $userId, string $triggerType): array
    {
        try {
            return DB::transaction(function () use ($rule, $items, $runToken, $userId, $triggerType): array {
                // 同一条规则的「开始生成」一个一个来
                $locked = DgRule::query()->whereKey($rule->id)->lockForUpdate()->first();
                if ($locked === null || $locked->status !== DgRule::STATUS_ENABLED) {
                    return ['job' => null, 'created' => false, 'message' => '这条生成规则没有启用'];
                }
                if ((int) $locked->version !== (int) $rule->version) {
                    return ['job' => null, 'created' => false, 'message' => '规则刚被修改过，请重新预览'];
                }

                // 锁里再查一遍：预览之后别人可能已经生成了
                $this->planner->markUnfinished($items);
                $taken = DgLink::query()->whereIn('link_key', array_column($items, 'key'))->pluck('link_key')->all();
                $items = array_values(array_filter($items, static fn (array $i): bool => $i['status'] === Planner::NEW && ! in_array($i['key'], $taken, true)));
                if ($items === []) {
                    return ['job' => null, 'created' => false, 'message' => '选中的单据已经生成过，或者正在生成'];
                }
                // 并单：这几条来源记录排不排得上（别人刚把其中一条并进了另一张、同样的几条刚合过……）
                $repeat = (bool) (RuleConfig::merge($locked->config)['repeat'] ?? false);
                foreach ($items as $item) {
                    if (! isset($item['merge'])) {
                        continue;
                    }
                    $conflict = MergeLinks::conflict((int) $locked->id, $item['key'], array_column($item['merge']['sources'], 'record_id'), $repeat);
                    if ($conflict !== null) {
                        return ['job' => null, 'created' => false, 'message' => $conflict.'，请重新预览'];
                    }
                }

                $job = DgJob::query()->create([
                    'rule_id' => $locked->id,
                    'rule_version' => $locked->version,
                    'rule_snapshot' => $locked->snapshot(),
                    'trigger_type' => $triggerType === DgJob::TRIGGER_AUTO ? DgJob::TRIGGER_AUTO : DgJob::TRIGGER_MANUAL,
                    'triggered_by' => $userId,
                    'run_token' => $runToken,
                    'status' => DgJob::STATUS_QUEUED,
                    'lane' => $triggerType === DgJob::TRIGGER_AUTO && RuleConfig::onSubmit($locked->config) ? DgJob::LANE_SUBMITTED : DgJob::LANE_FIRST,
                    'total' => count($items),
                ]);
                foreach ($items as $seq => $item) {
                    $merge = isset($item['merge']) ? [
                        // 这一张里有哪几条来源记录（建成以后一条记一条关系）；建成以后要补写的只读汇总数
                        'sources' => array_values(array_column($item['merge']['sources'], 'record_id')),
                        'late_values' => $item['merge']['late_values'] ?? [],
                    ] : null;
                    $created = DgJobItem::query()->create([
                        'job_id' => $job->id,
                        'seq' => $seq + 1,
                        'link_key' => $item['key'],
                        'attempt' => max(1, (int) $item['attempt']),
                        'actor_user_id' => (int) $item['actor_user_id'],
                        'source_record_id' => $item['record_id'],
                        'source_row_no' => $item['row_no'],
                        'source_row_hash' => $item['row_hash'],
                        'source_row_occ' => (int) $item['row_occ'],
                        'payload' => [
                            'root_values' => $item['values'], 'subform_values' => $item['subform_values'] ?? [],
                            'summary' => $item['summary'], 'record_title' => $item['record_title'] ?? '',
                        ] + ($merge !== null ? ['merge' => $merge] : []) + (($item['notes'] ?? []) !== [] ? ['notes' => $item['notes']] : []),
                        'status' => DgJobItem::STATUS_PENDING,
                    ]);
                    if ($merge !== null) {
                        // 先占位：目标单据建出来之前，别人不能再把这几条并进别的单据
                        MergeLinks::reserve($locked->snapshot(), $item['key'], $merge['sources'], (int) $job->id, (int) $created->id, (int) $item['actor_user_id']);
                    }
                }

                return ['job' => $job, 'created' => true, 'message' => ''];
            });
        } catch (UniqueConstraintViolationException) {
            // 两个一模一样的请求同时到：另一个已经建好了任务
            $job = DgJob::query()->where('run_token', $runToken)->first();

            return ['job' => $job, 'created' => false, 'message' => $job === null ? '请重试' : ''];
        }
    }
}
