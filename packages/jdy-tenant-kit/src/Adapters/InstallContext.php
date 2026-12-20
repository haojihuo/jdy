<?php

namespace Jdy2\TenantKit\Adapters;

use Jdy2\TenantKit\Portable\InstallScope;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\PortableRefs;

/**
 * 安装时交给适配器的上下文。
 *
 * installed：业务键 → 目标逻辑键（合并引擎建出来的 sys / col / form，加上前面适配器建出来的 tool / df / ds …），适配器往里追加；
 * journal：补偿记录（{adapter, op, ...}），PackageInstaller 逆序交给 AdapterRegistry::undo；
 * options：sandbox=true 表示审核沙箱（M3 §8.2：消息只记录不启用、数据流不开定时、AI 小工具只连平台模型），
 *          min_schedule_minutes（企业套餐 df_min_schedule_minutes，安装时收紧定时），enable_flows 等。
 */
final class InstallContext
{
    /** @var list<array<string, mixed>> */
    public array $journal = [];

    /** @var list<array{step: string, object_key: string, message: string}> */
    public array $errors = [];

    /** @var list<string> */
    public array $changes = [];

    /**
     * @param  array<string, string>  $installed
     * @param  array<string, mixed>  $options
     */
    public function __construct(
        public readonly PortablePackage $package,
        public array $installed,
        public InstallScope $scope,
        public readonly PortableRefs $refs,
        public readonly int $systemId,
        public readonly array $options = [],
    ) {}

    /** 以 id 模式解析（适配器写服务接口要的都是数字 id） */
    public function decode(mixed $data, string $path = '$'): mixed
    {
        $this->scope->keys = $this->installed + $this->scope->keys;

        return $this->refs->fromPortable($data, $this->scope->withMode(InstallScope::ID), $path);
    }

    public function sandbox(): bool
    {
        return (bool) ($this->options['sandbox'] ?? false);
    }

    public function record(array $entry, string $change): void
    {
        $this->journal[] = $entry;
        $this->changes[] = $change;
    }

    public function fail(string $step, string $key, \Throwable|string $e): void
    {
        $this->errors[] = ['step' => $step, 'object_key' => $key, 'message' => is_string($e) ? $e : $e->getMessage()];
    }

    /** 业务键 → 目标数字 id（col:x → 栏目 id；sys → 系统 id） */
    public function idOf(string $bizKey): ?int
    {
        $logical = $this->installed[$bizKey] ?? $this->scope->keys[$bizKey] ?? null;
        $this->scope->keys = $this->installed + $this->scope->keys;

        return $logical !== null ? $this->scope->idOfLogical($logical) : null;
    }
}
