<?php

namespace App\Console\Commands;

use App\Acl\CompanyProbe;
use App\Models\AiGenSession;
use App\Publish\ImportFailure;
use App\Publish\TenantWriter;
use Illuminate\Console\Command;

/**
 * 给已经发布出去、但表单还没有 form_publish 记录的 AI 托管系统补默认权限（全员 · 添加并管理本人数据）。
 *
 * 2026-11 之前的导入只写表单定义不写发布记录，员工被加进「可见成员」也打不开表单；
 * 同步又只在蓝图有改动时才跑。这条命令一次性把存量系统补齐，已经配过权限的表单不动。
 *
 *   php artisan ai:backfill-form-publish            所有企业的全部托管系统
 *   php artisan ai:backfill-form-publish --company=2 --system=1
 *   加 --dry-run 只看会补哪些，不写
 */
class BackfillFormPublishCommand extends Command
{
    protected $signature = 'ai:backfill-form-publish
        {--company= : 只处理这个企业}
        {--system= : 只处理这个系统 app id（配合 --company）}
        {--dry-run : 只列出缺权限的表单，不写入}';

    protected $description = '给 AI 托管系统里没有发布权限的表单补默认权限（全员 · 本人数据）';

    public function handle(CompanyProbe $probe): int
    {
        $query = AiGenSession::query()
            ->whereNotNull('target_system_app_id')
            ->where('target_system_app_id', '>', 0)
            ->orderBy('id');

        if ($this->option('company')) {
            $query->where('company_id', (int) $this->option('company'));
        }
        if ($this->option('system')) {
            $query->where('target_system_app_id', (int) $this->option('system'));
        }

        $sessions = $query->get()->unique(fn (AiGenSession $s): string => $s->company_id.':'.$s->target_system_app_id);

        if ($sessions->isEmpty()) {
            $this->warn('没有匹配的 AI 托管系统。');

            return self::INVALID;
        }

        $dryRun = (bool) $this->option('dry-run');
        $published = 0;
        $kept = 0;
        $failed = 0;

        foreach ($sessions as $session) {
            $companyId = (int) $session->company_id;
            $appId = (int) $session->target_system_app_id;
            $userId = (int) $session->user_id;

            [$status, $tree] = $probe->forward($companyId, $userId, 'GET', "/api/v1/system-apps/{$appId}/columns/tree");

            if ($status < 200 || $status >= 300 || ! is_array($tree)) {
                $this->error(sprintf('企业 %d 系统 %d：读栏目树失败（HTTP %d）', $companyId, $appId, $status));
                $failed++;

                continue;
            }

            $forms = $this->formColumns($tree);
            $this->line(sprintf('企业 %d 系统 %d「%s」：%d 张表单', $companyId, $appId, (string) ($session->system_name ?? $session->title ?? ''), count($forms)));

            $writer = new TenantWriter($companyId, $userId);

            foreach ($forms as $column) {
                $columnId = (int) $column['id'];
                $name = (string) ($column['name'] ?? $columnId);

                if ($dryRun) {
                    [$s, $current] = $probe->forward($companyId, $userId, 'GET', "/api/v1/system-apps/{$appId}/columns/{$columnId}/publish");
                    $has = is_array($current) && (int) ($current['id'] ?? 0) > 0 && ($current['scopes'] ?? []) !== [];
                    $this->line(sprintf('  - %s (#%d)：%s', $name, $columnId, $has ? '已有权限，跳过' : '缺权限，将补「全员 · 本人数据」'));
                    $has ? $kept++ : $published++;

                    continue;
                }

                try {
                    if ($writer->publishForm($appId, $columnId, $name)) {
                        $this->info(sprintf('  + %s (#%d)：已补「全员 · 本人数据」', $name, $columnId));
                        $published++;
                    } else {
                        $this->line(sprintf('  = %s (#%d)：已有权限，跳过', $name, $columnId));
                        $kept++;
                    }
                } catch (ImportFailure $e) {
                    $this->error(sprintf('  ! %s (#%d)：%s', $name, $columnId, $e->getMessage()));
                    $failed++;
                }
            }
        }

        $this->newLine();
        $this->line(sprintf('%s补齐 %d 张，保留 %d 张，失败 %d 张。', $dryRun ? '[dry-run] 将' : '', $published, $kept, $failed));

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * 栏目树里的表单叶子（form / flow_form）；仪表盘与聚合页由导入器自己发布，这里不碰。
     *
     * @param  array<int, mixed>  $nodes
     * @return array<int, array<string, mixed>>
     */
    private function formColumns(array $nodes): array
    {
        $out = [];

        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $type = (string) ($node['node_type'] ?? '');

            if ($type === 'group') {
                $out = array_merge($out, $this->formColumns(is_array($node['children'] ?? null) ? $node['children'] : []));
            } elseif ($type === 'form' || $type === 'flow_form') {
                $out[] = $node;
            }
        }

        return $out;
    }
}
