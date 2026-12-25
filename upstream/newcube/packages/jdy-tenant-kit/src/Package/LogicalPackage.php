<?php

namespace Jdy2\TenantKit\Package;

use Jdy2\TenantKit\Support\Canonical;

/**
 * 逻辑包：一组系统（及其栏目、表单、审批、打印、看板、发布配置）去掉库内易变信息后的结构化快照。
 *
 * 对象以逻辑键索引（product/04 §1.2 的思路，但因为沙箱是「ID 保真克隆」，键直接用生产 id）：
 *   sys:{app}              系统
 *   col:{column}           栏目（含分组）
 *   form:{column}          表单（该栏目「最新」一版定义；definition_id 不进内容）
 *   flow:{column}          审批流（该栏目 active 版本；版本 id 不进内容）
 *   print:{app}/{tpl}      打印模板（打印表按系统分表，id 只在系统内唯一）
 *   page:{column}          看板 / 聚合页（发布钉住的那一版；没发布取最新）
 *   publish:{column}       发布配置（数据权限块 + 自定义成员）
 * 内容里跨对象的数字引用由 RefRegistry 换成 {"$ref": "<逻辑键>"}，于是「哪个库读出来的」不影响哈希。
 *
 * 结构：['format', 'meta'（不参与哈希）, 'objects' => [key => ['key','type','name','system','parent','data']]]
 */
final class LogicalPackage
{
    public const FORMAT = 'jdy2-logical/1';

    /** @var array<string, array<string, mixed>> */
    public array $objects = [];

    /** @param array<string, mixed> $meta */
    public function __construct(public array $meta = []) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function put(string $key, string $type, string $name, ?string $system, ?string $parent, array $data): void
    {
        $this->objects[$key] = [
            'key' => $key,
            'type' => $type,
            'name' => $name,
            'system' => $system,
            'parent' => $parent,
            'data' => $data,
        ];
    }

    public function has(string $key): bool
    {
        return isset($this->objects[$key]);
    }

    /** @return array<string, mixed>|null */
    public function get(string $key): ?array
    {
        return $this->objects[$key] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function ofType(string $type): array
    {
        return array_filter($this->objects, static fn (array $o): bool => $o['type'] === $type);
    }

    /** 对象哈希：类型 + 父子归属 + 内容（name 本身在 data 里） */
    public function hashOf(string $key): ?string
    {
        $o = $this->objects[$key] ?? null;

        return $o === null ? null : Canonical::hash([$o['type'], $o['parent'], $o['data']]);
    }

    /** @return array<string, string> key => hash（按键排序） */
    public function hashes(): array
    {
        $out = [];
        foreach (array_keys($this->objects) as $k) {
            $out[$k] = (string) $this->hashOf($k);
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /** 整包内容哈希（不含 meta）：再导出一致性比对用 */
    public function contentHash(): string
    {
        return Canonical::hash($this->hashes());
    }

    /** 只留下指定键（快照「受影响对象」用） */
    public function only(array $keys): self
    {
        $p = new self($this->meta);
        foreach ($keys as $k) {
            if (isset($this->objects[$k])) {
                $p->objects[$k] = $this->objects[$k];
            }
        }

        return $p;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        ksort($this->objects, SORT_STRING);

        return ['format' => self::FORMAT, 'meta' => $this->meta, 'objects' => $this->objects, 'content_hash' => $this->contentHash()];
    }

    public function toJson(): string
    {
        return (string) json_encode($this->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /** @param array<string, mixed>|string $raw */
    public static function fromArray(array|string $raw): self
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        }
        if (($raw['format'] ?? '') !== self::FORMAT) {
            throw new \InvalidArgumentException('不是 '.self::FORMAT.' 逻辑包');
        }
        $p = new self(is_array($raw['meta'] ?? null) ? $raw['meta'] : []);
        foreach ((array) ($raw['objects'] ?? []) as $k => $o) {
            $p->objects[(string) $k] = $o;
        }
        if (isset($raw['content_hash']) && $raw['content_hash'] !== $p->contentHash()) {
            // 包文件被改过（或存储损坏）：不能拿它去合并生产
            throw new \UnexpectedValueException('逻辑包内容哈希不一致，包文件可能被篡改或损坏');
        }

        return $p;
    }
}
