<?php

namespace Jdy2\TenantKit\Portable;

use Jdy2\TenantKit\Support\Canonical;

/**
 * 可移植包（jdpkg/1）的内存形态（M3 §3.1、§3.2）。
 *
 * 和逻辑包（LogicalPackage，键 = 生产 id）的区别：键是**业务键**（sys、col:hazard、form:hazard、print:hazard/notice、
 * df:detail、tool:photo、role:safety_admin、asset:<sha256>），内容里不含任何源企业的数字 id，跨企业安装、升级都认它。
 *
 * objects[key] = {key, type, name, parent, data, meta}
 *   - data 参与哈希（回环比对、三方合并、指纹都看它）；
 *   - meta 不参与哈希：运行痕迹与「装好后再设」的属性（表单 code_seq、打印默认模板、看板是否已发布），
 *     放这里是为了「导出 → 安装 → 再导出」哈希一致（安装器不一定能原样设回这些属性）。
 * assets[sha256] = {mime, ext, bytes}：只按内容寻址，资产 url 不进包（G5 回环比对时资产 url 除外）。
 * keys：业务键 ↔ 源逻辑键（keys.json），**只留在平台侧**（pkg_builds.keys_json），不随包下发，下一版沿用旧键用。
 */
final class PortablePackage
{
    public const FORMAT = 'jdpkg/1';

    /** 包种类（M3 §3.2 manifest.kind） */
    public const KINDS = ['system', 'template.form', 'template.approval', 'template.print', 'template.dataflow', 'ai_tool', 'bundle'];

    /** 对象类型 → 包内目录（单文件类型的 file 由 Jdpkg 处理） */
    public const DIRS = [
        'system' => 'system.json',
        'column' => 'columns.json',
        'form' => 'forms',
        'approval' => 'flows',
        'print' => 'prints',
        'page' => 'pages',
        'publish_scope' => 'publish',
        'dataset' => 'datasets',
        'dataflow' => 'dataflows',
        'ai_tool' => 'ai-tools',
        'message' => 'messages',
        'docgen' => 'docgen',
        'qrcode' => 'qrcodes',
        'demo' => 'demo',
        'migration' => 'migrations',
    ];

    /** 「二批对象」类型（MZ4：受 MARKET_OBJECTS_BATCH2_ENABLED 控制，开关由 installer 判断） */
    public const BATCH2_TYPES = ['qrcode', 'demo', 'migration'];

    /** @var array<string, array<string, mixed>> */
    public array $objects = [];

    /** @var array<string, array{mime: string, ext: string, bytes: string}> */
    public array $assets = [];

    /** @var array<string, string> 业务键 → 源逻辑键 */
    public array $keys = [];

    /** @var array<string, mixed> 结构清单 inventory.json（InventoryBuilder 生成；详情页、搜索、字段匹配只读它） */
    public array $inventory = [];

    /**
     * @param  array<string, mixed>  $manifest  见 Portabilizer::manifest()；objects 索引、integrity 由 Jdpkg 写包时补
     */
    public function __construct(public array $manifest = []) {}

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $meta
     */
    public function put(string $key, string $type, string $name, ?string $parent, array $data, array $meta = []): void
    {
        $this->objects[$key] = ['key' => $key, 'type' => $type, 'name' => $name, 'parent' => $parent, 'data' => $data, 'meta' => $meta];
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

    public function kind(): string
    {
        return (string) ($this->manifest['package']['kind'] ?? 'system');
    }

    /** 对象哈希：类型 + 归属 + 内容（与 LogicalPackage::hashOf 同口径，meta 不算） */
    public function hashOf(string $key): ?string
    {
        $o = $this->objects[$key] ?? null;

        return $o === null ? null : self::objectHash($o);
    }

    /** @param array<string, mixed> $o */
    public static function objectHash(array $o): string
    {
        return Canonical::hash([$o['type'], $o['parent'], $o['data']]);
    }

    /** @return array<string, string> key => hash（按键排序） */
    public function hashes(): array
    {
        $out = [];
        foreach ($this->objects as $k => $o) {
            $out[$k] = self::objectHash($o);
        }
        ksort($out, SORT_STRING);

        return $out;
    }

    /**
     * 整包内容哈希：对象哈希 + 角色占位 + 字段需求 + 资产内容哈希 + 种类 / 锚点 / 组合子包。
     * 不含：版本号、构建时间、keys.json、资产 url、签名 —— 「导出 → 安装 → 再导出」只比内容（G5）。
     */
    public function contentHash(): string
    {
        $roles = [];
        foreach ((array) ($this->manifest['roles'] ?? []) as $r) {
            $roles[(string) $r['key']] = array_diff_key((array) $r, ['used_by' => 1]);
        }
        ksort($roles, SORT_STRING);
        $assets = array_keys($this->assets);
        sort($assets, SORT_STRING);

        return Canonical::hash([
            'kind' => $this->kind(),
            'anchor' => $this->manifest['package']['anchor'] ?? null,
            'objects' => $this->hashes(),
            'roles' => $roles,
            'requires_fields' => $this->manifest['requires']['fields'] ?? [],
            'children' => $this->manifest['children'] ?? [],
            'assets' => $assets,
        ]);
    }

    /** @return list<string> 内容里出现的全部 $ref（业务键） */
    public static function refsIn(mixed $data): array
    {
        $out = [];
        $walk = static function (mixed $v) use (&$walk, &$out): void {
            if (is_string($v)) {
                if (preg_match_all('/@@([a-z_]+(?::[A-Za-z0-9_\/.\-]+)?)@@/', $v, $m)) {
                    foreach ($m[1] as $t) {
                        $out[] = str_starts_with($t, 'dftable:') ? substr($t, 8) : $t;
                    }
                }

                return;
            }
            if (! is_array($v)) {
                return;
            }
            if (isset($v['$ref']) && is_string($v['$ref'])) {
                $out[] = $v['$ref'];

                return;
            }
            if (isset($v['$role']) && is_string($v['$role'])) {
                $out[] = $v['$role'];

                return;
            }
            foreach ($v as $x) {
                $walk($x);
            }
        };
        $walk($data);

        return array_values(array_unique($out));
    }
}
