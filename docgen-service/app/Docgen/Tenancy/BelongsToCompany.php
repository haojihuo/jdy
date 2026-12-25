<?php

namespace App\Docgen\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use LogicException;

/**
 * 带企业号的模型都用它：
 *  - 查询自动限定在当前企业（CompanyScope）；
 *  - 新建时自动填当前企业号；想写成别的企业号直接抛错；
 *  - company_id 建好以后不许改。
 * 跨企业看要用 acrossCompanies()，全代码只有十一处，都在 worker 里，取到以后立刻进入那家企业的上下文再干活：
 *  - JobRunner::claim        认领生成任务；
 *  - LockSync::reconcileAll  把各企业锁着的栏目同步给 company-service 的定时对账（只读规则的企业号、目标栏目、开关）；
 *  - TriggerScanner::scan    自动生成：只读开了自动生成的启用规则（企业号、来源栏目、触发时机、起算时刻），按企业分开去问；
 *  - SubmitScanner::scan     表单提交后：只读开着的「提交后」规则（企业号、来源栏目、起算时刻），按企业分开去取提交记录；
 *  - TriggerRunner::claim    自动生成：认领等处理的触发；
 *  - TriggerRunner::settleLost  自动生成：任务做完了、触发没跟着改的，找出来补收尾；
 *  - GapLog::watch           自动化关着时，看哪几家有开着的「提交后」规则，记下从什么时候关的；
 *  - WritebackRegistrar::scan  回写：只读带「流程通过 / 被拒绝时」回写的启用规则（企业号、目标栏目、回写设置、起算时刻），按企业分开去问；
 *  - WritebackRunner::claim  回写：认领等处理的回写；
 *  - FollowRunner::claim     跟随来源：认领等处理的「按来源更新」；
 *  - SnapshotSync::claim     回写以后同步审批实例里存的单据内容：认领等同步的。
 */
trait BelongsToCompany
{
    public static function bootBelongsToCompany(): void
    {
        static::addGlobalScope(new CompanyScope);

        static::creating(function ($model): void {
            $current = app(CompanyContext::class)->id();
            if ($model->company_id === null) {
                $model->company_id = $current;
            } elseif ((int) $model->company_id !== $current) {
                throw new LogicException('company_id does not match current company context');
            }
        });

        static::updating(function ($model): void {
            if ($model->isDirty('company_id')) {
                throw new LogicException('company_id is immutable');
            }
        });
    }

    /** 跨企业查询：只给 worker 用（上面列的九处），调用处要写明为什么 */
    public static function acrossCompanies(): Builder
    {
        return static::query()->withoutGlobalScope(CompanyScope::class);
    }
}
