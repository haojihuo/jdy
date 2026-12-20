<?php

namespace App\SitePartnerKit\Render;

use App\Site\Catalog\ThemeRegistry;
use App\SitePartnerKit\Package\KitBuild;
use RuntimeException;

/**
 * 把校验通过的包「装」成 S1 渲染器认识的目录（S1-接口 §3）：
 *
 *   区块 <sections根>/<type>/  schema.json（包 schema + x-variants/x-collection/x-slots/x-meta）、fixture.json、style.css（已过滤 + 加作用域）、
 *                              script.js（用到行为时 = 平台 kit.js）、variants/<v>.blade.php（固定桥接一行）、kit.compiled.json（模板 AST）、static/images/*
 *   主题 <themes根>/<key>/     theme.json、base-N.css（复制 base 官方主题的 css）、layout.blade.php（复制官方骨架）、tokens.css（由 manifest.tokens 生成）、
 *                              style.css（已过滤）、static/images/*
 *
 * 先写临时目录再 rename，装到一半不会被渲染器看到。
 */
final class KitInstaller
{
    /**
     * @param  array<string, mixed>  $meta  H10：owner / price_mode / status / package_id / version_id
     */
    public static function install(KitBuild $b, string $sectionsRoot, string $themesRoot, array $meta = []): string
    {
        if ($b->manifest === null || $b->css === null) {
            throw new RuntimeException('kit build not valid');
        }
        $key = $b->installedKey();
        $root = $b->kind === 'theme' ? $themesRoot : $sectionsRoot;
        KitPaths::ensure($root);
        $tmp = $root.'/.tmp-'.bin2hex(random_bytes(6));
        KitPaths::ensure($tmp);
        try {
            $b->kind === 'theme' ? self::theme($b, $tmp, $meta) : self::section($b, $tmp, $meta);
            $final = $root.'/'.$key;
            if (is_dir($final)) {
                $old = $root.'/.old-'.bin2hex(random_bytes(6));
                rename($final, $old);
                rename($tmp, $final);
                KitPaths::remove($old);
            } else {
                rename($tmp, $final);
            }
            KitBladeBridge::forget();

            return $final;
        } catch (\Throwable $e) {
            KitPaths::remove($tmp);
            throw $e;
        }
    }

    public static function uninstall(string $kind, string $key, ?string $sectionsRoot = null, ?string $themesRoot = null): void
    {
        $pattern = $kind === 'theme' ? '/^pk\d{1,10}-[a-z][a-z0-9-]{1,19}-\d{1,6}$/' : '/^pk\d{1,10}_[a-z][a-z0-9_]{1,19}_\d{1,6}$/';
        if (preg_match($pattern, $key) !== 1) {
            return;
        }
        $root = $kind === 'theme' ? ($themesRoot ?? KitPaths::themes()) : ($sectionsRoot ?? KitPaths::sections());
        if (is_dir($root.'/'.$key)) {
            $old = $root.'/.old-'.bin2hex(random_bytes(6));
            rename($root.'/'.$key, $old);
            KitPaths::remove($old);
        }
        KitBladeBridge::forget();
    }

    private static function section(KitBuild $b, string $dir, array $meta): void
    {
        $type = $b->installedKey();
        $m = $b->manifest;
        $schema = (array) $b->schema;
        $schema['x-variants'] = array_map(static fn (array $v): string => $v['key'], $m['variants']);
        $schema['x-variant-names'] = array_map(static fn (array $v): string => $v['name'], $m['variants']);
        $schema['title'] = $m['name'];
        $schema['description'] = $m['description'];
        if ($m['collection']) {
            $schema['x-collection'] = true;
            $schema['x-slots'] = $m['slots'];
        }
        $schema['x-meta'] = [
            'category' => $m['category'],
            'owner' => 'partner:'.$b->partnerId,
            'price_mode' => in_array($meta['price_mode'] ?? null, ['free', 'paid'], true) ? $meta['price_mode'] : 'paid',
            'status' => in_array($meta['status'] ?? null, ['draft', 'review', 'listed', 'offline'], true) ? $meta['status'] : 'listed',
            'version' => $m['version'],
            'kit' => ['package_id' => (int) ($meta['package_id'] ?? 0), 'version_id' => (int) ($meta['version_id'] ?? 0), 'key' => $m['key'], 'seq' => $b->seq],
        ];
        self::put($dir.'/schema.json', json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        self::put($dir.'/fixture.json', json_encode($b->fixture ?? ['props' => [], 'items' => []], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        self::put($dir.'/style.css', "/* {$type} · 服务商区块（已过滤、已加作用域） */\n".$b->css."\n");
        if ($b->behaviors !== []) {
            self::put($dir.'/script.js', (string) file_get_contents(dirname(__DIR__).'/Assets/kit.js'));
        }
        KitPaths::ensure($dir.'/variants');
        $variants = [];
        foreach ($m['variants'] as $v) {
            self::put($dir.'/variants/'.$v['key'].'.blade.php', KitBladeBridge::stub($type, $v['key']));
            $variants[$v['key']] = $b->templates[$v['key']]['ast'] ?? [];
        }
        self::put($dir.'/kit.compiled.json', json_encode([
            'type' => $type,
            'v' => 1,
            'version' => $m['version'],
            'partner_id' => $b->partnerId,
            'sha256' => $b->sha256,
            'variants' => $variants,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        self::images($b, $dir);
    }

    private static function theme(KitBuild $b, string $dir, array $meta): void
    {
        $key = $b->installedKey();
        $m = $b->manifest;
        $official = (new ThemeRegistry([resource_path('themes')]))->get((string) $m['base']);
        if ($official === null) {
            throw new RuntimeException('base theme missing: '.$m['base']);
        }
        $css = [];
        foreach ($official['css'] as $i => $file) {
            self::put($dir.'/base-'.$i.'.css', (string) file_get_contents($file));
            $css[] = 'base-'.$i.'.css';
        }
        $tokens = '';
        foreach ($m['tokens'] as $k => $v) {
            $tokens .= $k.':'.$v.';';
        }
        self::put($dir.'/tokens.css', $tokens === '' ? '' : ':root{'.$tokens."}\n");
        self::put($dir.'/style.css', "/* {$key} · 服务商主题（已过滤） */\n".$b->css."\n");
        $css[] = 'tokens.css';
        $css[] = 'style.css';
        if (is_string($official['layout'] ?? null) && is_file($official['layout'])) {
            self::put($dir.'/layout.blade.php', (string) file_get_contents($official['layout']));
        }
        $tokensAll = array_merge((array) ($official['tokens'] ?? []), $m['tokens']);
        self::put($dir.'/theme.json', json_encode([
            'key' => $key,
            'name' => $m['name'],
            'description' => $m['description'],
            'version' => $m['version'],
            'industry' => $m['industry'],
            'is_default' => false,
            'dark' => $m['dark'],
            'owner' => 'partner:'.$b->partnerId,
            'price_mode' => in_array($meta['price_mode'] ?? null, ['free', 'paid'], true) ? $meta['price_mode'] : 'paid',
            'status' => in_array($meta['status'] ?? null, ['draft', 'review', 'listed', 'offline'], true) ? $meta['status'] : 'listed',
            'css' => $css,
            'layout' => 'layout.blade.php',
            'tokens' => $tokensAll,
            'customizable' => $m['customizable'] !== [] ? $m['customizable'] : ($official['customizable'] ?? []),
            'defaults' => array_merge((array) ($official['defaults'] ?? []), $m['defaults']),
            'preview' => ['swatches' => array_values(array_filter([$tokensAll['--p'] ?? null, $tokensAll['--a'] ?? null, $tokensAll['--bg'] ?? null, $tokensAll['--bg2'] ?? null], 'is_string'))],
            'kit' => ['package_id' => (int) ($meta['package_id'] ?? 0), 'version_id' => (int) ($meta['version_id'] ?? 0), 'key' => $m['key'], 'seq' => $b->seq, 'base' => $m['base']],
        ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        self::images($b, $dir);
    }

    private static function images(KitBuild $b, string $dir): void
    {
        foreach (array_keys($b->images) as $p) {
            KitPaths::ensure($dir.'/static/images');
            self::put($dir.'/static/'.$p, $b->files[$p]);
        }
    }

    private static function put(string $file, string|false $data): void
    {
        if ($data === false || file_put_contents($file, $data) === false) {
            throw new RuntimeException('write failed: '.basename($file));
        }
    }
}
