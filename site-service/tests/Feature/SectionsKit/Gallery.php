<?php

namespace Tests\Feature\SectionsKit;

/**
 * 区块画廊静态页生成：所有区块 × 变体 × 主题（fixture 渲染）+ 每套主题的首页 / 列表页 / 详情页 / 单页示例 + 索引页。
 * 输出到 product/site-handoff/S2-gallery/（相对链接，浏览器直接打开）。
 */
class Gallery
{
    private const THEMES = ['steady-blue' => '稳重蓝', 'tech-dark' => '科技深色', 'clean-white' => '简约白'];

    /** 与原型「③ 官网效果」一致的首页区块组合 */
    private const HOME = [
        ['nav', 'bar'], ['hero', 'carousel'], ['stats', 'inline'], ['service_grid', 'icon4'], ['text_image', 'left'], ['case_wall', 'grid'],
        ['disclosure', 'table'], ['news_list', 'feature'], ['partners', 'wall'], ['lead_form', 'split'], ['cta', 'banner'], ['footer', 'columns'],
    ];

    private const GX_CSS = '.gx-bar{position:sticky;top:0;z-index:90;background:#14161a;color:#cfd3da;font:13px/1.4 -apple-system,"PingFang SC",sans-serif;display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center;padding:8px 16px}'
        . '.gx-bar a{color:#cfd3da}.gx-bar a.on{color:#fff;font-weight:600;text-decoration:underline}.gx-bar b{color:#fff}'
        . '.gx-label{background:#fffbe6;border-top:2px solid #f0b400;color:#614700;font:13px/1.4 -apple-system,"PingFang SC",sans-serif;padding:7px 16px;display:flex;gap:12px;align-items:center}'
        . '.gx-label code{background:#fff3c4;padding:1px 6px;border-radius:4px;color:#7a5600}.gx-label span{color:#8c6d1f}'
        . '.gx-demo{position:relative}.gx-demo .s-nav.sticky{position:relative}.gx-demo .s-nav.v-transparent,.gx-demo .s-nav.v-transparent.solid{position:absolute}';

    public function __construct(private SectionsSuite $suite)
    {
    }

    public function build(string $out): array
    {
        @mkdir($out, 0777, true);
        $written = [];
        foreach (self::THEMES as $th => $name) {
            $written[] = $this->write("$out/$th.html", $this->allSections($th));
            $written[] = $this->write("$out/$th-home.html", $this->home($th));
            foreach (['list', 'detail', 'single'] as $tpl) {
                $written[] = $this->write("$out/$th-$tpl.html", $this->subPage($th, $tpl));
            }
        }
        $written[] = $this->write("$out/index.html", $this->index());
        return $written;
    }

    private function write(string $f, string $html): string
    {
        file_put_contents($f, $html);
        return basename($f);
    }

    private function site(): array
    {
        $s = $this->suite->site();
        $s['base_url'] = './';
        return $s;
    }

    private function bar(string $th, string $cur): string
    {
        $h = '<div class="gx-bar"><b>区块画廊</b><a href="index.html">索引</a>';
        foreach (self::THEMES as $k => $n) {
            $h .= ' | <b>' . $n . '</b>';
            foreach (['' => '全部区块', '-home' => '首页', '-list' => '列表页', '-detail' => '详情页', '-single' => '单页'] as $suf => $lab) {
                $on = ($k === $th && $suf === $cur) ? ' class="on"' : '';
                $h .= ' <a' . $on . ' href="' . $k . $suf . '.html">' . $lab . '</a>';
            }
        }
        return $h . '</div>';
    }

    private function allSections(string $th): string
    {
        $r = $this->suite->r;
        $site = $this->site();
        $page = ['key' => 'home', 'title' => '区块画廊', 'seo' => ['title' => '区块画廊 · ' . self::THEMES[$th], 'description' => '津点云官网区块库：18 个区块全部变体在「' . self::THEMES[$th] . '」主题下的效果']];
        $content = $this->bar($th, '');
        $types = [];
        $order = ['nav', 'hero', 'stats', 'service_grid', 'text_image', 'case_wall', 'partners', 'news_list', 'disclosure', 'certificates', 'team', 'timeline', 'jobs', 'downloads', 'lead_form', 'contact', 'cta', 'footer'];
        $i = 0;
        foreach ($order as $n => $t) {
            $schema = $r->schema($t);
            foreach ($schema['x-section']['variants'] as $v) {
                $i++;
                $types[] = $t;
                $content .= '<div class="gx-label" id="' . $t . '-' . $v['key'] . '"><b>' . ($n + 1) . ' · ' . htmlspecialchars($schema['title']) . '</b> 变体：'
                    . htmlspecialchars($v['title']) . ' <code>' . $t . ' / ' . $v['key'] . '</code><span>' . htmlspecialchars($v['description']) . '</span></div>';
                $html = $r->renderSection($t, $v['key'], $r->fixtureProps($t, $v['key']), $r->fixtureItems($t), $site, $page, 'g' . $i);
                if ($t === 'nav') {
                    // 透明悬浮导航需要叠在首屏大图上演示
                    $hero = $v['key'] === 'transparent' ? $r->renderSection('hero', 'single', array_merge($r->fixtureProps('hero', 'single'), ['height' => 300]), null, $site, ['key' => 'demo'], 'gh' . $i) : '';
                    $html = '<div class="gx-demo">' . $html . $hero . '</div>';
                    $types[] = 'hero';
                }
                $content .= $html;
            }
        }
        $css = $r->css($th, $types) . self::GX_CSS;
        return $r->renderLayout($th, $site, $page, $css, '', $content, '');
    }

    private function homeSections(): array
    {
        $r = $this->suite->r;
        $out = [];
        foreach (self::HOME as [$t, $v]) {
            $out[] = [$t, $v, $r->fixtureProps($t, $v), $r->fixtureItems($t)];
        }
        return $out;
    }

    private function home(string $th): string
    {
        $html = $this->suite->r->renderPage($th, $this->site(), ['key' => 'home', 'title' => '首页'], $this->homeSections());
        return $this->injectBar($html, $th, '-home');
    }

    private function injectBar(string $html, string $th, string $cur): string
    {
        $html = str_replace('</style>', self::GX_CSS . '</style>', $html, $cnt);
        return preg_replace('/(<body[^>]*>)/', '$1' . $this->bar($th, $cur), $html, 1);
    }

    private function subPage(string $th, string $tpl): string
    {
        $r = $this->suite->r;
        $site = $this->site();
        $nav = ['nav', 'bar', $r->fixtureProps('nav', 'bar')];
        $foot = ['footer', 'columns', $r->fixtureProps('footer', 'columns')];
        $types = ['nav', 'footer'];
        if ($tpl === 'list') {
            $page = ['key' => 'news', 'title' => '资讯中心', 'banner' => ['subtitle' => 'NEWS CENTER', 'image' => null]];
            $items = $r->fixtureItems('news_list');
            $items = array_merge($items, array_map(fn ($x) => array_merge($x, ['title' => $x['title'] . '（续）']), $items));
            $data = ['crumbs' => [['title' => '资讯中心', 'url' => 'page:news']], 'list' => [
                'kind' => 'news', 'variant' => 'list', 'items' => $items,
                'categories' => [['title' => '全部', 'url' => 'page:news', 'active' => true], ['title' => '公司动态', 'url' => '/news/company/'], ['title' => '行业资讯', 'url' => '/news/industry/']],
                'pagination' => ['current' => 1, 'total' => 3, 'prev' => null, 'next' => '/news/page/2/', 'pages' => [['n' => 1, 'url' => 'page:news'], ['n' => 2, 'url' => '/news/page/2/'], ['n' => 3, 'url' => '/news/page/3/']]],
            ]];
            $types[] = 'news_list';
        } elseif ($tpl === 'detail') {
            $page = ['key' => 'news', 'title' => '资讯中心', 'banner' => ['subtitle' => 'NEWS CENTER'], 'seo' => ['title' => '公司顺利通过职业卫生技术服务机构资质复审 - 海川安全卫生评价有限公司']];
            $data = ['crumbs' => [['title' => '资讯中心', 'url' => 'page:news'], ['title' => '正文', 'url' => null]], 'record' => [
                'title' => '公司顺利通过职业卫生技术服务机构资质复审', 'date' => '2026-12-09', 'category' => '公司动态', 'cover' => null,
                'body' => '<p>近日，经专家组现场评审，我公司顺利通过<strong>职业卫生技术服务机构资质复审</strong>，服务范围进一步扩大。</p><h3>评审要点</h3><ul><li>技术人员配备与能力</li><li>实验室仪器设备与质量控制</li><li>近三年项目报告抽查</li></ul><p>公司将以此为契机，持续提升技术服务质量。了解更多请<a href="/contact/">联系我们</a>。</p>',
                'meta' => [['来源', '本站'], ['发布部门', '综合办公室']],
                'attachments' => [['title' => '资质证书（扫描件）.pdf', 'url' => '/files/cert.pdf']],
                'prev' => ['title' => '新版《工作场所有害因素职业接触限值》解读', 'url' => '/news/2/'], 'next' => null, 'back' => ['title' => '资讯中心', 'url' => 'page:news'],
            ]];
        } else {
            $page = ['key' => 'about', 'title' => '关于我们', 'banner' => ['subtitle' => 'ABOUT US']];
            $body = '';
            foreach ([['text_image', 'right'], ['timeline', 'vertical'], ['team', 'cards'], ['certificates', 'gallery'], ['contact', 'card']] as $k => [$t, $v]) {
                $body .= $r->renderSection($t, $v, $r->fixtureProps($t, $v), $r->fixtureItems($t), $site, $page, 'b' . $k);
                $types[] = $t;
            }
            $data = ['crumbs' => [['title' => '关于我们', 'url' => 'page:about']], 'body' => $body];
        }
        $content = $r->renderView("site-pages::$tpl", array_merge(['page' => $page], $data), $site);
        $header = $r->renderSection('nav', 'bar', $nav[2], null, $site, $page, 'n');
        $footer = $r->renderSection('footer', 'columns', $foot[2], null, $site, $page, 'f');
        $css = $r->css($th, $types, true) . self::GX_CSS;
        $html = $r->renderLayout($th, $site, $page, $css, $header, $content, $footer);
        return preg_replace('/(<body[^>]*>)/', '$1' . $this->bar($th, '-' . $tpl), $html, 1);
    }

    private function index(): string
    {
        $r = $this->suite->r;
        $rows = '';
        $n = 0;
        foreach (['nav', 'hero', 'stats', 'service_grid', 'text_image', 'case_wall', 'partners', 'news_list', 'disclosure', 'certificates', 'team', 'timeline', 'jobs', 'downloads', 'lead_form', 'contact', 'cta', 'footer'] as $t) {
            $s = $r->schema($t);
            $n++;
            $vs = [];
            foreach ($s['x-section']['variants'] as $v) {
                $links = [];
                foreach (self::THEMES as $k => $nm) {
                    $links[] = '<a href="' . $k . '.html#' . $t . '-' . $v['key'] . '">' . $nm . '</a>';
                }
                $vs[] = '<li><b>' . htmlspecialchars($v['title']) . '</b> <code>' . $v['key'] . '</code> — ' . implode(' · ', $links) . '</li>';
            }
            $src = isset($s['x-section']['source']) ? '可绑定表单（' . htmlspecialchars($s['x-section']['source']['collection']) . '）' : '区块内参数';
            $rows .= '<tr><td>' . $n . '</td><td><b>' . htmlspecialchars($s['title']) . '</b><br><code>' . $t . '</code></td><td>' . htmlspecialchars($s['description']) . '<br><small>数据：' . $src . ' · 参数 ' . count($s['properties']) . ' 个</small></td><td><ul>' . implode('', $vs) . '</ul></td></tr>';
        }
        $themes = '';
        foreach (self::THEMES as $k => $nm) {
            $t = $r->theme($k);
            $sw = '';
            foreach ($t['preview']['swatches'] as $c) {
                $sw .= '<i style="background:' . htmlspecialchars($c) . '"></i>';
            }
            $themes .= '<div class="th"><h3>' . $nm . ' <code>' . $k . '</code></h3><p>' . htmlspecialchars($t['description']) . '</p><p class="sw">' . $sw . '</p>'
                . '<p><a href="' . $k . '.html">全部区块</a> · <a href="' . $k . '-home.html">首页</a> · <a href="' . $k . '-list.html">列表页</a> · <a href="' . $k . '-detail.html">详情页</a> · <a href="' . $k . '-single.html">单页</a></p>'
                . '<div class="pv"><div class="pc"><iframe src="' . $k . '-home.html" title="' . $nm . ' 电脑" loading="lazy"></iframe></div><div class="mb"><iframe src="' . $k . '-home.html" title="' . $nm . ' 手机" loading="lazy"></iframe></div></div></div>';
        }
        return '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>S2 区块画廊 · 津点云企业官网</title><style>'
            . 'body{margin:0;font:14px/1.6 -apple-system,"PingFang SC","Microsoft YaHei",sans-serif;color:#1f2329;background:#f4f5f7}main{max-width:1280px;margin:0 auto;padding:24px}'
            . 'h1{font-size:22px}code{background:#eef0f3;padding:1px 6px;border-radius:4px;font-size:12px}a{color:#1F5FBF}'
            . '.ths{display:grid;gap:22px}.th{background:#fff;border-radius:10px;padding:18px 20px;box-shadow:0 1px 6px rgba(0,0,0,.06)}.th h3{margin:0 0 4px}.th p{margin:4px 0}'
            . '.sw i{display:inline-block;width:26px;height:26px;border-radius:5px;margin-right:6px;border:1px solid #ddd}'
            . '.pv{display:flex;gap:20px;align-items:flex-start;margin-top:12px}.pc{width:830px;height:560px;overflow:hidden;border:1px solid #ddd;border-radius:6px;flex-shrink:0}'
            . '.pc iframe{width:1280px;height:864px;border:0;transform:scale(.648);transform-origin:0 0}.mb{width:390px;height:560px;border:10px solid #111;border-radius:30px;overflow:hidden;flex-shrink:0}.mb iframe{width:100%;height:100%;border:0}'
            . 'table{width:100%;border-collapse:collapse;background:#fff;border-radius:10px;overflow:hidden;margin-top:24px}td{border-bottom:1px solid #eee;padding:10px;vertical-align:top}td ul{margin:0;padding-left:18px}small{color:#86909c}'
            . '@media(max-width:1300px){.pv{flex-direction:column}.pc{width:100%;max-width:830px}}'
            . '</style></head><body><main><h1>S2 区块画廊 · 18 个区块 × 变体 × 3 套主题</h1>'
            . '<p>全部页面由 <code>site-service/resources</code> 下的区块/主题模板用各区块 <code>fixture.json</code> 渲染生成（未上传图片处显示主题色占位，与原型一致）。右侧手机框为 390px 宽的真实断点效果。</p>'
            . '<div class="ths">' . $themes . '</div><table><tr><td>#</td><td>区块</td><td>说明</td><td>变体（点主题名跳到该变体）</td></tr>' . $rows . '</table></main></body></html>';
    }
}
