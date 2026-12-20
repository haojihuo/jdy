<?php

namespace App\Hs;

use RuntimeException;

/**
 * hardsys.json（系统声明）读取器：名字 / slug / 权限点 / 菜单 / 资源配额。
 * 文件由流水线产出、控制面部署时校验，运行时只读。
 */
final class Manifest
{
    /** @var array<string, mixed> */
    private array $data;

    public function __construct(?string $path = null)
    {
        $path ??= base_path('hardsys.json');
        $raw = is_file($path) ? file_get_contents($path) : false;
        $data = $raw === false ? null : json_decode($raw, true);
        if (! is_array($data)) {
            throw new RuntimeException("hardsys.json 缺失或不是合法 JSON：{$path}");
        }
        $this->data = $data;
    }

    public function name(): string
    {
        return (string) ($this->data['name'] ?? config('app.name'));
    }

    public function slug(): string
    {
        return (string) ($this->data['slug'] ?? config('hs.slug'));
    }

    /** @return list<array{key:string, label:string, default?:array<string,mixed>}> */
    public function permissions(): array
    {
        $out = [];
        foreach ((array) ($this->data['permissions'] ?? []) as $p) {
            if (is_array($p) && ! empty($p['key'])) {
                $out[] = ['key' => (string) $p['key'], 'label' => (string) ($p['label'] ?? $p['key'])] + $p;
            }
        }

        return $out;
    }

    /** @return list<string> */
    public function permissionKeys(): array
    {
        return array_map(fn ($p) => $p['key'], $this->permissions());
    }

    public function permissionLabel(string $key): ?string
    {
        foreach ($this->permissions() as $p) {
            if ($p['key'] === $key) {
                return $p['label'];
            }
        }

        return null;
    }

    /** 前端菜单声明：[{key, title, path, icon, permission}] @return list<array<string, mixed>> */
    public function menus(): array
    {
        return array_values(array_filter((array) ($this->data['menus'] ?? []), 'is_array'));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }
}
