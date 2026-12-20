<?php

namespace App\Sandbox;

use InvalidArgumentException;

/**
 * 一个沙箱容器的期望状态。所有资源字段都映射到容器参数（方案 §4.3 / §6.4）。
 */
final class SandboxSpec
{
    /**
     * @param  array<string, string>  $env
     * @param  list<array{host:string, container:string, ro?:bool}>  $volumes
     * @param  list<string>  $command
     */
    public function __construct(
        public readonly string $name,
        public readonly string $image,
        public readonly float $cpus,
        public readonly int $memoryMb,
        public readonly int $pidsLimit,
        public readonly ?int $hostPort = null,
        public readonly ?int $containerPort = null,
        public readonly string $network = 'none',
        public readonly bool $readOnly = true,
        public readonly array $env = [],
        public readonly array $volumes = [],
        public readonly array $command = [],
        public readonly ?string $workdir = null,
        public readonly string $publishHost = '127.0.0.1',
        /** 容器内可写 tmpfs：path => size（如 /tmp => 256m） */
        public readonly array $tmpfs = ['/tmp' => '256m'],
        /** 宿主上的 env 文件（密钥不走命令行，podman inspect 看不到） */
        public readonly ?string $envFile = null,
        /**
         * 用户命名空间映射。默认 keep-id：容器内 uid 10001（镜像 USER）= 宿主上的运行用户 jdy2-hs，
         * 这样工作区（770 jdy2-hs:nginx）、/run/jdy2-hs/web/{slug}（php-fpm 以 jdy2-hs 建）、
         * 网关 / MySQL socket 的权限在容器内外一致，不用把目录开成 777。空串 = 不传 --userns。
         */
        public readonly string $userns = 'keep-id:uid=10001,gid=10001',
    ) {
        if (! preg_match('/^[a-z0-9][a-z0-9_.-]{1,62}$/', $name)) {
            throw new InvalidArgumentException("非法沙箱名：{$name}");
        }
        if ($cpus <= 0 || $cpus > 64) {
            throw new InvalidArgumentException('cpus 必须在 (0, 64]');
        }
        if ($memoryMb < 64) {
            throw new InvalidArgumentException('memoryMb 至少 64');
        }
        if ($pidsLimit < 16) {
            throw new InvalidArgumentException('pidsLimit 至少 16');
        }
        if (($hostPort === null) !== ($containerPort === null)) {
            throw new InvalidArgumentException('hostPort 与 containerPort 要同时给');
        }
        if ($publishHost !== '127.0.0.1' && $publishHost !== '::1') {
            // 红线：沙箱端口只能绑回环，外部直接打端口打不到
            throw new InvalidArgumentException('沙箱端口只能发布到 127.0.0.1');
        }
        foreach ($env as $k => $_) {
            if (! preg_match('/^[A-Z_][A-Z0-9_]*$/', (string) $k)) {
                throw new InvalidArgumentException("非法环境变量名：{$k}");
            }
        }
        foreach ($volumes as $v) {
            $h = (string) ($v['host'] ?? '');
            $c = (string) ($v['container'] ?? '');
            if ($h === '' || $h[0] !== '/' || str_contains($h, ':') || str_contains($h, '..')) {
                throw new InvalidArgumentException("非法宿主挂载路径：{$h}");
            }
            if ($c === '' || $c[0] !== '/' || str_contains($c, ':')) {
                throw new InvalidArgumentException("非法容器挂载路径：{$c}");
            }
        }
        // env-file 是控制面自己写的宿主文件（不是沙箱边界），只要求绝对路径；Windows 开发机跑测试时允许盘符路径
        $absolute = $envFile === null || ($envFile !== '' && ($envFile[0] === '/' || (PHP_OS_FAMILY === 'Windows' && preg_match('/^[A-Za-z]:[\\\\\/]/', $envFile))));
        if (! $absolute || ($envFile !== null && str_contains($envFile, '..'))) {
            throw new InvalidArgumentException('envFile 必须是绝对路径');
        }
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return get_object_vars($this);
    }
}
