<?php

namespace App\SiteTemplate;

use App\Site\Catalog\ThemeRegistry;
use App\Site\Publish\PublishFs;
use App\Site\Support\SiteException;

/** 模板墙的数据：平台自己的模板 + 旧的三套（标「经典」，排在后面）。合作伙伴的主题在市场里，不在这里 */
class TemplateCatalog
{
    /** 旧主题没有示例内容，借一套模板的内容来截图、看示例 */
    public const CLASSIC_DEMO = ['steady-blue' => 'steel-ridge', 'clean-white' => 'field-journal', 'tech-dark' => 'night-watch'];

    /** 做好了、还等着换真实照片的：先不在选择页露出，AI 也不挑；示例页照样能看。换好照片就从这里去掉 */
    public const WAITING = ['big-pulse', 'clear-sample', 'floor-plan', 'lookbook', 'pit-stop', 'soft-paw'];

    private const CLASSIC_SCENE = ['steady-blue' => '技术服务', 'clean-white' => '通用', 'tech-dark' => '科技'];

    public function __construct(private readonly ThemeRegistry $themes, private readonly PublishFs $fs) {}

    /** @return array<string, array<string, mixed>> */
    public function all(): array
    {
        $out = array_filter($this->themes->all(), fn (array $t): bool => $t['status'] !== 'offline' && $t['owner'] === 'platform'
            && (($t['template'] ?? false) || isset(self::CLASSIC_DEMO[$t['key']])));
        uasort($out, fn (array $a, array $b): int => [! ($a['template'] ?? false), $a['key']] <=> [! ($b['template'] ?? false), $b['key']]);

        return $out;
    }

    /** @return array<string, mixed> */
    public function find(string $key): array
    {
        return $this->all()[$key] ?? throw new SiteException(404, 'SITE_TEMPLATE_NOT_FOUND', '没有这套模板，或者已经下架');
    }

    /** 客户现在能选的 @return array<string, array<string, mixed>> */
    public function open(): array
    {
        return array_diff_key($this->all(), array_flip(self::WAITING));
    }

    /** 客户要用这一套（换模板、用它开通、拿它预览我的内容） @return array<string, mixed> */
    public function pick(string $key): array
    {
        return $this->open()[$key] ?? throw new SiteException(404, 'SITE_TEMPLATE_NOT_FOUND', '没有这套模板，或者还没开放');
    }

    public function demoOf(string $key): string
    {
        return self::CLASSIC_DEMO[$key] ?? $key;
    }

    /** @return list<array<string, mixed>> */
    public function items(): array
    {
        return array_values(array_map(function (array $t): array {
            $classic = ! ($t['template'] ?? false);

            return [
                'key' => $t['key'],
                'name' => $t['name'],
                'description' => $t['description'],
                'group' => $classic ? '经典' : ($t['group'] ?? ''),
                'scene' => $classic ? self::CLASSIC_SCENE[$t['key']] : $t['scene'],
                'keywords' => $t['industry'],
                'styles' => $classic ? [] : $t['styles'],
                'effects' => $classic ? [] : $t['effects'],
                'classic' => $classic,
                'dark' => $t['dark'],
                'colors' => array_slice(array_values(array_filter((array) ($t['preview']['swatches'] ?? []), 'is_string')), 0, 4),
                'cover' => $this->cover($t),
                'demo_url' => rtrim((string) config('site.preview_prefix', '/site-preview'), '/').'/tpl/'.$t['key'].'/',
            ];
        }, $this->open()));
    }

    // ------------------------------------------------------------------ 封面截图

    /** 对外文件名带内容哈希，可以长期缓存；没发布过的回 null */
    public static function coverName(string $key, string $size, string $file): string
    {
        return 'tpl-'.$key.'-'.$size.'.'.substr((string) hash_file('sha256', $file), 0, 16).'.webp';
    }

    /** @param  array<string, mixed>  $t  @return array{pc: ?string, phone: ?string} */
    private function cover(array $t): array
    {
        $out = [];
        foreach (['pc' => 'pc', 'phone' => 'm'] as $k => $size) {
            $file = $t['dir'].'/cover/'.$size.'.webp';
            $name = is_file($file) ? self::coverName($t['key'], $size, $file) : null;
            $out[$k] = $name !== null && is_file($this->fs->root().'/'.config('site_library.dir').'/'.$name) ? config('site_library.url_prefix').'/'.$name : null;
        }

        return $out;
    }

    /** 影响首页样子的文件的指纹：模板目录、它用的公共样式、共用小件、示例内容。改了就要重拍封面 */
    public function fingerprint(string $key): string
    {
        $t = $this->themes->get($key) ?? throw new SiteException(404, 'SITE_TEMPLATE_NOT_FOUND', '没有这套模板');
        $files = $t['css'];
        $roots = [$t['dir']];
        if ($t['template'] ?? false) {
            $roots[] = dirname($t['dir']).'/_kit';
        }
        foreach ($roots as $root) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $f) {
                if (! str_contains($f->getPathname(), '/cover/') && preg_match('/\.(php|css|json|svg|webp|png|jpg)$/', $f->getFilename()) === 1) {
                    $files[] = $f->getPathname();
                }
            }
        }
        $demo = $this->themes->get($this->demoOf($key))['demo'] ?? null;
        if (is_string($demo)) {
            $files[] = $demo;
        }
        $base = dirname($t['dir']).'/';
        $rows = [];
        foreach (array_unique(array_map(fn ($f) => (string) realpath($f), $files)) as $f) {
            $rows[] = str_replace((string) realpath($base), '', $f).' '.hash_file('sha256', $f);
        }
        sort($rows);

        return substr(hash('sha256', implode("\n", $rows)), 0, 24);
    }

    /** @return list<string> 封面缺了或过期的问题 */
    public function coverProblems(): array
    {
        $out = [];
        foreach ($this->all() as $key => $t) {
            $meta = json_decode((string) @file_get_contents($t['dir'].'/cover/cover.json'), true);
            foreach (['pc' => 900 * 1024, 'm' => 120 * 1024] as $size => $max) {
                $file = $t['dir'].'/cover/'.$size.'.webp';
                if (! is_file($file)) {
                    $out[] = "{$key}：没有封面 {$size}.webp";
                } elseif (filesize($file) > $max) {
                    $out[] = "{$key}：封面 {$size}.webp 太大（".(int) (filesize($file) / 1024).'KB）';
                } elseif (($meta[$size] ?? '') !== hash_file('sha256', $file)) {
                    $out[] = "{$key}：封面 {$size}.webp 和 cover.json 记的不是同一张";
                }
            }
            if (($meta['fingerprint'] ?? '') !== $this->fingerprint($key)) {
                $out[] = "{$key}：模板改过了，封面还是旧的，要重拍";
            }
        }

        return $out;
    }
}
