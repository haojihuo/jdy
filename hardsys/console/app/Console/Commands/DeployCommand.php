<?php

namespace App\Console\Commands;

use App\Deploy\DeployService;
use App\Models\HsSystem;
use Illuminate\Console\Command;
use Throwable;

/**
 * php artisan hs:deploy safety --company=3 [--name=安全管理系统] [--source=safety] [--cpus=1] [--memory=2048] [--undeploy]
 * 命令行部署（运维 / 验收用；日常走「写死系统设置」页）。系统不存在就按 slug 建一条。
 */
class DeployCommand extends Command
{
    protected $signature = 'hs:deploy {slug} {--company=} {--name=} {--source=} {--cpus=} {--memory=} {--undeploy} {--visible-all}';

    protected $description = '部署 / 下线一个写死系统到本机沙箱';

    public function handle(DeployService $deploy): int
    {
        $slug = (string) $this->argument('slug');
        $system = HsSystem::query()->where('slug', $slug)->first();
        if ($system === null) {
            $company = (int) $this->option('company');
            if ($company <= 0) {
                $this->error('系统不存在，新建需要 --company=<企业 id>');

                return self::FAILURE;
            }
            $system = HsSystem::query()->create([
                'company_id' => $company,
                'slug' => $slug,
                'name' => (string) ($this->option('name') ?: $slug),
                'status' => 'draft',
                'visibility' => ['all' => (bool) $this->option('visible-all'), 'levels' => ['super_admin', 'admin'], 'dept_ids' => [], 'user_ids' => []],
            ]);
            $this->info("已新建系统 #{$system->id} {$slug}（企业 {$company}）");
        } elseif ($this->option('visible-all')) {
            $system->visibility = ['all' => true, 'levels' => [], 'dept_ids' => [], 'user_ids' => []];
            $system->save();
        }

        if ($this->option('undeploy')) {
            $deploy->undeploy($system);
            $this->info('已下线');

            return self::SUCCESS;
        }

        $opts = array_filter([
            'source' => $this->option('source') ?: null,
            // 命令行是运维手工操作（把装配好的样板部署成另一个 slug）：允许用别的工作区目录；HTTP 接口不给这个口子
            'trusted_source' => (bool) $this->option('source'),
            'cpus' => $this->option('cpus') !== null ? (float) $this->option('cpus') : null,
            'memory_mb' => $this->option('memory') !== null ? (int) $this->option('memory') : null,
        ], fn ($v) => $v !== null);

        try {
            $dep = $deploy->deploy($system, $opts, null, fn (string $l) => $this->line('  '.$l));
        } catch (Throwable $e) {
            $this->error('部署失败：'.$e->getMessage());

            return self::FAILURE;
        }
        $this->info("部署 #{$dep->id} 完成：入口 /hs/{$slug}/，上游 ".$deploy->upstreamOf($system->refresh()));

        return self::SUCCESS;
    }
}
