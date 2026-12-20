<?php

namespace App\Site\Publish;

use App\Site\Access\BindingGuard;
use App\Site\Access\SourceAccess;
use App\Site\Catalog\SectionRegistry;
use App\Site\Content\ContentReader;
use App\Site\Models\Site;
use App\Site\Render\AssetBundle;
use App\Site\Render\Renderer;
use App\Site\Support\SiteException;

/**
 * 把一份配置生成静态文件（S1-接口 §4.3）。发布时整站生成；内容源变化时只重生成受影响的页面（H8）。
 */
class StaticBuilder
{
    public function __construct(
        private readonly Renderer $renderer,
        private readonly AssetBundle $bundle,
        private readonly SectionRegistry $sections,
        private readonly ContentReader $content,
        private readonly PublishFs $fs,
    ) {}

    /**
     * 整站生成到 $dir。返回 [文件数, 字节数, 内容源哈希 [page_key][section_id] => hash]。
     *
     * @return array{files: int, bytes: int, hashes: array<string, array<string, string>>}
     */
    public function buildAll(Site $site, array $config, string $dir): array
    {
        $this->renderer->forgetAssets($site->id);
        $this->renderer->takeScripts();
        $b = $this->bundle->build($site, $config);
        $files = 0;
        $bytes = 0;
        $bytes += $this->fs->write($dir, '_assets/site.css', $b['css']);
        $bytes += $this->fs->write($dir, '_assets/site.js', $b['js']);
        $files += 2;
        foreach ($b['statics'] as $rel => $from) {
            $bytes += $this->fs->copy($dir, '_assets/static/'.$rel, $from);
            $files++;
        }
        $this->fs->write($dir, 'robots.txt', "User-agent: *\nAllow: /\n");
        $files++;
        $hashes = [];
        foreach ((array) $config['pages'] as $page) {
            if (! ($page['visible'] ?? true)) {
                continue;
            }
            $r = $this->buildPage($site, $config, $page, $dir, $b['version']);
            $files += $r['files'];
            $bytes += $r['bytes'];
            if ($r['hashes'] !== []) {
                $hashes[$page['key']] = $r['hashes'];
            }
        }

        return ['files' => $files, 'bytes' => $bytes, 'hashes' => $hashes];
    }

    /**
     * 一页（含它的条目详情页）。先把带数据源的区块读好（读一次，页面和详情页共用），读失败就抛（发布失败 / 重渲跳过）。
     *
     * @return array{files: int, bytes: int, hashes: array<string, string>}
     */
    public function buildPage(Site $site, array $config, array $page, string $dir, string $assetVersion): array
    {
        $pre = [];
        $hashes = [];
        $details = [];
        foreach ((array) $page['sections'] as $sec) {
            if (! ($sec['visible'] ?? true) || ! isset($sec['source'])) {
                continue;
            }
            $def = $this->sections->get((string) $sec['type']);
            if ($def === null || ! $def['collection']) {
                continue;
            }
            $r = $this->readSafe($site, $sec, $def['slots'], $page);
            $pre[$sec['id']] = $r;
            $hashes[$sec['id']] = hash('sha256', json_encode([$r['items'], $r['total']], JSON_UNESCAPED_UNICODE) ?: '');
            if ($def['detail']) {
                $max = (int) config('site.max_detail_items', 200);
                $all = $r['total'] > count($r['items']) && $max > count($r['items'])
                    ? $this->readSafe($site, $sec, $def['slots'], $page, $max)['items']
                    : $r['items'];
                $details[] = [$sec, array_slice($all, 0, $max)];
                $hashes[$sec['id']] = hash('sha256', $hashes[$sec['id']].json_encode($all, JSON_UNESCAPED_UNICODE));
            }
        }
        $opt = ['mode' => 'publish', 'strict' => true, 'asset_version' => $assetVersion, 'items' => $pre];
        $html = \App\Support\FileLink::forever($this->renderer->renderPage($site, $config, $page['key'], $opt));
        $base = $page['path'] === '' ? '' : $page['path'].'/';
        $bytes = $this->fs->write($dir, $base.'index.html', $html);
        $files = 1;
        foreach ($details as [$sec, $items]) {
            foreach ($items as $item) {
                if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) ($item['id'] ?? '')) !== 1) {
                    continue;
                }
                $d = \App\Support\FileLink::forever($this->renderer->renderDetail($site, $config, $page['key'], $sec, $item, $opt));
                $bytes += $this->fs->write($dir, $base.'item/'.$item['id'].'/index.html', $d);
                $files++;
            }
        }

        [$f, $b] = $this->writeScripts($dir);
        $files += $f;
        $bytes += $b;

        return ['files' => $files, 'bytes' => $bytes, 'hashes' => $hashes];
    }

    /**
     * 改造前发布的版本会把没提交的草稿一起显示（XK）：告诉发布的人这次发布后少几条。
     *
     * @return list<array{code: string, message: string, path: string, level: string}>
     */
    public function draftNotices(Site $site, array $config): array
    {
        if ($site->published_version_id === null || BindingGuard::submittedOnly($site)) {
            return [];
        }
        $out = [];
        foreach (SourceAccess::sources($config) as $path => $src) {
            try {
                $n = $this->content->read($site, $src + ['drafts' => true], [], 1, 1)['total'] - $this->content->read($site, $src, [], 1, 1)['total'];
            } catch (SiteException) {
                continue;
            }
            if ($n > 0) {
                $out[] = ['code' => 'drafts_hidden', 'message' => "有 {$n} 条还没提交的草稿现在显示在官网上，这次发布后不再显示；要留着就先到表单里提交", 'path' => $path.'.source', 'level' => 'warn'];
            }
        }

        return $out;
    }

    /** 渲染器抽出来的内联脚本 → _assets/inline-*.js */
    private function writeScripts(string $dir): array
    {
        $files = 0;
        $bytes = 0;
        foreach ($this->renderer->takeScripts() as $name => $code) {
            if (preg_match('/^inline-[a-f0-9]{12}\.js$/', $name) === 1) {
                $bytes += $this->fs->write($dir, '_assets/'.$name, $code);
                $files++;
            }
        }

        return [$files, $bytes];
    }

    /** 当前版本的 _assets 版本串（内容重渲时沿用，不改 css/js） */
    public function assetVersion(Site $site, array $config): string
    {
        return $this->bundle->build($site, $config)['version'];
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    private function readSafe(Site $site, array $sec, array $slots, array $page, ?int $max = null): array
    {
        try {
            if ($max === null) {
                return $this->content->read($site, $sec['source'], $slots);
            }
            // 详情页要全部条目（≤ max）：按 50 一页翻
            $items = [];
            $total = 0;
            for ($p = 1; count($items) < $max && $p <= 10; $p++) {
                $r = $this->content->read($site, $sec['source'], $slots, $p, 50);
                $items = array_merge($items, $r['items']);
                $total = $r['total'];
                if (count($r['items']) < 50) {
                    break;
                }
            }

            return ['items' => array_slice($items, 0, $max), 'total' => $total];
        } catch (SiteException $e) {
            throw new SiteException(422, 'SITE_SOURCE_FAILED', '「'.$page['title'].'」页的区块（'.$sec['id'].'）读数据失败：'.$e->getMessage());
        }
    }
}
