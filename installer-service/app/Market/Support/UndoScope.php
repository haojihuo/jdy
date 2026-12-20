<?php

namespace App\Market\Support;

use App\Tenant\HttpProductionWriter;
use Jdy2\TenantKit\Merge\ProductionWriter;

/**
 * 市场任务的回滚 / 撤销：把这次要撤的补偿记录登记给正式写口（XB2：HttpProductionWriter 只对登记过的定义 / 打印模板 / 发布配置调撤销口）。
 * W1 的 BaseHandler::scopeUndo 做同一件事，但 MarketHandler 不继承 BaseHandler —— 市场的回滚原先一律「撤销口只对本次任务登记过的补偿对象发出」失败、
 * 进残留队列（MD 端到端在真实服务上发现：upgrade_rollback 撤不回表单定义）。测试替身不受影响。
 */
final class UndoScope
{
    /** @param  list<array<string, mixed>>  $entries */
    public static function limit(ProductionWriter $w, array $entries): ProductionWriter
    {
        if ($w instanceof HttpProductionWriter) {
            $w->limitUndoTo($entries);
        }

        return $w;
    }
}
