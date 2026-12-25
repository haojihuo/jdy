<?php

namespace App\Console\Commands;

use App\Site\Content\ContentRefresher;
use App\Site\Leads\LeadService;
use App\Site\Models\Site;
use App\Site\Publish\PublishFs;
use App\Site\Publish\SiteLifecycle;
use App\Site\Support\SiteActor;
use App\Support\Billing\BillingClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 5 分钟任务（routes/console.php）：
 *   1. 维护检查：企业停用 / 订阅 EXPIRED|FROZEN → 维护中（公开访问 503 维护页）；恢复后自动重新挂上
 *   2. 软链自愈：_live/<slug> 与数据库状态对齐
 *   3. 内容源增量重渲（H8）
 *   4. 留言补写、计费补记
 * --gc：清理残留构建目录
 */
class SiteTick extends Command
{
    protected $signature = 'site:tick {--site= : 只处理这个站点} {--gc : 清理残留构建目录} {--no-refresh : 跳过内容重渲}';

    protected $description = '官网定时任务：维护检查、软链自愈、内容源增量重渲、留言补写';

    public function handle(SiteLifecycle $life, ContentRefresher $refresher, LeadService $leads, PublishFs $fs, BillingClient $billing): int
    {
        $only = $this->option('site') !== null ? (int) $this->option('site') : null;
        if ($this->option('gc')) {
            $n = 0;
            foreach (glob($fs->root().'/*/.build-*', GLOB_ONLYDIR) ?: [] as $dir) {
                if (filemtime($dir) < time() - 3600) {
                    $fs->remove($dir);
                    $n++;
                }
            }
            $this->line("gc: {$n}");

            return self::SUCCESS;
        }
        $system = SiteActor::system();
        $q = Site::query()->whereNotNull('published_version_id');
        if ($only !== null) {
            $q->whereKey($only);
        }
        $m = 0;
        foreach ($q->cursor() as $site) {
            try {
                $reason = $life->shouldMaintain($site);
                if ($reason !== null) {
                    $on = $reason !== '';
                    if ($on !== (bool) $site->maintenance || ($reason === 'company_frozen' && $site->maintenance_reason !== $reason)) {
                        $life->setMaintenance($site, $on, $reason, $system);
                        $m++;
                    }
                }
                $life->syncLink($site->refresh());
            } catch (Throwable $e) {
                Log::warning('site.tick.maintenance_failed', ['site_id' => $site->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }
        $r = $this->option('no-refresh') ? ['sites' => 0, 'pages' => 0, 'errors' => 0] : $refresher->run($only);
        $l = $leads->retryPending();
        try {
            $billing->flushPending();
        } catch (Throwable) {
        }
        $this->line(sprintf('maintenance=%d refresh: sites=%d pages=%d errors=%d leads: ok=%d waiting=%d failed=%d',
            $m, $r['sites'], $r['pages'], $r['errors'], $l['ok'], $l['waiting'], $l['failed']));

        return self::SUCCESS;
    }
}
