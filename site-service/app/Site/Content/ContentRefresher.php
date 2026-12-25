<?php

namespace App\Site\Content;

use App\Site\Catalog\SectionRegistry;
use App\Site\Models\Site;
use App\Site\Models\SiteVersion;
use App\Site\Publish\PublishFs;
use App\Site\Publish\StaticBuilder;
use App\Site\Support\SiteException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 内容源增量重渲（H8）：每 5 分钟，对每个线上站点的线上版本，逐个带数据源的区块读一遍、算哈希，
 * 和 site_source_state 比；变了的页面（连同它的详情页）重新生成，原子替换 current 目录里的那几个文件。
 * 读失败的区块跳过（保留原文件），下一轮再试。
 */
class ContentRefresher
{
    public function __construct(
        private readonly StaticBuilder $builder,
        private readonly SectionRegistry $sections,
        private readonly PublishFs $fs,
    ) {}

    /** @return array{sites: int, pages: int, errors: int} */
    public function run(?int $onlySiteId = null): array
    {
        $out = ['sites' => 0, 'pages' => 0, 'errors' => 0];
        $q = Site::query()->where('status', 'published')->where('offline', false)->where('maintenance', false)->whereNotNull('published_version_id');
        if ($onlySiteId !== null) {
            $q->whereKey($onlySiteId);
        }
        foreach ($q->cursor() as $site) {
            $out['sites']++;
            try {
                $r = $this->refreshSite($site);
                $out['pages'] += $r['pages'];
                $out['errors'] += $r['errors'];
            } catch (Throwable $e) {
                $out['errors']++;
                Log::warning('site.refresh.failed', ['site_id' => $site->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        return $out;
    }

    /** @return array{pages: int, errors: int} */
    public function refreshSite(Site $site): array
    {
        $version = SiteVersion::query()->find($site->published_version_id);
        $dir = $this->fs->currentVersionDir($site->id);
        if ($version === null || $dir === null || $version->status !== 'live') {
            return ['pages' => 0, 'errors' => 0];
        }
        $config = $version->liveConfig();
        $state = DB::table('site_source_state')->where('site_id', $site->id)->get()->keyBy(fn ($r) => $r->page_key.'|'.$r->section_id);
        $assetVersion = null;
        $pages = 0;
        $errors = 0;
        foreach ((array) ($config['pages'] ?? []) as $page) {
            if (! ($page['visible'] ?? true)) {
                continue;
            }
            $hasSource = false;
            foreach ((array) $page['sections'] as $sec) {
                if (($sec['visible'] ?? true) && isset($sec['source']) && ($this->sections->get((string) $sec['type'])['collection'] ?? false)) {
                    $hasSource = true;
                }
            }
            if (! $hasSource) {
                continue;
            }
            $assetVersion ??= $this->builder->assetVersion($site, $config, $dir);
            // 先生成到临时目录，比哈希；变了才把文件搬进 current
            $tmp = $this->fs->buildDir($site->id, 0);
            try {
                $r = $this->builder->buildPage($site, $config, $page, $tmp, $assetVersion);
            } catch (SiteException $e) {
                $this->fs->remove($tmp);
                $errors++;
                foreach ((array) $page['sections'] as $sec) {
                    if (isset($sec['source'])) {
                        DB::table('site_source_state')->updateOrInsert(['site_id' => $site->id, 'page_key' => $page['key'], 'section_id' => $sec['id']],
                            ['checked_at' => now(), 'error' => mb_substr($e->getMessage(), 0, 200), 'updated_at' => now()]);
                    }
                }

                continue;
            }
            $changed = false;
            foreach ($r['hashes'] as $sid => $h) {
                $old = $state[$page['key'].'|'.$sid] ?? null;
                if ($old === null || $old->hash !== $h) {
                    $changed = true;
                }
            }
            if ($changed) {
                $this->moveInto($tmp, $dir, $page['path']);
                $pages++;
            }
            $this->fs->remove($tmp);
            foreach ($r['hashes'] as $sid => $h) {
                $old = $state[$page['key'].'|'.$sid] ?? null;
                DB::table('site_source_state')->updateOrInsert(['site_id' => $site->id, 'page_key' => $page['key'], 'section_id' => $sid], [
                    'hash' => $h, 'checked_at' => now(), 'error' => null, 'updated_at' => now(),
                    'changed_at' => $old === null || $old->hash !== $h ? now() : $old->changed_at,
                ]);
            }
        }

        return ['pages' => $pages, 'errors' => $errors];
    }

    /** 把临时目录里这一页的文件逐个原子替换进 current（多出来的旧详情页、旧的列表第 n 页删掉） */
    private function moveInto(string $tmp, string $dir, string $path): void
    {
        $base = $path === '' ? '' : $path.'/';
        $src = $tmp.'/'.$base;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($src, \FilesystemIterator::SKIP_DOTS));
        $written = [];
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if (! $f->isFile()) {
                continue;
            }
            $rel = $base.substr($f->getPathname(), strlen($src));
            // 首页那一份只带 index.html 和 item/；别的页面的目录不动
            if ($path === '' && $rel !== 'index.html' && ! str_starts_with($rel, 'item/')) {
                continue;
            }
            $this->fs->write($dir, $rel, (string) file_get_contents($f->getPathname()));
            $written[$rel] = true;
        }
        foreach (glob($tmp.'/_assets/inline-*.js') ?: [] as $js) {
            $this->fs->write($dir, '_assets/'.basename($js), (string) file_get_contents($js));
        }
        // 首页没有列表分页，而且根目录下的 page/ 可能是客户自己建的页面，不动它
        foreach ($path === '' ? ['item'] : ['item', 'page'] as $sub) {
            $items = $dir.'/'.$base.$sub;
            if (is_dir($items)) {
                foreach (scandir($items) ?: [] as $id) {
                    if ($id === '.' || $id === '..') {
                        continue;
                    }
                    if (! isset($written[$base.$sub.'/'.$id.'/index.html'])) {
                        $this->fs->remove($items.'/'.$id);
                    }
                }
            }
        }
    }
}
