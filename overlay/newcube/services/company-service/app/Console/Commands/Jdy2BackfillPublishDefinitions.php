<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\Tenant\FormPublish;
use App\Services\Tenant\TenantConnectionManager;
use App\Support\Jdy2\PublishDefinitionFill;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * jdy2 overlay 新增文件（FD8 修复 E03 P1-2）：给存量的 form_publish.definition_id 为空的表单栏目补上最新一版定义。
 *
 *   php artisan jdy2:backfill-publish-definitions               # 预演全部 ready 企业，只列出会补的行
 *   php artisan jdy2:backfill-publish-definitions --apply       # 实际写入
 *   php artisan jdy2:backfill-publish-definitions --company=5 --apply
 *
 * 幂等：只动 definition_id 为 NULL / 0 的行；看板、聚合页、自定义页面和还没有定义的表单栏目跳过。
 */
class Jdy2BackfillPublishDefinitions extends Command
{
    protected $signature = 'jdy2:backfill-publish-definitions
        {--company=* : 仅处理指定 company_id，可多次传入；不传处理全部 provision_status=ready 的企业}
        {--apply : 实际写入（默认仅预演）}';

    protected $description = 'jdy2: 给发布记录补 definition_id（表单 / 流程表单栏目，取最新定义）';

    public function handle(TenantConnectionManager $tenants, PublishDefinitionFill $fill): int
    {
        $apply = (bool) $this->option('apply');
        $only = array_values(array_filter(array_map('intval', (array) $this->option('company')), static fn (int $i) => $i > 0));
        $q = Company::query()->where('provision_status', 'ready')->orderBy('id');
        if ($only !== []) {
            $q->whereIn('id', $only);
        }

        $total = $filled = $skipped = $failed = 0;
        foreach ($q->pluck('id') as $companyId) {
            $companyId = (int) $companyId;
            try {
                $tenants->configureMysql($companyId);
                if (! Schema::connection(TenantConnectionManager::MYSQL_CONNECTION)->hasTable('form_publish')) {
                    continue;
                }
                $rows = FormPublish::query()->where('company_id', $companyId)
                    ->where(fn ($w) => $w->whereNull('definition_id')->orWhere('definition_id', 0))
                    ->orderBy('id')->get(['id', 'system_app_id', 'column_id']);
            } catch (Throwable $e) {
                $failed++;
                $this->error("  company_id={$companyId} 读取失败：".$e->getMessage());

                continue;
            }
            foreach ($rows as $row) {
                $total++;
                $sid = (int) $row->system_app_id;
                $cid = (int) $row->column_id;
                try {
                    if (! $apply) {
                        $def = $fill->latestFormDefinitionId($sid, $cid);
                        $def === null ? $skipped++ : $filled++;
                        $this->line("  dry-run company_id={$companyId} system={$sid} column={$cid} -> ".($def ?? '跳过（非表单栏目或无定义）'));

                        continue;
                    }
                    $def = $fill->fill($companyId, $sid, $cid);
                    $def === null ? $skipped++ : $filled++;
                    if ($def !== null) {
                        $this->info("  filled company_id={$companyId} system={$sid} column={$cid} definition_id={$def}");
                    }
                } catch (Throwable $e) {
                    $failed++;
                    $this->error("  company_id={$companyId} system={$sid} column={$cid} 失败：".$e->getMessage());
                }
            }
        }

        $mode = $apply ? 'apply' : 'dry-run';
        $this->info("mode={$mode} null_rows={$total} ".($apply ? 'filled' : 'would_fill')."={$filled} skipped={$skipped} failed={$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
