<?php

namespace Jdy2\TenantKit\Portable;

/**
 * 一次安装的上下文：业务键 → 目标企业的键 / id、角色绑定、字段映射、资产回填。
 *
 * keys[业务键] = 目标企业逻辑键（col:1000000003 这样的临时 id，或已建好的 col:42、tool:77、df:25）。
 * 解析模式：
 *  - logical：给 MergeApplier 的目标逻辑包用 —— 租户库对象（sys / col / form）留成 {"$ref": 逻辑键}，由 RefRegistry::decode 解析；
 *            其余（tool / qr / df …）直接换成数字 id（它们在合并前已经建好）；
 *  - id：给适配器和合并后的补装（看板、带二维码的打印、发布范围）用 —— 一律换成数字 id，form: 换成最新定义 id。
 */
final class InstallScope
{
    public const LOGICAL = 'logical';

    public const ID = 'id';

    /** 由 RefRegistry::decode 解析的逻辑键种类（MergeApplier 的 resolve 认得） */
    public const KIT_KINDS = ['sys', 'col', 'form'];

    /** @var callable(int $app, int $column): ?int|null 栏目最新定义 id（id 模式解析 form: 用） */
    private $latestDefinition;

    /** @var callable(string $token): ?string|null 额外令牌解析（dftable:df:x → 物化表名），由数据工厂适配器提供 */
    private $tokenResolver;

    /**
     * @param  array<string, string>  $keys  业务键 → 目标逻辑键
     * @param  array<string, list<array{id: int|string, name?: string}>>  $bindings  角色业务键 → 成员
     * @param  array<string, array{id?: string, code?: string}>  $fieldMap  $field 键 → 目标字段
     * @param  array<string, array{id: int, url?: string}>  $assets  sha256 → 目标企业 oss 文件
     */
    public function __construct(
        public array $keys = [],
        public array $bindings = [],
        public array $fieldMap = [],
        public array $assets = [],
        public string $mode = self::LOGICAL,
        ?callable $latestDefinition = null,
        ?callable $tokenResolver = null,
    ) {
        $this->latestDefinition = $latestDefinition;
        $this->tokenResolver = $tokenResolver;
    }

    public function withMode(string $mode): self
    {
        $c = clone $this;
        $c->mode = $mode;

        return $c;
    }

    public function withTokenResolver(callable $fn): self
    {
        $c = clone $this;
        $c->tokenResolver = $fn;

        return $c;
    }

    public function withLatestDefinition(callable $fn): self
    {
        $c = clone $this;
        $c->latestDefinition = $fn;

        return $c;
    }

    public function logicalOf(string $bizKey): ?string
    {
        return $this->keys[$bizKey] ?? null;
    }

    public function token(string $token): ?string
    {
        return $this->tokenResolver !== null ? ($this->tokenResolver)($token) : null;
    }

    /** 逻辑键 → 数字 id；form:<col> 解析为该栏目最新定义 id */
    public function idOfLogical(string $logical): ?int
    {
        if (str_starts_with($logical, 'form:')) {
            $col = (int) substr($logical, 5);
            $sys = $this->keys['sys'] ?? null;
            if ($this->latestDefinition === null || $sys === null) {
                return null;
            }

            return ($this->latestDefinition)((int) substr($sys, 4), $col);
        }
        if (preg_match('/^[a-z_]+:(\d+)$/', $logical, $m)) {
            return (int) $m[1];
        }
        if (preg_match('/^print:\d+\/(\d+)$/', $logical, $m)) {
            return (int) $m[1];
        }

        return null;
    }
}
