<?php

namespace App\Proto;

use App\Sandbox\SandboxRunner;
use App\Sandbox\SandboxSpec;
use RuntimeException;

/**
 * 在一次性 Playwright 容器里给原型截图（rootless podman，--network none，只读根）。
 *   挂载：dist → /dist (ro)、shots → /shots (rw)、tools/shoot → /shoot (ro)
 *   容器里 node /shoot/shoot.mjs 起本地 http 服务 + Chromium，按 plan.json 逐张截图，结果写 /shots/result.json。
 * 这里只负责拼参数、起容器、等结束、读结果；容器用完即删。
 */
final class Screenshotter
{
    public function __construct(private readonly SandboxRunner $runner) {}

    /**
     * 决定截哪些：每一页用第一个（全权限）角色截一张；其它角色各截它能看的第一页（看权限差异）。
     *
     * @param  array<string, mixed>  $spec
     * @return list<array{file: string, path: string, role: string, page: string}>
     */
    public static function plan(array $spec): array
    {
        $roles = $spec['roles'];
        $pages = array_values(array_filter($spec['pages'], fn (array $p): bool => $p['in_menu']));
        $shots = [];
        $primary = $roles[0]['key'];
        foreach ($pages as $p) {
            $shots[] = ['file' => "{$p['key']}__{$primary}.png", 'path' => $p['path'], 'role' => $primary, 'page' => $p['key']];
        }
        foreach (array_slice($roles, 1) as $r) {
            foreach ($pages as $p) {
                if ($p['permission'] === null || in_array($p['permission'], $r['permissions'], true)) {
                    $shots[] = ['file' => "{$p['key']}__{$r['key']}.png", 'path' => $p['path'], 'role' => $r['key'], 'page' => $p['key']];
                    break;
                }
            }
        }

        return $shots;
    }

    /**
     * @param  list<array{file: string, path: string, role: string, page: string}>  $shots
     * @return array{ok: bool, shots: list<array<string, mixed>>, error: ?string, ms: int}
     */
    public function shoot(string $slug, int $version, string $distDir, string $shotsDir, array $shots): array
    {
        $tools = rtrim((string) config('hardsys.proto.tools_path'), '/').'/shoot';
        if (! is_file($tools.'/shoot.mjs')) {
            throw new RuntimeException("截图工具不存在：{$tools}/shoot.mjs（10-hardsys.sh §4f 没装？）");
        }
        if (! is_dir($shotsDir) && ! @mkdir($shotsDir, 0775, true) && ! is_dir($shotsDir)) {
            throw new RuntimeException("建目录失败：{$shotsDir}");
        }
        foreach (glob($shotsDir.'/*.{png,json}', GLOB_BRACE) ?: [] as $old) {
            @unlink($old);
        }
        $timeout = max(60, (int) config('hardsys.proto.shot_timeout', 240));
        file_put_contents($shotsDir.'/plan.json', json_encode([
            'width' => (int) config('hardsys.proto.shot_width', 1440), 'height' => (int) config('hardsys.proto.shot_height', 900),
            'per_shot_ms' => 15000,
            'shots' => array_map(fn (array $s): array => ['file' => $s['file'], 'path' => $s['path'], 'role' => $s['role']], $shots),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        $name = 'hs-shot-'.preg_replace('/[^a-z0-9-]/', '', $slug).'-v'.$version.'-'.substr(bin2hex(random_bytes(3)), 0, 6);
        $spec = new SandboxSpec(
            name: $name,
            image: (string) config('hardsys.proto.shot_image'),
            cpus: 1.0, memoryMb: 1536, pidsLimit: 512,
            network: 'none', readOnly: true,
            env: ['HOME' => '/tmp', 'PLAYWRIGHT_BROWSERS_PATH' => '/ms-playwright', 'NODE_OPTIONS' => '--max-old-space-size=512'],
            volumes: [
                ['host' => $distDir, 'container' => '/dist', 'ro' => true],
                ['host' => $shotsDir, 'container' => '/shots', 'ro' => false],
                ['host' => $tools, 'container' => '/shoot', 'ro' => true],
            ],
            command: ['node', '/shoot/shoot.mjs', '--dist', '/dist', '--out', '/shots', '--plan', '/shots/plan.json'],
            workdir: '/tmp',
            tmpfs: ['/tmp' => '768m'],
            // 宿主 jdy2-hs(1000) ↔ 容器 pwuser(1000)：shots 目录可写、/ms-playwright 可读
            userns: 'keep-id',
        );

        $t0 = microtime(true);
        $this->runner->create($spec);
        try {
            $deadline = $t0 + $timeout;
            while (microtime(true) < $deadline && $this->runner->running($name)) {
                usleep(1_500_000);
            }
            $logs = $this->runner->logs($name, 100);
            $timedOut = $this->runner->running($name);
        } finally {
            try {
                $this->runner->remove($name, true);
            } catch (\Throwable) {
                // 删不掉留给 reconcile
            }
        }
        $ms = (int) ((microtime(true) - $t0) * 1000);
        $result = is_file($shotsDir.'/result.json') ? json_decode((string) file_get_contents($shotsDir.'/result.json'), true) : null;
        if (! is_array($result)) {
            return ['ok' => false, 'shots' => [], 'error' => ($timedOut ? "截图容器超时（{$timeout}s）" : '截图容器没有产出 result.json').'：'.mb_substr(trim($logs), -1500), 'ms' => $ms];
        }
        $byFile = [];
        foreach ($shots as $s) {
            $byFile[$s['file']] = $s;
        }
        $out = [];
        foreach ((array) ($result['shots'] ?? []) as $r) {
            $file = (string) ($r['file'] ?? '');
            $out[] = [
                'file' => $file, 'page' => $byFile[$file]['page'] ?? '', 'role' => (string) ($r['role'] ?? ''), 'path' => (string) ($r['path'] ?? ''),
                'ok' => (bool) ($r['ok'] ?? false) && is_file($shotsDir.'/'.$file), 'title' => (string) ($r['title'] ?? ''),
                'errors' => array_values(array_slice((array) ($r['errors'] ?? []), 0, 10)),
            ];
        }

        return ['ok' => (bool) ($result['ok'] ?? false), 'shots' => $out, 'error' => $result['error'] ?? null, 'ms' => $ms];
    }
}
