<?php

namespace App\SitePartnerKit\Package;

use App\Site\Config\SchemaValidator;
use App\SitePartnerKit\Css\CssFilter;
use App\SitePartnerKit\Template\TemplateCompiler;
use Throwable;

/**
 * 校验 + 编译一个包（J2 / J3 自动检查的全部静态规则）。产物 KitBuild 给三处用：校验接口回包、预览、安装进渲染器目录。
 *
 * 不信任何来自包的东西：manifest 规范化、schema 形状、fixture 过 S1 SchemaValidator、模板编译成 AST、CSS 解析后重写、图片按文件头认。
 */
final class KitBuilder
{
    /**
     * @param  array<string, string>  $files  path => bytes（PackageReader 出来的）
     * @param  int  $partnerId  决定最终键名（pk<id>_…）；校验时可为 0
     * @param  int  $seq  版本序号；校验 / 预览时 0
     * @param  string  $target  install = CSS 里的图片指向 _assets/static/…；preview = data URI
     */
    public static function build(array $files, KitIssues $issues, int $partnerId = 0, int $seq = 0, string $target = 'install'): KitBuild
    {
        $b = new KitBuild;
        $b->files = $files;
        $b->sha256 = PackageReader::contentHash($files);
        $b->bytes = array_sum(array_map('strlen', $files));
        $b->partnerId = $partnerId;
        $b->seq = $seq;

        // 编码：所有文本文件必须是 UTF-8、无控制字符
        foreach ($files as $path => $data) {
            if (PackageReader::isBinary($path)) {
                continue;
            }
            if (! mb_check_encoding($data, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $data) === 1) {
                $issues->error('KIT_ENCODING', '不是 UTF-8 文本或含控制字符', $path);
            }
        }
        // 图片
        foreach ($files as $path => $data) {
            if (PackageReader::isBinary($path)) {
                $why = ImageSniffer::check($path, $data);
                if ($why !== null) {
                    $issues->error('KIT_IMAGE_INVALID', $why, $path);
                } elseif (str_starts_with($path, 'images/')) {
                    $b->images[$path] = true;
                }
            }
        }
        // manifest
        if (! isset($files['manifest.json'])) {
            $issues->error('KIT_FILE_MISSING', '缺少 manifest.json');

            return $b;
        }
        $m = self::json($files['manifest.json'], 'manifest.json', $issues);
        if ($m === null) {
            return $b;
        }
        $manifest = ManifestValidator::validate($m, $issues);
        if ($manifest === null) {
            return $b;
        }
        $b->manifest = $manifest;
        $b->kind = $manifest['kind'];
        $b->key = $manifest['key'];
        foreach (['screenshots/desktop', 'screenshots/mobile'] as $shot) {
            $has = array_filter(array_keys($files), static fn (string $p): bool => str_starts_with($p, $shot.'.'));
            if (count($has) !== 1) {
                $issues->error('KIT_FILE_MISSING', count($has) === 0 ? '缺少截图 '.$shot.'.png（或 .jpg / .webp）' : $shot.' 只能有一张', $shot);
            } else {
                $b->screenshots[basename($shot)] = (string) array_values($has)[0];
            }
        }
        $resolve = function (string $ref) use ($b, $target): string {
            if (str_starts_with($ref, 'images/')) {
                if ($target === 'preview') {
                    return ImageSniffer::dataUri($b->files[$ref] ?? '');
                }

                return 'static/'.($b->kind === 'theme' ? 'themes/'.$b->installedKey() : 'sections/'.$b->installedKey()).'/'.$ref;
            }

            return 'static/'.substr($ref, 7);   // static:… → _assets/static/…（相对 _assets/site.css）
        };

        if ($b->kind === 'section') {
            self::section($b, $issues, $resolve);
        } else {
            self::theme($b, $issues, $resolve);
        }

        return $b;
    }

    private static function section(KitBuild $b, KitIssues $issues, callable $resolve): void
    {
        $files = $b->files;
        $type = $b->installedKey();
        // 多余的模板 / 缺的模板
        $declared = array_map(static fn (array $v): string => 'templates/'.$v['key'].'.mustache', $b->manifest['variants']);
        foreach (array_keys($files) as $p) {
            if (str_starts_with($p, 'templates/') && ! in_array($p, $declared, true)) {
                $issues->error('KIT_FILE_UNEXPECTED', '模板 '.$p.' 不在 manifest.variants 里', $p);
            }
        }
        foreach ($declared as $p) {
            if (! isset($files[$p])) {
                $issues->error('KIT_FILE_MISSING', '缺少变体模板 '.$p, $p);
            }
        }
        // schema
        if (! isset($files['schema.json'])) {
            $issues->error('KIT_FILE_MISSING', '区块必须有 schema.json');
        } else {
            $schema = self::json($files['schema.json'], 'schema.json', $issues);
            if ($schema !== null && (new SchemaLint($issues))->check($schema)) {
                unset($schema['$schema']);
                $b->schema = $schema;
            }
        }
        // fixture
        if (! isset($files['fixture.json'])) {
            $issues->error('KIT_FILE_MISSING', '区块必须有 fixture.json（示例参数）');
        } else {
            $fx = self::json($files['fixture.json'], 'fixture.json', $issues);
            if ($fx !== null) {
                $b->fixture = self::fixture($fx, $b, $issues);
            }
        }
        // 模板
        foreach ($b->manifest['variants'] as $v) {
            $p = 'templates/'.$v['key'].'.mustache';
            if (! isset($files[$p])) {
                continue;
            }
            $compiled = (new TemplateCompiler($issues, $p, $b->images))->compile($files[$p]);
            if ($compiled !== null) {
                $b->templates[$v['key']] = $compiled;
                foreach ($compiled['behaviors'] as $bh) {
                    $b->behaviors[$bh] = true;
                }
            }
        }
        foreach (array_keys($b->behaviors) as $bh) {
            if (! in_array($bh, $b->manifest['behaviors'], true)) {
                $issues->error('TPL_BEHAVIOR_INVALID', '模板用了行为 '.$bh.'，manifest.behaviors 里要声明', 'manifest.json');
            }
        }
        foreach ($b->manifest['behaviors'] as $bh) {
            if (! isset($b->behaviors[$bh])) {
                $issues->warn('KIT_BEHAVIOR_UNUSED', '声明了行为 '.$bh.' 但模板没用', 'manifest.json');
            }
        }
        // CSS
        if (isset($files['style.css'])) {
            $b->css = (new CssFilter([
                'mode' => 'section',
                'scope' => '.sec-'.$type,
                'prefix' => $type.'-',
                'images' => $b->images,
                'resolve' => $resolve,
            ], $issues, 'style.css'))->filter($files['style.css']);
        } else {
            $b->css = '';
        }
        self::unusedImages($b, $issues);
    }

    private static function theme(KitBuild $b, KitIssues $issues, callable $resolve): void
    {
        if (isset($b->files['schema.json'])) {
            $issues->error('KIT_FILE_UNEXPECTED', '主题包不要 schema.json', 'schema.json');
        }
        foreach (array_keys($b->files) as $p) {
            if (str_starts_with($p, 'templates/')) {
                $issues->error('KIT_FILE_UNEXPECTED', '主题包不能带模板（骨架取自 base 指定的官方主题）', $p);
            }
        }
        if (! isset($b->files['style.css'])) {
            $issues->error('KIT_FILE_MISSING', '主题必须有 style.css');

            return;
        }
        $b->css = (new CssFilter([
            'mode' => 'theme',
            'images' => $b->images,
            'resolve' => $resolve,
        ], $issues, 'style.css'))->filter($b->files['style.css']);
        // 主题的 defaults 指向官方区块变体：能查到 S1 目录就核一下（查不到只警告）
        try {
            $reg = app(\App\Site\Catalog\SectionRegistry::class);
            foreach ($b->manifest['defaults'] as $type => $variant) {
                $def = $reg->get($type);
                if ($def === null || ! in_array($variant, $def['variants'], true)) {
                    $issues->warn('KIT_DEFAULT_UNKNOWN', 'defaults.'.$type.' = '.$variant.'：官方区块里没有这个变体', 'manifest.json');
                }
            }
        } catch (Throwable) {
            // S1 目录不可用时跳过
        }
        self::unusedImages($b, $issues);
    }

    /** fixture：pkg:images/… 改写成 static:sections/<type>/images/…，props 过 S1 SchemaValidator */
    private static function fixture(mixed $fx, KitBuild $b, KitIssues $issues): ?array
    {
        if (! is_array($fx) || ! isset($fx['props']) || ! is_array($fx['props']) || array_diff(array_keys($fx), ['props', 'items']) !== []) {
            $issues->error('KIT_FIXTURE_INVALID', 'fixture.json 写成 {"props": {…}, "items": […]}', 'fixture.json');

            return null;
        }
        $type = $b->installedKey();
        $missing = [];
        $rewrite = function (mixed $v) use (&$rewrite, $type, $b, &$missing): mixed {
            if (is_array($v)) {
                return array_map($rewrite, $v);
            }
            if (is_string($v) && str_starts_with($v, 'pkg:')) {
                $path = substr($v, 4);
                if (! isset($b->images[$path])) {
                    $missing[] = $path;

                    return '';
                }

                return 'static:sections/'.$type.'/'.$path;
            }

            return $v;
        };
        $props = $rewrite($fx['props']);
        $items = $rewrite($fx['items'] ?? []);
        foreach ($missing as $p) {
            $issues->error('KIT_FIXTURE_INVALID', 'fixture 引用的包内图片不存在：'.mb_substr($p, 0, 80), 'fixture.json');
        }
        if (! is_array($items) || ! array_is_list($items) || count($items) > 12) {
            $issues->error('KIT_FIXTURE_INVALID', 'items 是数组，最多 12 条', 'fixture.json', null, 'items');
            $items = [];
        }
        if ($items !== [] && ! ($b->manifest['collection'] ?? false)) {
            $issues->warn('KIT_FIXTURE_ITEMS_UNUSED', '不是 collection 区块，items 不会被用到', 'fixture.json');
        }
        foreach ($items as $i => $it) {
            if (! is_array($it) || array_diff(array_keys($it), array_merge(['id'], array_keys($b->manifest['slots'] ?? []))) !== []) {
                $issues->error('KIT_FIXTURE_INVALID', 'items['.$i.'] 只能有 slots 里声明的字段（和 id）', 'fixture.json', null, 'items['.$i.']');
            }
        }
        if ($b->schema !== null && class_exists(SchemaValidator::class)) {
            $errors = [];
            try {
                $clean = (new SchemaValidator)->validate($b->schema, $props, 'props', $errors);
                foreach (array_slice($errors, 0, 30) as $e) {
                    $issues->error('KIT_FIXTURE_INVALID', (string) ($e['message'] ?? '示例参数不符合 schema'), 'fixture.json', null, (string) ($e['path'] ?? 'props'));
                }
                if ($errors === [] && is_array($clean)) {
                    $props = $clean;
                }
            } catch (Throwable $e) {
                $issues->error('KIT_FIXTURE_INVALID', '示例参数校验失败：'.mb_substr($e->getMessage(), 0, 120), 'fixture.json');
            }
        }

        return ['props' => $props, 'items' => array_values(array_filter($items, 'is_array'))];
    }

    private static function unusedImages(KitBuild $b, KitIssues $issues): void
    {
        $used = [];
        foreach ($b->templates as $t) {
            foreach ($t['pkg'] as $p) {
                $used[$p] = true;
            }
        }
        $hay = ($b->files['style.css'] ?? '').($b->files['fixture.json'] ?? '');
        foreach (array_keys($b->images) as $p) {
            if (! isset($used[$p]) && ! str_contains($hay, $p)) {
                $issues->warn('KIT_IMAGE_UNUSED', '图片没有被用到：'.$p, $p);
            }
        }
    }

    private static function json(string $raw, string $file, KitIssues $issues): mixed
    {
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        try {
            return json_decode($raw, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            $issues->error('KIT_JSON_INVALID', $file.' 不是合法 JSON：'.mb_substr($e->getMessage(), 0, 80), $file);

            return null;
        }
    }
}
