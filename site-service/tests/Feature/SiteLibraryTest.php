<?php

namespace Tests\Feature;

use App\Site\Config\Formats;
use App\Site\Config\SchemaValidator;
use App\SiteLibrary\HeroAutofill;
use App\SiteLibrary\LibraryCatalog;
use App\SiteLibrary\Models\LibraryItem;
use Illuminate\Support\Facades\Artisan;
use Tests\Feature\SiteAiKit\SiteAiTesting;
use Tests\Feature\SitePartnerKit\KitSupport;
use Tests\TestCase;

/** 平台素材库（契约 product/50）：导入、接口、渲染、下架、地址安全、自动配图 */
class SiteLibraryTest extends TestCase
{
    use KitSupport;
    use SiteAiTesting;
    use SiteCoreSupport;

    private string $src = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->src = sys_get_temp_dir().'/jdy2-lib-'.bin2hex(random_bytes(4));
        mkdir($this->src);
        $this->publishRoot .= '/pub';   // 收尾由基类删（外层目录）
        mkdir($this->publishRoot);
        config(['site.publish_root' => $this->publishRoot]);
        if (! str_starts_with($this->name(), 'test_ai_')) {
            $this->fakePlatform();   // Http::fake 先登记的先匹配：AI 用例自己登记
        }
    }

    protected function tearDown(): void
    {
        if (str_starts_with($this->src, sys_get_temp_dir().'/jdy2-lib-')) {
            exec('rm -rf '.escapeshellarg($this->src));
        }
        parent::tearDown();
    }

    /** 造一个风格目录：6 张图（1–3 白字、4–6 深色字）、2 套 */
    private function style(string $style = 'demo', ?callable $edit = null, int $shade = 0): string
    {
        $dir = $this->src.'/'.$style;
        @mkdir($dir.'/img', 0755, true);
        $items = [];
        foreach (range(1, 6) as $n) {
            $id = $style.'-00'.$n;
            foreach (['pc' => [1920, 800], 'm' => [1080, 1200], 'thumb' => [480, 200]] as $size => [$w, $h]) {
                $im = imagecreatetruecolor($w, $h);
                imagefill($im, 0, 0, imagecolorallocate($im, $n > 3 ? 220 : 20, $n * 20 + $shade, crc32($style) % 200));
                imagewebp($im, "{$dir}/img/{$id}-{$size}.webp", 60);
            }
            $items[] = ['id' => $id, 'name' => "图{$n}", 'kind' => $n < 3 ? 'banner' : 'slide', 'text' => $n > 3 ? 'dark' : 'light', 'align' => 'left', 'overlay' => 20 + $n,
                'colors' => [$n > 3 ? '#f0f4ff' : '#0b1e3f', '#1f6feb'], 'industries' => $n === 1 ? ['通用', '安全'] : ['软件'], 'alt' => "说明{$n}",
                'source' => $n === 2 ? ['type' => 'cc0', 'page' => 'https://example.org/p', 'file' => 'https://example.org/f.jpg', 'author' => '张', 'license' => 'CC0', 'license_url' => 'https://creativecommons.org/publicdomain/zero/1.0/', 'sha256' => str_repeat('a', 64), 'fetched_at' => '2026-12-23'] : ['type' => 'own']];
        }
        $m = ['style' => $style, 'title' => '示例风格', 'items' => $items, 'sets' => [
            ['id' => $style.'-s01', 'name' => '白字三联', 'items' => [$style.'-001', $style.'-002', $style.'-003'], 'industries' => ['安全'], 'height' => 520, 'interval' => 6],
            ['id' => $style.'-s02', 'name' => '深字三联', 'items' => [$style.'-004', $style.'-005', $style.'-006'], 'industries' => ['通用'], 'height' => 480, 'interval' => 4],
        ]];
        if ($edit !== null) {
            $m = $edit($m, $dir);
        }
        file_put_contents($dir.'/manifest.json', json_encode($m, JSON_UNESCAPED_UNICODE));

        return $dir;
    }

    /** 让 demo-001 同时在 $n 套里 */
    private function shared(array $m, int $n): array
    {
        $m['sets'][1]['items'][2] = 'demo-001';
        if ($n > 2) {
            $m['sets'][] = ['id' => 'demo-s03', 'name' => '第三套', 'items' => ['demo-001', 'demo-002', 'demo-004'], 'industries' => ['通用'], 'height' => 500, 'interval' => 5];
        }

        return $m;
    }

    private function import(string $dir, array $opt = []): int
    {
        return Artisan::call('site:library:import', ['dir' => [$dir]] + $opt);
    }

    private function hero(array $config, array $props, string $variant = 'carousel'): array
    {
        $config['pages'] = [['key' => 'home', 'title' => '首页', 'path' => '', 'sections' => [['id' => 'h1', 'type' => 'hero', 'variant' => $variant, 'props' => $props]]]];
        $config['info'] = ['company' => '海川评价', 'icp' => '津ICP备00000000号-1'];

        return $config;
    }

    public function test_import_is_repeatable_and_keeps_old_files(): void
    {
        $dir = $this->style();
        $this->assertSame(0, $this->import($dir, ['--dry-run' => true]), Artisan::output());
        $this->assertSame(0, LibraryItem::query()->count());
        $this->assertDirectoryDoesNotExist($this->publishRoot.'/_library');

        $this->assertSame(0, $this->import($dir), Artisan::output());
        $files = glob($this->publishRoot.'/_library/*.webp');
        $this->assertCount(18, $files);
        $this->assertMatchesRegularExpression('#/demo-001-m\.[a-f0-9]{16}\.webp$#m', implode("\n", $files));
        $this->assertSame('0644', substr(sprintf('%o', fileperms($files[0])), -4));

        // MySQL 的 json 列会重排键：模拟一下，内容没变就不算更新
        $row = LibraryItem::query()->find('demo-001');
        \Illuminate\Support\Facades\DB::table('site_library_items')->where('id', 'demo-001')->update(['files' => json_encode(array_reverse(array_map('array_reverse', $row->files), true))]);
        $this->import($dir);
        $this->assertStringContainsString('没变 6', Artisan::output());
        $this->assertCount(18, glob($this->publishRoot.'/_library/*.webp'));

        // 换了图：新文件名，旧文件还在（已发布的页面还指着它）
        $this->style('demo', null, 5);
        $this->import($dir);
        $this->assertStringContainsString('更新 6', Artisan::output());
        $this->assertGreaterThan(18, count(glob($this->publishRoot.'/_library/*.webp')));
        foreach ($files as $f) {
            $this->assertFileExists($f);
        }

        // --sync：清单里没有的下架；下架的再导入不会自己回来，--relist 才上架
        $this->style('demo', function (array $m): array {
            array_pop($m['items']);
            array_pop($m['sets']);

            return $m;
        }, 5);
        $this->import($dir);
        $this->assertSame(6, LibraryItem::query()->where('status', 'listed')->count());
        $this->import($dir, ['--sync' => true]);
        $this->assertSame('retired', LibraryItem::query()->find('demo-006')->status);
        $this->style('demo', null, 5);
        $this->import($dir);
        $this->assertSame('retired', LibraryItem::query()->find('demo-006')->status);
        $this->import($dir, ['--relist' => true]);
        $this->assertSame('listed', LibraryItem::query()->find('demo-006')->status);
    }

    public function test_bad_manifest_is_refused_as_a_whole(): void
    {
        $cases = [
            '../ 路径' => fn ($m) => array_replace_recursive($m, ['items' => [0 => ['id' => 'demo-../../etc']]]),
            '别的风格前缀' => fn ($m) => array_replace_recursive($m, ['items' => [0 => ['id' => 'other-001']]]),
            '未知行业' => fn ($m) => array_replace_recursive($m, ['items' => [1 => ['industries' => ['航天']]]]),
            '许可缺失' => function ($m) {
                unset($m['items'][1]['source']['license_url']);

                return $m;
            },
            '一张图进三套' => fn ($m) => $this->shared($m, 3),
            '同一套里重复' => fn ($m) => array_replace_recursive($m, ['sets' => [0 => ['items' => [1 => 'demo-001']]]]),
            '遮罩超范围' => fn ($m) => array_replace_recursive($m, ['items' => [0 => ['overlay' => 95]]]),
            '取景超范围' => fn ($m) => array_replace_recursive($m, ['items' => [0 => ['focus_y' => 101]]]),
            '取景是负数' => fn ($m) => array_replace_recursive($m, ['items' => [0 => ['focus_y' => -1]]]),
            '取景不是数字' => fn ($m) => array_replace_recursive($m, ['items' => [0 => ['focus_y' => '70%;x']]]),
            '重复 id' => function ($m) {
                $m['items'][] = $m['items'][0];

                return $m;
            },
            '尺寸不对' => function ($m, $dir) {
                copy($dir.'/img/demo-001-thumb.webp', $dir.'/img/demo-001-pc.webp');

                return $m;
            },
            '不是图片' => function ($m, $dir) {
                file_put_contents($dir.'/img/demo-001-pc.webp', '<?php echo 1;');

                return $m;
            },
            '尾巴夹带' => function ($m, $dir) {
                file_put_contents($dir.'/img/demo-001-pc.webp', '<script>', FILE_APPEND);

                return $m;
            },
            '软链接' => function ($m, $dir) {
                rename($dir.'/img/demo-001-pc.webp', $dir.'/x.webp');
                symlink($dir.'/x.webp', $dir.'/img/demo-001-pc.webp');

                return $m;
            },
            '缺手机图' => function ($m, $dir) {
                unlink($dir.'/img/demo-001-m.webp');

                return $m;
            },
        ];
        foreach ($cases as $name => $edit) {
            exec('rm -rf '.escapeshellarg($this->src.'/demo'));
            $this->assertSame(1, $this->import($this->style('demo', $edit)), $name.' 应拒绝');
            $this->assertSame(0, LibraryItem::query()->count(), $name);
        }
        $this->assertDirectoryDoesNotExist($this->publishRoot.'/_library');
    }

    public function test_one_image_may_be_in_two_sets_but_not_three(): void
    {
        $this->assertSame(0, $this->import($this->style('demo', fn ($m) => $this->shared($m, 2))), Artisan::output());
        $this->assertSame(['demo-004', 'demo-005', 'demo-001'], \App\SiteLibrary\Models\LibrarySet::query()->find('demo-s02')->items);
        $this->assertSame('mixed', \App\SiteLibrary\Models\LibrarySet::query()->find('demo-s02')->text);

        $this->assertSame(1, $this->import($this->style('demo', fn ($m) => $this->shared($m, 3))));
        $this->assertStringContainsString('demo-s03：图片 demo-001 已经在 demo-s01、demo-s02 里（一张图最多进 2 套）', $out = Artisan::output());
        $this->assertStringNotContainsString('不能重复', $out);

        $this->assertSame(1, $this->import($this->style('demo', fn ($m) => array_replace_recursive($m, ['sets' => [0 => ['items' => [1 => 'demo-001']]]]))));
        $this->assertStringContainsString('demo-s01：图片 demo-001 在这一套里出现了 2 次（同一套里不能重复）', $out = Artisan::output());
        $this->assertStringNotContainsString('最多进', $out);
    }

    public function test_retire_restore_and_purge_of_shared_image_affect_both_sets(): void
    {
        $this->import($this->style('demo', fn ($m) => $this->shared($m, 2)));
        $this->openSite();
        $h = $this->gatewayHeaders();
        $sets = fn (): array => array_column($this->getJson('/api/v1/website/library/sets', $h)->assertOk()->json('data.items'), 'id');
        $count = fn (): int => $this->getJson('/api/v1/website/library/facets', $h)->json('data.total.sets');
        $this->assertSame(['demo-s01', 'demo-s02'], $sets());

        Artisan::call('site:library:retire', ['--id' => ['demo-001']]);
        $this->assertSame([[], 0], [$sets(), $count()]);
        $this->getJson('/api/v1/website/library/items/demo-001', $h)->assertOk();
        config(['site_library.autofill' => true]);
        $c = [['theme' => 'x', 'pages' => [['key' => 'home', 'sections' => [['type' => 'hero', 'props' => ['slides' => [['title' => 'a']]]]]]]]];
        $this->assertSame(0, app(HeroAutofill::class)->fill($c, ['company' => 'a', 'industry' => 'safety'])[1], '两套都不拿来自动配图');
        Artisan::call('site:library:restore', ['--id' => ['demo-001']]);
        $this->assertSame([['demo-s01', 'demo-s02'], 2], [$sets(), $count()]);

        // 只下架其中一套：另一套和图片不受影响
        Artisan::call('site:library:retire', ['--set' => ['demo-s01']]);
        $this->assertSame(['demo-s02'], $sets());
        Artisan::call('site:library:restore', ['--set' => ['demo-s01']]);

        // 只属于一套的图下架，不连累另一套
        Artisan::call('site:library:retire', ['--id' => ['demo-002']]);
        $this->assertSame(['demo-s02'], $sets());
        Artisan::call('site:library:restore', ['--id' => ['demo-002']]);

        // 彻底删除：先报还有几套在用，不加确认参数不删
        Artisan::call('site:library:purge', ['--id' => ['demo-001'], '--force' => true]);
        $this->assertStringContainsString('demo-001：还有 2 套在用（demo-s01、demo-s02），没有删', $o = Artisan::output());
        $this->assertStringContainsString('图片 0 张', $o);
        $this->assertNotNull(LibraryItem::query()->find('demo-001'));
        // 只写确认、不写 --force：仍然只是列出
        Artisan::call('site:library:purge', ['--id' => ['demo-001'], '--confirm-sets' => true]);
        $this->assertStringContainsString('加 --force 才删', Artisan::output());
        $this->assertNotNull(LibraryItem::query()->find('demo-001'));
        $this->assertCount(3, glob($this->publishRoot.'/_library/demo-001-*'));
        // 其中一套这次一起删：只报剩下的那套；下架的套装也算在用
        Artisan::call('site:library:retire', ['--set' => ['demo-s02']]);
        Artisan::call('site:library:purge', ['--id' => ['demo-001'], '--set' => ['demo-s01']]);
        $this->assertStringContainsString('demo-001：还有 1 套在用（demo-s02）', Artisan::output());
        Artisan::call('site:library:restore', ['--set' => ['demo-s02']]);
        // 确认后删掉：两套都不再出现，不会以缺图的样子列出来
        Artisan::call('site:library:purge', ['--id' => ['demo-001'], '--force' => true, '--confirm-sets' => true]);
        $this->assertSame([], glob($this->publishRoot.'/_library/demo-001-*'));
        $this->assertNull(LibraryItem::query()->find('demo-001'));
        $this->assertSame([[], 0], [$sets(), $count()]);

        // 整个风格一起清：套装也在这次里，不用另外确认
        Artisan::call('site:library:purge', ['--style' => ['demo'], '--force' => true]);
        $this->assertSame([0, 0], [LibraryItem::query()->count(), \App\SiteLibrary\Models\LibrarySet::query()->count()], Artisan::output());
    }

    public function test_autofill_avoids_sets_sharing_an_image_when_it_can(): void
    {
        $this->import($this->style('demo', function (array $m): array {
            $m = $this->shared($m, 2);
            $m['sets'][] = ['id' => 'demo-s03', 'name' => '第三套', 'items' => ['demo-003', 'demo-006'], 'industries' => ['通用'], 'height' => 500, 'interval' => 5];
            $m['sets'][0] = ['items' => ['demo-001', 'demo-002'], 'industries' => ['通用']] + $m['sets'][0];

            return $m;
        }));
        config(['site_library.autofill' => true]);
        $c = ['theme' => 'x', 'pages' => [['key' => 'home', 'sections' => [['type' => 'hero', 'props' => ['slides' => [['title' => 'a'], ['title' => 'b'], ['title' => 'c']]]]]]]];
        foreach (range(1, 12) as $round) {
            [$out, $n] = app(HeroAutofill::class)->fill([$c, $c], ['company' => 'a', 'industry' => 'general', 'round' => $round]);
            $this->assertSame(2, $n);
            $img = fn (int $i): array => array_column($out[$i]['pages'][0]['sections'][0]['props']['slides'], 'image');
            if (! in_array('lib:demo-003', $img(0), true)) {
                $this->assertSame([], array_values(array_intersect($img(0), $img(1))), "第 {$round} 轮");
            }
        }
    }

    public function test_focus_y_goes_from_manifest_to_preview_and_live_page(): void
    {
        // 旧清单没有这个字段：居中，页面上不多一个字
        $this->import($this->style());
        $this->assertSame(50, LibraryItem::query()->find('demo-001')->focus_y);
        [$site, $config] = $this->openSite();
        $c = $this->hero($config, ['slides' => [
            ['title' => 'A', 'image' => 'lib:demo-001'], ['title' => 'B', 'image' => 'lib:demo-004'],
            ['title' => 'C', 'image' => 'https://cdn.example.com/a.png'], ['title' => 'D', 'image' => 'lib:demo-002'],
        ]]);
        $both = function () use ($site, $c): array {
            $this->saveConfig($c)->assertOk();
            $html = $this->get('/api/v1/website/preview/html', $this->gatewayHeaders())->assertOk()->getContent();
            $html = json_decode($html, true)['data']['html'] ?? $html;
            $this->publish()->assertSuccessful();

            return [$html, (string) file_get_contents($this->live($site['slug']).'/index.html')];
        };
        foreach ($both() as $out) {
            $this->assertStringNotContainsString('--fy:', (string) preg_replace('#<style.*?</style>#s', '', $out));
        }

        // 改清单重新导入：不多出记录，只更新
        $this->import($this->style('demo', fn ($m) => array_replace_recursive($m, ['items' => [0 => ['focus_y' => 80], 3 => ['focus_y' => 0], 1 => ['focus_y' => 50]]])));
        $this->assertStringContainsString('新增 0，更新 2，没变 4', Artisan::output());
        $this->assertSame([80, 0, 50, 6], [LibraryItem::query()->find('demo-001')->focus_y, LibraryItem::query()->find('demo-004')->focus_y, LibraryItem::query()->find('demo-002')->focus_y, LibraryItem::query()->count()]);
        $this->assertCount(18, glob($this->publishRoot.'/_library/*.webp'));
        $h = $this->gatewayHeaders();
        $this->getJson('/api/v1/website/library/items/demo-001', $h)->assertJsonPath('data.item.focus_y', 80);
        $this->assertSame(80, $this->getJson('/api/v1/website/library/sets', $h)->json('data.items.0.items.0.focus_y'));
        foreach ($both() as $out) {
            $out = (string) preg_replace('#<style.*?</style>#s', '', $out);
            $this->assertMatchesRegularExpression('#demo-001-pc\.[a-f0-9]{16}\.webp"[^>]* style="--fy:80%"></picture>#', $out);
            $this->assertMatchesRegularExpression('#demo-004-pc\.[a-f0-9]{16}\.webp"[^>]* style="--fy:0%"></picture>#', $out);
            $this->assertSame(2, substr_count($out, '--fy:'), '居中的、客户自己的图都不带');
        }
        $css = (string) file_get_contents($this->live($site['slug']).'/_assets/site.css');
        $this->assertStringContainsString('.s-slide.lib .s-hero-bg{object-position:50% var(--fy,50%)}', $css);
        $this->assertGreaterThan(strpos($css, 'var(--fy,50%)'), strpos($css, '.s-slide.lib .s-hero-bg{object-position:50% 100%}'), '手机端贴底要排在后面才盖得住');
        // 单图、视频封面也一样
        foreach (['single' => ['slides' => [['title' => 'A', 'image' => 'lib:demo-001']]], 'video' => ['slides' => [['title' => 'A']], 'poster' => 'lib:demo-001']] as $v => $p) {
            $this->saveConfig($this->hero($config, $p, $v))->assertOk();
            $this->publish()->assertSuccessful();
            $this->assertStringContainsString('style="--fy:80%"></picture>', (string) file_get_contents($this->live($site['slug']).'/index.html'), $v);
        }
    }

    public function test_scrims_use_image_own_background_and_keep_contrast(): void
    {
        // 底色从图上取，不信清单 colors；手机版单独取
        $this->import($this->style('demo', function (array $m, string $dir): array {
            $im = imagecreatetruecolor(1080, 1200);
            imagefill($im, 0, 0, imagecolorallocate($im, 240, 200, 160));
            imagewebp($im, $dir.'/img/demo-004-m.webp', 90);
            $m['items'][3]['colors'] = ['#123456'];

            return $m;
        }));
        $bg = LibraryItem::query()->find('demo-004')->bg;
        $near = fn (string $hex, array $c): bool => max(array_map(fn ($i) => abs(hexdec(substr($hex, 1 + 2 * $i, 2)) - $c[$i]), [0, 1, 2])) <= 4;
        $this->assertTrue($near($bg['m'], [240, 200, 160]), $bg['m']);
        $this->assertTrue($near($bg['pc'], [220, 80, crc32('demo') % 200]), $bg['pc']);

        // 任何底色、字色、遮罩，垫上以后在最不利的像素上都够 4.5（副标题 90% 不透明也算进去）
        foreach (['#000000', '#ffffff', '#808080', '#f4e7d4', '#3b6de9', '#8a0f14', '#1f0306', '#fbe3b0', '#00ff00'] as $c) {
            foreach ([true, false] as $dark) {
                foreach ([0, 35, 80] as $ov) {
                    $s = \App\SiteLibrary\HeroTone::scrims(['pc' => $c, 'm' => $c], $dark, $ov);
                    $text = $dark ? [31, 41, 55] : [255, 255, 255];
                    $lift = fn (array $p): array => array_map(fn ($v) => $v * (1 - $ov / 100) + ($dark ? 255 : 0) * $ov / 100, $p);
                    foreach ([[0, 0, 0], [255, 255, 255]] as $px) {
                        foreach (['nav', 'text'] as $k) {
                            $this->assertSame(1, preg_match('/^rgba\((\d+),(\d+),(\d+),([01]\.\d\d)\)$/', $s[$k], $m), $s[$k]);
                            $on = fn (array $p): array => array_map(fn ($i) => $m[$i + 1] * $m[4] + $p[$i] * (1 - $m[4]), [0, 1, 2]);
                            $out = $k === 'nav' ? $lift($on($px)) : $on($lift($px));
                            $t = $dark || $k === 'nav' ? $text : array_map(fn ($i) => .9 * $text[$i] + .1 * $out[$i], [0, 1, 2]);
                            $this->assertGreaterThanOrEqual(4.5, \App\SiteLibrary\HeroTone::contrast($t, $out), "{$c} {$k} 深字=".(int) $dark." 遮罩{$ov}");
                        }
                    }
                }
            }
        }

        // 页面：只有平台素材那几张带；自己的图不带；没取过色的旧记录退回清单颜色
        [$site, $config] = $this->openSite();
        $this->saveConfig($this->hero($config, ['overlay' => 0, 'slides' => [['title' => 'A', 'image' => 'lib:demo-004'], ['title' => 'B', 'image' => 'https://cdn.example.com/a.png'], ['title' => 'C']]]))->assertOk();
        $this->publish()->assertSuccessful();
        $live = (string) file_get_contents($this->live($site['slug']).'/index.html');
        $this->assertSame([1, 1], [substr_count($live, '<picture style="--nb:rgba('), substr_count($live, '<div class="wrap" style="--sb:rgba(')]);
        $css = (string) file_get_contents($this->live($site['slug']).'/_assets/site.css');
        $this->assertStringContainsString('linear-gradient(var(--nb) 54px,transparent)', $css);
        \Illuminate\Support\Facades\DB::table('site_library_items')->update(['bg' => null]);
        app(LibraryCatalog::class)->forget();
        $this->publish()->assertSuccessful();
        $this->assertStringContainsString('<picture style="--nb:rgba(', (string) file_get_contents($this->live($site['slug']).'/index.html'));
        // 视频区块没有视频、只有平台素材封面时同样有
        $this->saveConfig($this->hero($config, ['slides' => [['title' => 'A']], 'poster' => 'lib:demo-001'], 'video'))->assertOk();
        $this->publish()->assertSuccessful();
        $live = (string) file_get_contents($this->live($site['slug']).'/index.html');
        $this->assertStringContainsString('<picture style="--nb:', $live);
        $this->assertStringContainsString('<div class="wrap" style="--sb:', $live);
    }

    public function test_desktop_text_scrim_only_when_the_image_needs_it(): void
    {
        // demo-004 是浅色图：文字区放一块黑（1920 宽、居中取景时文字框里）；demo-005 的黑块在右半边，不碍事
        $block = static function (string $file, int $x) : void {
            $im = imagecreatefromwebp($file);
            imagefilledrectangle($im, $x, 350, $x + 80, 450, imagecolorallocate($im, 0, 0, 0));
            imagewebp($im, $file, 90);
        };
        $light = static function (string $file): void {
            $im = imagecreatetruecolor(1920, 800);
            imagefill($im, 0, 0, imagecolorallocate($im, 240, 230, 210));
            imagewebp($im, $file, 90);
        };
        $this->import($this->style('demo', function (array $m, string $dir) use ($block, $light): array {
            foreach (['004' => 600, '005' => 1300] as $id => $x) {
                $light("{$dir}/img/demo-{$id}-pc.webp");
                $block("{$dir}/img/demo-{$id}-pc.webp", $x);
            }

            return $m;
        }));
        $tone = \App\SiteLibrary\HeroTone::class;
        [$a, $b] = [LibraryItem::query()->find('demo-004')->bg, LibraryItem::query()->find('demo-005')->bg];
        $s = $tone::scrims($a, true, 0)['desk'];
        $this->assertNotNull($s);
        $this->assertNull($tone::scrims($b, true, 0)['desk'], '本来就够的不垫');
        $this->assertNull($tone::scrims($a, true, 60)['desk'], '遮罩已经够浅就不再垫');
        // 浓度刚好够：垫上以后 4.5 以上，但不到 5.2
        preg_match('/^rgba\((\d+),(\d+),(\d+),([01]\.\d\d)\)$/', $s, $m);
        $out = array_map(fn ($i) => $m[$i + 1] * $m[4] + hexdec(substr($a['lo'], 1 + 2 * $i, 2)) * (1 - $m[4]), [0, 1, 2]);
        $c = $tone::contrast([31, 41, 55], $out);
        $this->assertTrue($c >= 4.5 && $c < 5.2, (string) $c);
        // 深色图配白字：亮块需要，暗图不需要
        $bg = ['pc' => '#102030', 'm' => '#102030', 't' => '#102030', 'lo' => '#000000', 'hi' => '#203040'];
        $this->assertNull($tone::scrims($bg, false, 0)['desk']);
        $this->assertNotNull($tone::scrims(['hi' => '#ffffff'] + $bg, false, 0)['desk']);
        $this->assertNull($tone::scrims(['pc' => '#102030', 'm' => '#102030'], false, 0)['desk'], '没有文字区数据的旧记录不垫');

        [$site, $config] = $this->openSite();
        $this->saveConfig($this->hero($config, ['overlay' => 0, 'slides' => [['title' => 'A', 'image' => 'lib:demo-004'], ['title' => 'B', 'image' => 'lib:demo-005'], ['title' => 'C', 'image' => 'https://cdn.example.com/a.png']]]))->assertOk();
        $this->publish()->assertSuccessful();
        $live = (string) file_get_contents($this->live($site['slug']).'/index.html');
        $this->assertSame([1, 2], [substr_count($live, ';--tb:rgba('), substr_count($live, '--sb:rgba(')]);
        $this->assertStringContainsString('.s-hero:not(.align-center) .s-slide.lib.has-img .s-hero-tx::before', (string) file_get_contents($this->live($site['slug']).'/_assets/site.css'));
    }

    public function test_small_spot_at_the_edge_of_the_text_box_on_wide_screens_is_found(): void
    {
        // 2560 宽时图放大三分之一，文字能到的最右下角落在图上 (940, 535)：四个像素的小黑点不能被旁边的浅色平均掉
        $spot = function (int $y): array {
            $im = imagecreatetruecolor(1920, 800);
            imagefill($im, 0, 0, imagecolorallocate($im, 240, 230, 210));
            if ($y) {
                imagefilledrectangle($im, 936, $y, 939, $y + 3, imagecolorallocate($im, 0, 0, 0));
            }
            $file = $this->src.'/spot-'.$y.'.webp';
            imagewebp($im, $file, 100);

            return \App\SiteLibrary\HeroTone::sample($file, $file, 50);
        };
        [$a, $b] = [$spot(530), $spot(0)];
        $tone = \App\SiteLibrary\HeroTone::class;
        $this->assertLessThan(0x40, hexdec(substr($a['lo'], 1, 2)), $a['lo']);
        $this->assertNotNull($tone::scrims($a, true, 0)['desk']);
        $this->assertNull($tone::scrims($b, true, 0)['desk'], '没有小黑点的不垫');
        $this->assertSame([$b['t'], $b['pc'], $b['m']], [$a['t'], $a['pc'], $a['m']], '底色不受小黑点影响');
    }

    public function test_centered_text_scrim_only_when_centered_and_needed(): void
    {
        // demo-004 黑块在画面正中，demo-005 在最左边（只碍着靠左的文字）
        $this->import($this->style('demo', function (array $m, string $dir): array {
            foreach (['004' => 1000, '005' => 200] as $id => $x) {
                $im = imagecreatetruecolor(1920, 800);
                imagefill($im, 0, 0, imagecolorallocate($im, 240, 230, 210));
                imagefilledrectangle($im, $x, 350, $x + 40, 450, imagecolorallocate($im, 0, 0, 0));
                imagewebp($im, "{$dir}/img/demo-{$id}-pc.webp", 90);
            }

            return $m;
        }));
        $tone = \App\SiteLibrary\HeroTone::class;
        [$a, $b] = [LibraryItem::query()->find('demo-004')->bg, LibraryItem::query()->find('demo-005')->bg];
        $this->assertSame([true, false], [$tone::scrims($a, true, 0, true)['desk'] !== null, $tone::scrims($a, true, 0)['desk'] !== null]);
        $this->assertSame([false, true], [$tone::scrims($b, true, 0, true)['desk'] !== null, $tone::scrims($b, true, 0)['desk'] !== null]);
        $this->assertNull($tone::scrims(array_diff_key($a, ['clo' => 1, 'chi' => 1]), true, 0, true)['desk'], '没有居中数据的旧记录不垫');

        [$site, $config] = $this->openSite();
        $slides = [['title' => 'A', 'image' => 'lib:demo-004'], ['title' => 'B', 'image' => 'lib:demo-005'], ['title' => 'C', 'image' => 'https://cdn.example.com/a.png']];
        foreach (['carousel', 'single', 'video'] as $variant) {
            foreach (['center' => [1, 1, 1], 'left' => [1, 0, 0]] as $align => $want) {
                $props = ['overlay' => 0, 'align' => $align, 'slides' => $variant === 'video' ? [['title' => 'A']] : $slides] + ($variant === 'video' ? ['poster' => 'lib:demo-004'] : []);
                $this->saveConfig($this->hero($config, $props, $variant))->assertOk();
                $this->publish()->assertSuccessful();
                $live = (string) file_get_contents($this->live($site['slug']).'/index.html');
                $this->assertSame($want[array_search($variant, ['carousel', 'single', 'video'], true)], substr_count($live, ';--tb:rgba('), "{$variant} {$align}");
            }
        }
        $this->assertStringContainsString('.s-hero.align-center .s-slide.lib.has-img .s-hero-tx::before', (string) file_get_contents($this->live($site['slug']).'/_assets/site.css'));
    }

    public function test_reimport_fills_center_tone_for_old_records(): void
    {
        $this->import($dir = $this->style());
        $want = LibraryItem::query()->orderBy('id')->pluck('bg', 'id')->all();
        foreach (LibraryItem::query()->get() as $i) {
            $i->update(['bg' => array_diff_key($i->bg, ['clo' => 1, 'chi' => 1])]);   // 上一版程序导入的记录
        }
        $this->import($dir);
        $this->assertStringContainsString('图片：新增 0，更新 6，没变 0，下架 0；套装：新增 0，更新 0，没变 2，下架 0；写图片文件 0 个', Artisan::output());
        $this->assertEquals($want, LibraryItem::query()->orderBy('id')->pluck('bg', 'id')->all());
        $this->import($dir);
        $this->assertStringContainsString('更新 0，没变 6', Artisan::output());
    }

    public function test_second_batch_of_a_style_leaves_the_first_alone(): void
    {
        $cut = fn (bool $first) => $this->style('demo', function (array $m, string $dir) use ($first): array {
            $m['sets'] = array_slice($m['sets'], $first ? 0 : 1, 1);
            $m['items'] = array_values(array_filter($m['items'], fn ($i) => in_array($i['id'], $m['sets'][0]['items'], true)));

            return $m;
        });
        $this->import($cut(true));
        $before = LibraryItem::query()->orderBy('id')->get()->toArray();
        $files = glob($this->publishRoot.'/_library/*.webp');
        $this->import($cut(false));
        $this->assertCount(6, LibraryItem::query()->where('status', LibraryItem::LISTED)->get());
        $this->assertSame($before, LibraryItem::query()->whereIn('id', array_column($before, 'id'))->orderBy('id')->get()->toArray());
        $this->assertSame([], array_diff($files, glob($this->publishRoot.'/_library/*.webp')));
    }

    public function test_api_filters_counts_and_permissions(): void
    {
        $this->import($this->style());
        $this->import($this->style('other'));
        $u = '/api/v1/website/library';
        // 与素材接口一致：没网关口令 / 普通员工 / 没开通官网 → 拒
        foreach (['/api/v1/website/assets', $u.'/items', $u.'/sets', $u.'/facets', $u.'/items/demo-001', $u.'/resolve?ids=demo-001'] as $p) {
            $this->getJson($p)->assertStatus(403);
            $this->getJson($p, $this->gatewayHeaders(101, 200))->assertStatus(403);
            $this->getJson($p, $this->gatewayHeaders())->assertStatus(404)->assertJsonPath('code', 'SITE_NOT_FOUND');
        }
        $this->openSite();
        $h = $this->gatewayHeaders();
        $f = $this->getJson($u.'/facets', $h)->assertOk()->json('data');
        $this->assertSame(['items' => 12, 'sets' => 4], $f['total']);
        $this->assertSame(['key' => 'demo', 'title' => '示例风格', 'items' => 6, 'sets' => 2], $f['styles'][0]);
        $this->assertSame(['通用', '安全', '软件'], array_column($f['industries'], 'key'));

        $this->assertSame(6, $this->getJson($u.'/items?style=demo', $h)->json('data.total'));
        $this->assertSame(2, $this->getJson($u.'/items?industry='.urlencode('安全'), $h)->json('data.total'));
        $this->assertSame(3, $this->getJson($u.'/items?style=demo&text=dark', $h)->json('data.total'));
        $this->assertSame(2, $this->getJson($u.'/items?style=demo&kind=banner', $h)->json('data.total'));
        $this->assertSame(12, $this->getJson($u.'/items?color=blue', $h)->json('data.total'));
        $this->assertSame(0, $this->getJson($u.'/items?color=red', $h)->json('data.total'));
        $this->assertSame(0, $this->getJson($u.'/items?q=%25', $h)->json('data.total'), '通配符当普通字符');
        $p = $this->getJson($u.'/items?per_page=5&page=3', $h)->json('data');
        $this->assertCount(2, $p['items']);
        $this->assertSame([3, 5, 12], [$p['page'], $p['per_page'], $p['total']]);
        $this->assertStringStartsWith('/site-library/other-005-pc.', $p['items'][0]['urls']['pc']);
        $this->assertArrayNotHasKey('source', $p['items'][0]);

        $s = $this->getJson($u.'/sets?industry='.urlencode('安全'), $h)->json('data');
        $this->assertSame(2, $s['total']);
        $this->assertSame(['lib:demo-001', 'lib:demo-002', 'lib:demo-003'], array_column($s['items'][0]['items'], 'ref'));
        $this->assertSame(6, $s['items'][0]['interval']);

        // 来源与许可能查到
        $d = $this->getJson($u.'/items/demo-002', $h)->assertOk()->json('data.item.source');
        $this->assertSame(['cc0', 'https://example.org/p', 'CC0'], [$d['type'], $d['page'], $d['license']]);
        $this->getJson($u.'/items/demo-999', $h)->assertStatus(404);
        $this->getJson($u.'/items/..%2f..%2fetc', $h)->assertStatus(404);
        $this->postJson($u.'/items', [], $h)->assertStatus(405);

        // 下架：列表没有、含它的套装也没有；resolve 和详情还能查
        Artisan::call('site:library:retire', ['--id' => ['demo-001']]);
        $this->assertSame(5, $this->getJson($u.'/items?style=demo', $h)->json('data.total'));
        $this->assertSame(['demo-s02'], array_column($this->getJson($u.'/sets?style=demo', $h)->json('data.items'), 'id'));
        $r = $this->getJson($u.'/resolve?ids=demo-001,demo-404,../x', $h)->json('data.items');
        $this->assertSame(['demo-001', true], [$r[0]['id'], $r[0]['retired']]);
        $this->assertCount(1, $r);
        $this->getJson($u.'/items/demo-001', $h)->assertOk();
        $this->assertSame(1, Artisan::call('site:library:retire'), '不带条件不许动');
    }

    public function test_hero_uses_library_in_preview_and_publish_and_survives_retire(): void
    {
        $this->import($this->style());
        [$site, $config] = $this->openSite();
        foreach (['steady-blue', 'tech-dark', 'clean-white'] as $theme) {
            $config['theme'] = $theme;
            $c = $this->hero($config, ['overlay' => 26, 'slides' => [
                ['title' => '第一张', 'image' => 'lib:demo-001', 'image_alt' => '说明1', 'button' => ['text' => '联系', 'link' => 'page:home']],
                ['title' => '第二张', 'image' => 'lib:demo-004'],
                ['title' => '第三张', 'image' => 'lib:demo-005', 'text_color' => 'light'],
            ]]);
            $this->saveConfig($c)->assertOk();
            $html = $this->get('/api/v1/website/preview/html', $this->gatewayHeaders())->assertOk()->getContent();
            $html = json_decode($html, true)['data']['html'] ?? $html;
            $this->publish()->assertSuccessful();
            $live = (string) file_get_contents($this->live($site['slug']).'/index.html');
            foreach ([$html, $live] as $out) {
                $this->assertMatchesRegularExpression('#<picture style="--nb:rgba\([0-9,.]+\)"><source media="\(max-width:768px\)" srcset="/site-library/demo-001-m\.[a-f0-9]{16}\.webp"><img class="s-hero-bg" src="/site-library/demo-001-pc\.[a-f0-9]{16}\.webp" alt="说明1" fetchpriority="high"#', $out);
                $this->assertMatchesRegularExpression('#demo-004-pc\.[a-f0-9]{16}\.webp" alt=""\s+loading="lazy"#', $out);
                $this->assertSame(1, preg_match_all('/<div class="s-slide[^"]* tx-dark"/', $out), '只有自动且浅色图的那张用深色字');
                $this->assertStringContainsString('第一张', $out);
            }
            $this->assertStringContainsString('.s-slide.tx-dark', $html);
            $this->assertStringContainsString('.s-slide.tx-dark', (string) file_get_contents($this->live($site['slug']).'/_assets/site.css'));
        }
        foreach (['single', 'video'] as $variant) {
            $this->saveConfig($this->hero($config, ['slides' => [['title' => 'A', 'image' => 'lib:demo-004']], 'poster' => 'lib:demo-005'], $variant))->assertOk();
            $this->publish()->assertSuccessful();
            $live = (string) file_get_contents($this->live($site['slug']).'/index.html');
            $this->assertStringContainsString($variant === 'single' ? 'demo-004-m.' : 'demo-005-m.', $live);
            $this->assertStringContainsString('tx-dark', $live);
        }
        // 下架后：旧站照样能保存、能重新发布，图片文件还在；在用的不许彻底删除
        Artisan::call('site:library:retire', ['--style' => ['demo']]);
        Artisan::call('site:library:purge', ['--style' => ['demo'], '--force' => true]);
        $this->saveConfig($this->hero($config, ['slides' => [['title' => 'B', 'image' => 'lib:demo-004']]]))->assertOk();
        $this->publish()->assertSuccessful();
        $live = (string) file_get_contents($this->live($site['slug']).'/index.html');
        preg_match_all('#/site-library/([a-z0-9.-]+)#', $live, $m);
        $this->assertCount(2, $m[1]);
        foreach ($m[1] as $f) {
            $this->assertFileExists($this->publishRoot.'/_library/'.$f);
        }
        $this->assertNull(LibraryItem::query()->find('demo-006'), '没人用的已清掉');
        $this->assertSame([], glob($this->publishRoot.'/_library/demo-006-*'));
        $this->assertNotNull(LibraryItem::query()->find('demo-001'), '历史版本里还在用的不删');
    }

    public function test_only_real_library_ids_are_accepted(): void
    {
        $this->import($this->style());
        [, $config] = $this->openSite();
        foreach (['lib:demo-404', 'lib:../../etc/passwd', 'lib:demo-001/../x', 'lib:https://evil.example/a.png', 'lib:', 'lib:DEMO-001', "lib:demo-001\n", 'lib://evil', '/site-library/demo-001-pc.webp', 'lib:demo-001?x=1'] as $ref) {
            $r = $this->saveConfig($this->hero($config, ['slides' => [['title' => 'A', 'image' => $ref]]]));
            if (trim($ref) === 'lib:demo-001') {
                $r->assertOk();   // 首尾空白被去掉后就是合法引用

                continue;
            }
            $r->assertStatus(422);
        }
        // 只有 image 类参数认；链接、视频、自定义样式都不认
        $this->saveConfig($this->hero($config, ['slides' => [['title' => 'A', 'button' => ['text' => 'x', 'link' => 'lib:demo-001']]]]))->assertStatus(422);
        $this->saveConfig($this->hero($config, ['slides' => [['title' => 'A']], 'video' => 'lib:demo-001'], 'video'))->assertStatus(422);
        $this->assertNotNull(\App\Site\Config\ConfigValidator::cssProblem('.a{background:url(lib:demo-001)}'));
        $this->assertFalse(Formats::image('lib:demo-001'));
        $this->assertFalse(Formats::check('media', 'lib:demo-001'));
    }

    public function test_partner_kits_still_cannot_use_library(): void
    {
        $this->import($this->style());
        $schema = ['type' => 'object', 'additionalProperties' => false, 'properties' => ['pic' => ['type' => 'string', 'title' => '图', 'format' => 'image', 'maxLength' => 500]]];
        $errors = [];
        (new SchemaValidator)->validate($schema, ['pic' => 'lib:demo-001'], 'props', $errors);
        $this->assertSame('bad_image', $errors[0]['code']);
        $files = $this->mini('<div class="x">{{title}}</div>', '.x{background:url(lib:demo-001)}');
        $this->assertNotSame([], $this->codes($files), '主题包样式里写 lib: 仍被拒');
    }

    public function test_sites_without_library_render_exactly_as_before(): void
    {
        [, $config] = $this->openSite();
        $c = $this->hero($config, ['slides' => [['title' => 'A', 'image' => 'https://cdn.example.com/a.png', 'image_alt' => 'x'], ['title' => 'B']]]);
        $this->assertFalse(LibraryCatalog::used($c));
        $this->saveConfig($c)->assertOk();
        $html = $this->get('/api/v1/website/preview/html', $this->gatewayHeaders())->getContent();
        $html = json_decode($html, true)['data']['html'] ?? $html;
        $this->assertStringContainsString('<div class="s-slide on has-img" data-slide', $html);
        $this->assertStringContainsString('<img class="s-hero-bg" src="https://cdn.example.com/a.png" alt="x" fetchpriority="high" decoding="async"><div class="wrap">', $html);
        $this->assertStringNotContainsString('tx-dark', $html);
        $this->assertStringNotContainsString('<picture>', $html);
    }

    public function test_autofill_is_off_by_default_and_never_touches_text_or_existing_images(): void
    {
        $this->import($this->style());
        $page = fn (array $slides, string $v = 'carousel') => ['theme' => 'tech-dark', 'pages' => [['key' => 'home', 'sections' => [['type' => 'hero', 'variant' => $v, 'props' => ['slides' => $slides]]]]]];
        $text = [['title' => '甲', 'subtitle' => '乙'], ['title' => '丙'], ['title' => '丁'], ['title' => '戊']];
        $in = ['company' => '海川', 'industry' => 'safety', 'industry_text' => '安全评价', 'round' => 1];
        $f = app(HeroAutofill::class);
        $this->assertSame([[$page($text)], 0], $f->fill([$page($text)], $in), '默认关');
        config(['site_library.autofill' => true]);
        [$out, $n] = $f->fill([$page($text), $page([['title' => 'x', 'image' => 'asset:3'], ['title' => 'y']]), $page($text, 'video')], $in);
        $this->assertSame(1, $n);
        $p = $out[0]['pages'][0]['sections'][0]['props'];
        $this->assertSame(['甲', '丙', '丁', '戊'], array_column($p['slides'], 'title'));
        $this->assertSame('乙', $p['slides'][0]['subtitle']);
        $this->assertSame(['lib:demo-001', 'lib:demo-002', 'lib:demo-003', 'lib:demo-001'], array_column($p['slides'], 'image'), '按行业选「安全」那套');
        $this->assertSame([23, 6], [$p['overlay'], $p['interval']]);
        $this->assertSame('asset:3', $out[1]['pages'][0]['sections'][0]['props']['slides'][0]['image']);
        // 没有对应行业 → 通用；库空 → 不动
        [$out] = $f->fill([$page($text)], ['company' => 'a', 'industry' => 'general', 'industry_text' => '贸易', 'round' => 1]);
        $this->assertSame('lib:demo-004', $out[0]['pages'][0]['sections'][0]['props']['slides'][0]['image']);
        Artisan::call('site:library:retire', ['--style' => ['demo']]);
        $this->assertSame(0, $f->fill([$page($text)], $in)[1]);
    }

    public function test_ai_draft_with_autofill_can_be_opened_as_site(): void
    {
        $this->import($this->style());
        $this->siteAiSetUp();
        config(['site_library.autofill' => true]);
        $this->fakeAi([$this->validModelOutput()]);
        $input = $this->wizardInput();
        unset($input['assets']);
        $d = $this->postJson('/api/v1/website/ai/drafts', $input, $this->aiHeaders())->assertOk()->json('data');
        $this->assertSame(['done', 'ai'], [$d['status'], $d['source']]);
        $this->assertStringContainsString('"lib:demo-', json_encode($d['plans'][0]['config']));
        $this->assertStringContainsString('平台素材', implode('', $d['warnings']));
        $this->assertStringNotContainsString('text_color', app(\App\SiteAi\Catalog\SectionCatalog::class)->describe());
        $this->postJson('/api/v1/website/site', ['name' => 'x', 'config' => $d['plans'][0]['config']], $this->aiHeaders())->assertStatus(201);
    }

    public function test_ai_rewrite_keeps_library_image_but_cannot_introduce_one(): void
    {
        $this->siteAiSetUp();
        $ai = ['__tool' => 'submit_section_props', 'props' => ['slides' => [['title' => '新标题', 'image' => 'lib:demo-009'], ['title' => '新二', 'image' => 'lib:demo-002']]]];
        $this->fakeAi([$ai]);
        $p = $this->postJson('/api/v1/website/ai/rewrite', ['type' => 'hero', 'props' => ['slides' => [['title' => '旧标题', 'image' => 'lib:demo-001'], ['title' => '旧二']]], 'mode' => 'professional', 'context' => ['company' => '海川']], $this->aiHeaders());
        $this->assertSame(200, $p->status(), $p->getContent());
        $p = $p->json('data.props');
        $this->assertSame(['title' => '新标题', 'image' => 'lib:demo-001'], $p['slides'][0]);
        $this->assertSame(['title' => '新二'], $p['slides'][1]);
    }
}
