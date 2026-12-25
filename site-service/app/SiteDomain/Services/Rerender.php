<?php

namespace App\SiteDomain\Services;

use App\Site\Models\Site;
use App\Site\Models\SiteVersion;
use App\Site\Publish\PublishFs;
use App\Site\Publish\StaticBuilder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/** 主域名变了以后，把线上版本按原配置重新生成一遍（canonical、og:url、站点地图），内容没变的文件不动。 */
class Rerender
{
    public function __construct(private readonly StaticBuilder $builder, private readonly PublishFs $fs) {}

    public function request(int $siteId): void
    {
        DB::table('site_domain_rerenders')->updateOrInsert(['site_id' => $siteId], ['attempts' => 0, 'run_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function runPending(int $limit = 5): int
    {
        $n = 0;
        foreach (DB::table('site_domain_rerenders')->where('run_at', '<=', now())->orderBy('run_at')->limit($limit)->get() as $r) {
            try {
                if ($this->site((int) $r->site_id)) {
                    DB::table('site_domain_rerenders')->where('site_id', $r->site_id)->where('updated_at', $r->updated_at)->delete();
                    $n++;

                    continue;
                }
                $err = 'busy';
            } catch (Throwable $e) {
                $err = class_basename($e).'：'.mb_substr($e->getMessage(), 0, 200);
            }
            Log::warning('site.domain.rerender_failed', ['site_id' => $r->site_id, 'error' => $err]);
            DB::table('site_domain_rerenders')->where('site_id', $r->site_id)->update(['attempts' => $r->attempts + 1, 'run_at' => now()->addMinutes(min(60, 2 ** min(6, $r->attempts + 1)))]);
        }

        return $n;
    }

    /** false = 正在发布，稍后再来 */
    private function site(int $siteId): bool
    {
        $lock = Cache::lock('site:publish:'.$siteId, 300);   // 和 Publisher 同一把锁
        if (! $lock->get()) {
            return false;
        }
        $tmp = null;
        try {
            $site = Site::query()->find($siteId);
            $dir = $site !== null ? $this->fs->currentVersionDir($siteId) : null;
            $v = $site?->published_version_id !== null ? SiteVersion::query()->find($site->published_version_id) : null;
            if ($dir === null || $v === null) {
                return true;   // 没有线上版本：下次发布自然是对的
            }
            $tmp = $this->fs->buildDir($siteId, 0);
            $this->builder->buildAll($site, $v->liveConfig(), $tmp);   // 换网址不改内容：改造前发布的版本照旧连草稿一起显示（XK）
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tmp, \FilesystemIterator::SKIP_DOTS));
            $rels = [];
            foreach ($it as $f) {
                /** @var \SplFileInfo $f */
                if ($f->isFile() && ! $f->isLink()) {
                    $rels[] = substr($f->getPathname(), strlen($tmp) + 1);
                }
            }
            // 先换样式、脚本，再换页面：页面里的 ?v= 出现时，对应的文件必须已经在
            usort($rels, static fn (string $a, string $b): int => [! str_starts_with($a, '_assets/'), $a] <=> [! str_starts_with($b, '_assets/'), $b]);
            foreach ($rels as $rel) {
                $new = (string) file_get_contents($tmp.'/'.$rel);
                if (! is_file($dir.'/'.$rel) || file_get_contents($dir.'/'.$rel) !== $new) {
                    $this->fs->write($dir, $rel, $new);
                }
            }
            if (! is_file($tmp.'/sitemap.xml') && is_file($dir.'/sitemap.xml')) {
                $this->fs->remove($dir.'/sitemap.xml');
            }

            return true;
        } finally {
            $tmp !== null && $this->fs->remove($tmp);
            $lock->release();
        }
    }
}
