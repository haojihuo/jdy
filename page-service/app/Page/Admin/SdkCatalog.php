<?php

namespace App\Page\Admin;

use App\Page\Build\Compiler;
use Illuminate\Support\Facades\Cache;

/**
 * 组件库只读展示（平台后台 X5；方案 A4 C10「组件库只读展示 SDK 版本和组件清单」）。
 * 都是从代码里读出来的，不另存一份：
 *   - SDK 版本：toolchain/runtime/VERSION（源码里的版本号）+ 服务器上实际编译好的运行时版本（Compiler::runtimeVersion，dist/current.json）；
 *   - 组件：toolchain/runtime/kit/*.vue 的文件名（以文件为准），说明取 docs/sdk.md「组件库」一节的表格（入参、插槽 / 事件）；
 *   - SDK 方法：docs/sdk.md「SDK」一节里加粗的 sdk.xxx / useQuery 签名。
 * 文档里没写的组件照样列出来（说明为空），这样「加了组件没补文档」能一眼看出来。结果缓存 10 分钟（换了版本要重跑 22，fpm 重载后缓存也就过期了）。
 */
final class SdkCatalog
{
    public function __construct(private readonly Compiler $compiler) {}

    /** @return array<string, mixed> */
    public function describe(): array
    {
        return Cache::remember('pg:admin:sdk-catalog:'.$this->stamp(), 600, fn (): array => $this->build());
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        $runtimeDir = rtrim((string) config('page.build.toolchain'), '/\\').'/runtime';
        $version = trim((string) @file_get_contents($runtimeDir.'/VERSION'));
        $docs = (string) @file_get_contents((string) config('assistant.sdk_doc'));
        $documented = $this->componentDocs($docs);

        $components = [];
        foreach (glob($runtimeDir.'/kit/*.vue') ?: [] as $file) {
            $name = basename($file, '.vue');
            if (preg_match('/^[A-Z][A-Za-z0-9]{1,40}$/', $name) !== 1) {
                continue;
            }
            $doc = $documented[$name] ?? null;
            $components[] = [
                'name' => $name,
                'props' => $doc['props'] ?? '',
                'slots' => $doc['slots'] ?? '',
                'documented' => $doc !== null,
            ];
        }
        usort($components, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return [
            'sdk_version' => preg_match('/^[0-9A-Za-z._-]{1,32}$/', $version) === 1 ? $version : null,
            'runtime_version' => $this->compiler->runtimeVersion(),
            'components' => $components,
            'methods' => $this->methods($docs),
            'doc_components_missing' => array_values(array_diff(array_keys($documented), array_column($components, 'name'))),
        ];
    }

    /** @return array<string, array{props: string, slots: string}> */
    private function componentDocs(string $docs): array
    {
        $out = [];
        foreach (preg_split('/\R/u', $docs) ?: [] as $line) {
            if (preg_match('/^\|\s*`(Pg[A-Za-z0-9]+)`\s*\|(.*)\|(.*)\|\s*$/u', $line, $m) === 1) {
                $out[$m[1]] = ['props' => self::plain($m[2]), 'slots' => self::plain($m[3])];
            }
        }

        return $out;
    }

    /** @return list<array{signature: string, summary: string}> */
    private function methods(string $docs): array
    {
        $out = [];
        $seen = [];
        foreach (preg_split('/\R/u', $docs) ?: [] as $line) {
            if (preg_match('/^(?:-\s*)?\*\*`((?:sdk\.[a-zA-Z]+|useQuery)\([^`]*\))`\*\*(.*)$/u', $line, $m) !== 1) {
                continue;
            }
            $sig = $m[1];
            if (isset($seen[$sig])) {
                continue;
            }
            $seen[$sig] = true;
            // ltrim 按字节削，会切坏开头的汉字，所以按字去
            $out[] = ['signature' => $sig, 'summary' => mb_substr(self::plain(preg_replace('/^[ ：:]+/u', '', $m[2]) ?? $m[2]), 0, 160)];
        }

        return $out;
    }

    private static function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', str_replace(['`', '**'], '', $text)));
    }

    /** 文档 / 组件目录改了缓存就换一份 */
    private function stamp(): string
    {
        $runtimeDir = rtrim((string) config('page.build.toolchain'), '/\\').'/runtime';

        return substr(md5(implode('|', [@filemtime((string) config('assistant.sdk_doc')), @filemtime($runtimeDir.'/kit'), @filemtime($runtimeDir.'/VERSION')])), 0, 12);
    }
}
