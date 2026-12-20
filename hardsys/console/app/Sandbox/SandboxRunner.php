<?php

namespace App\Sandbox;

/**
 * 沙箱运行时抽象（方案 §4.3 Runner 抽象）。
 * 开发期实现：PodmanRunner（本机 rootless）；正式期：远程 runner 节点实现，上层零改动。
 */
interface SandboxRunner
{
    public function name(): string;

    /** 运行时是否可用（podman 在不在、能不能 info）。 */
    public function available(): bool;

    /** 创建并启动，返回容器 id。 */
    public function create(SandboxSpec $spec): string;

    public function exists(string $name): bool;

    public function running(string $name): bool;

    public function stop(string $name, int $timeoutSeconds = 10): void;

    public function remove(string $name, bool $force = true): void;

    /**
     * 在运行中的容器里执行命令。
     *
     * @param  list<string>  $argv
     * @return array{exit_code:int, stdout:string, stderr:string}
     */
    public function exec(string $name, array $argv, int $timeoutSeconds = 120): array;

    public function logs(string $name, int $tail = 200): string;

    /** @return array{cpu_percent:float, mem_usage_mb:float, mem_limit_mb:float, pids:int}|null */
    public function stats(string $name): ?array;

    /** @return list<array{name:string, status:string, image:string}> 本 runner 管理的（带前缀）容器 */
    public function list(): array;

    public function pullImage(string $image, int $timeoutSeconds = 600): void;
}
