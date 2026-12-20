<?php

namespace App\Deploy;

use RuntimeException;

/**
 * 工作区：/opt/jdy2/hardsys/workspaces/{slug}，装配好的 base-kit + 业务代码。
 * 只允许部署 workspaces_path 之下的目录（不能把宿主任意目录挂进沙箱）。
 * hardsys.json（系统声明）必须存在且合法——这是 AI 不许改清单之外、流水线必须产出的文件。
 */
class WorkspaceInspector
{
    public function __construct(private readonly string $root) {}

    public function resolve(string $sourceOrSlug): string
    {
        $root = rtrim($this->root, '/');
        $path = str_starts_with($sourceOrSlug, '/') ? $sourceOrSlug : $root.'/'.$sourceOrSlug;
        $real = realpath($path);
        if ($real === false || ! is_dir($real)) {
            throw new RuntimeException("工作区不存在：{$path}");
        }
        $rootReal = realpath($root) ?: $root;
        if ($real !== $rootReal && ! str_starts_with($real, $rootReal.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException("工作区必须在 {$root} 之下：{$real}");
        }
        foreach (['artisan', 'public/index.php', 'hardsys.json', 'bootstrap/cache/packages.php'] as $f) {
            if (! is_file($real.'/'.$f)) {
                throw new RuntimeException("工作区缺 {$f}（还没装配？）：{$real}");
            }
        }

        return $real;
    }

    /**
     * 某套系统允许部署的来源（审计 Z-026：工作区原来不分租户，任一企业管理员可以把别家的代码部署成自己的系统）：
     *   - 不传 / 传自己的 slug → workspaces/{slug}
     *   - 绝对路径 → 必须落在 workspaces/{slug}/ 之下（流水线的版本目录 src/v{n}）
     * 其它一律拒绝。slug 全局唯一（hs_systems.slug unique），所以「目录名 = 系统 slug」就等于「属于这套系统的企业」。
     */
    public function resolveFor(string $slug, ?string $source = null): string
    {
        $source = $source === null || $source === '' ? $slug : $source;
        if (! str_starts_with($source, '/')) {
            if ($source !== $slug) {
                throw new RuntimeException("只能部署本系统自己的工作区（{$slug}），不能用 {$source}");
            }

            return $this->resolve($slug);
        }
        $real = $this->resolve($source);
        $root = rtrim($this->root, '/');
        $own = (realpath($root) ?: $root).DIRECTORY_SEPARATOR.$slug;
        if ($real !== $own && ! str_starts_with($real, $own.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException("只能部署本系统自己的工作区（{$slug}）及其版本目录：{$real}");
        }

        return $real;
    }

    /**
     * 已装配好、可部署的工作区清单（给设置页的部署对话框选 source）。
     *
     * @param  list<string>|null  $onlySlugs  只列这些目录（调用方传本企业 hs_systems 的 slug；null = 不过滤，只给命令行用）
     * @return list<array{slug:string, name:string, description:?string, permissions:int, menus:int}>
     */
    public function list(?array $onlySlugs = null): array
    {
        $root = rtrim($this->root, '/');
        if (! is_dir($root)) {
            return [];
        }
        $out = [];
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..' || ! preg_match('/^[a-z][a-z0-9-]{1,19}$/', $entry)) {
                continue;
            }
            if ($onlySlugs !== null && ! in_array($entry, $onlySlugs, true)) {
                continue;
            }
            try {
                $ws = $this->resolve($entry);
                $m = $this->manifest($ws);
            } catch (RuntimeException) {
                continue;
            }
            $out[] = [
                'slug' => $entry,
                'name' => (string) $m['name'],
                'description' => isset($m['description']) && is_string($m['description']) ? $m['description'] : null,
                'permissions' => count($m['permissions']),
                'menus' => count((array) ($m['menus'] ?? [])),
            ];
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public function manifest(string $workspace): array
    {
        $raw = file_get_contents($workspace.'/hardsys.json');
        $m = json_decode((string) $raw, true);
        if (! is_array($m)) {
            throw new RuntimeException('hardsys.json 不是合法 JSON');
        }
        foreach (['name', 'slug'] as $k) {
            if (empty($m[$k]) || ! is_string($m[$k])) {
                throw new RuntimeException("hardsys.json 缺 {$k}");
            }
        }
        $perms = (array) ($m['permissions'] ?? []);
        foreach ($perms as $i => $p) {
            if (! is_array($p) || empty($p['key']) || ! preg_match('/^[a-z][a-z0-9_]*(\.[a-z][a-z0-9_]*)+$/', (string) $p['key'])) {
                throw new RuntimeException("hardsys.json permissions[{$i}] 的 key 不合法（形如 hazard.report）");
            }
        }
        $m['permissions'] = array_values($perms);

        return $m;
    }
}
