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
    /** 详情页或列表分页的写法变了就加 1：已上线的网站下一轮自动更新时重新生成一次，不用重新发布 */
    private const DETAIL_REV = 'd3|';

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

        $files += \App\SiteDomain\Services\SeoFiles::write($site, $dir, $this->fs);   // 有自有主域名时写站点地图（契约 51）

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
        $paging = $this->renderer->listPaging($page);
        $listAll = null;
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
            $isList = $paging !== null && $paging['id'] === $sec['id'];
            if ($def['detail'] || $isList) {   // 详情页和列表分页共用这一份（最多 max 条）
                $max = (int) config('site.max_detail_items', 200);
                $all = $r['total'] > count($r['items']) && $max > count($r['items'])
                    ? $this->readSafe($site, $sec, $def['slots'], $page, $max)['items']
                    : $r['items'];
                $all = array_slice($all, 0, $max);
                if ($def['detail']) {
                    $details[] = [$sec, $all];
                }
                if ($isList) {
                    $listAll = $all;
                }
                $hashes[$sec['id']] = hash('sha256', self::DETAIL_REV.$hashes[$sec['id']].json_encode($all, JSON_UNESCAPED_UNICODE));
            }
        }
        $opt = ['mode' => 'publish', 'strict' => true, 'asset_version' => $assetVersion, 'items' => $pre];
        $base = $page['path'] === '' ? '' : $page['path'].'/';
        $bytes = 0;
        $files = 0;
        $chunks = $listAll === null || $listAll === [] ? [null] : array_chunk($listAll, $paging['per']);
        foreach ($chunks as $i => $chunk) {   // 列表页：第 1 页是原来的网址，第 2 页起 <path>/page/<n>/
            $html = $this->renderer->renderPage($site, $config, $page['key'], $opt + ($chunk === null ? [] : ['list' => ['items' => $chunk, 'page' => $i + 1, 'pages' => count($chunks)]]));
            $bytes += $this->fs->write($dir, $base.($i === 0 ? '' : 'page/'.($i + 1).'/').'index.html', $html);
            $files++;
        }
        foreach ($details as [$sec, $items]) {
            // 上一篇 / 下一篇就是这份已经排好序的条目里挨着的两条（同列表的次序和范围），不再另外查
            $items = array_values(array_column(array_filter($items, static fn (array $i): bool => preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string) ($i['id'] ?? '')) === 1), null, 'id'));
            foreach ($items as $n => $item) {
                $d = $this->renderer->renderDetail($site, $config, $page['key'], $sec, $item, ['prev' => self::sibling($items[$n - 1] ?? null), 'next' => self::sibling($items[$n + 1] ?? null)] + $opt);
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

    /**
     * 详情页之间的链接：都在同一个 item/ 目录下。
     *
     * @param  array<string, mixed>|null  $item
     * @return array{title: string, url: string}|null
     */
    private static function sibling(?array $item): ?array
    {
        if ($item === null) {
            return null;
        }
        $title = trim((string) ($item['title'] ?? $item['name'] ?? ''));

        return ['title' => $title !== '' ? $title : '未命名', 'url' => '../'.$item['id'].'/'];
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

    /**
     * 线上目录里现有 css/js 的版本串（内容重渲时沿用，不改 css/js）。按目录里的文件算，不按程序现在会生成的算：
     * 平台改过样式、网站还没重新发布时两者不一样，写错了浏览器会把旧样式当新的长期留着。
     */
    public function assetVersion(Site $site, array $config, string $dir): string
    {
        $css = @file_get_contents($dir.'/_assets/site.css');
        $js = @file_get_contents($dir.'/_assets/site.js');

        return $css !== false && $js !== false ? AssetBundle::version($css, $js) : $this->bundle->build($site, $config)['version'];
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
