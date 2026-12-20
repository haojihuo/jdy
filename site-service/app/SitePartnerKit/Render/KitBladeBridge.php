<?php

namespace App\SitePartnerKit\Render;

use RuntimeException;

/**
 * S1 渲染器 → 服务商区块的桥。安装时给每个变体写一个**平台生成的固定** Blade 文件（variants/<v>.blade.php），内容只有一行：
 *
 *   {!! \App\SitePartnerKit\Render\KitBladeBridge::render('<type>', '<variant>', get_defined_vars()) !!}
 *
 * 服务商的模板本体是 kit.compiled.json 里的 AST 数据，由 KitSectionRenderer 解释执行——服务商写的任何东西都不会被当成 PHP / Blade 编译。
 */
final class KitBladeBridge
{
    /** @var array<string, string> 预览时临时目录（type => 目录），优先于已安装目录 */
    private static array $dirs = [];

    /** @var array<string, array> */
    private static array $cache = [];

    public static function register(string $type, string $dir): void
    {
        self::$dirs[$type] = $dir;
        unset(self::$cache[$type]);
    }

    public static function unregister(string $type): void
    {
        unset(self::$dirs[$type], self::$cache[$type]);
    }

    public static function forget(): void
    {
        self::$cache = [];
    }

    public static function render(string $type, string $variant, array $vars): string
    {
        if (preg_match('/^pk\d{1,10}_[a-z][a-z0-9_]{1,19}_\d{1,6}$/', $type) !== 1) {
            throw new RuntimeException('bad kit type');
        }
        $compiled = self::compiled($type);

        return KitSectionRenderer::render($type, $variant, $compiled, $vars);
    }

    public static function compiled(string $type): array
    {
        if (isset(self::$cache[$type])) {
            return self::$cache[$type];
        }
        $dir = self::$dirs[$type] ?? KitPaths::sections().'/'.$type;
        $raw = @file_get_contents($dir.'/kit.compiled.json');
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (! is_array($data) || ($data['type'] ?? null) !== $type) {
            throw new RuntimeException('kit section not installed: '.$type);
        }

        return self::$cache[$type] = $data;
    }

    /** 安装时写进 variants/<v>.blade.php 的固定内容（type / variant 已经过正则） */
    public static function stub(string $type, string $variant): string
    {
        if (preg_match('/^pk\d{1,10}_[a-z][a-z0-9_]{1,19}_\d{1,6}$/', $type) !== 1 || preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $variant) !== 1) {
            throw new RuntimeException('bad kit key');
        }

        return "{{-- 服务商区块桥接（Q2 Partner Kit 生成，勿改）：模板本体在 ../kit.compiled.json，由平台解释执行 --}}\n"
            ."{!! \\App\\SitePartnerKit\\Render\\KitBladeBridge::render('".$type."', '".$variant."', get_defined_vars()) !!}\n";
    }
}
