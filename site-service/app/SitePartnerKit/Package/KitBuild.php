<?php

namespace App\SitePartnerKit\Package;

/** KitBuilder 的产物（全部是数据） */
final class KitBuild
{
    /** @var array<string, string> */
    public array $files = [];

    public string $sha256 = '';

    public int $bytes = 0;

    public int $partnerId = 0;

    public int $seq = 0;

    public ?string $kind = null;

    public ?string $key = null;

    /** @var array<string, mixed>|null */
    public ?array $manifest = null;

    /** @var array<string, mixed>|null */
    public ?array $schema = null;

    /** @var array{props: array, items: list<array>}|null */
    public ?array $fixture = null;

    /** @var array<string, array> variant => 编译结果 */
    public array $templates = [];

    public ?string $css = null;

    /** @var array<string, bool> */
    public array $images = [];

    /** @var array<string, bool> */
    public array $behaviors = [];

    /** @var array<string, string> desktop / mobile => 路径 */
    public array $screenshots = [];

    /** 装进渲染器后的键：区块 pk<partner>_<key>_<seq>，主题 pk<partner>-<key>-<seq> */
    public function installedKey(): string
    {
        return self::keyFor((string) $this->kind, $this->partnerId, (string) $this->key, $this->seq);
    }

    public static function keyFor(string $kind, int $partnerId, string $key, int $seq): string
    {
        return $kind === 'theme'
            ? 'pk'.$partnerId.'-'.$key.'-'.$seq
            : 'pk'.$partnerId.'_'.$key.'_'.$seq;
    }

    /** 给前端 / Q1 看的元数据 */
    public function meta(): array
    {
        $m = (array) $this->manifest;

        return array_filter([
            'variants' => $m['variants'] ?? null,
            'collection' => $m['collection'] ?? null,
            'slots' => $m['slots'] ?? null,
            'behaviors' => $m['behaviors'] ?? null,
            'themes' => $m['themes'] ?? null,
            'category' => $m['category'] ?? null,
            'base' => $m['base'] ?? null,
            'dark' => $m['dark'] ?? null,
            'industry' => $m['industry'] ?? null,
            'tags' => $m['tags'] ?? null,
            'screenshots' => array_values($this->screenshots),
            'file_count' => count($this->files),
        ], static fn ($v): bool => $v !== null);
    }
}
