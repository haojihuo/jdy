<?php

namespace App\Deploy;

use App\Gateway\PermissionResolver;
use App\Gateway\SessionService;
use App\Models\HsAudit;
use App\Models\HsDeployment;
use App\Models\HsScope;
use App\Models\HsServiceAccount;
use App\Models\HsSystem;
use App\Sandbox\SandboxManager;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * 把一个工作区目录（base-kit + 业务代码，已装配好）部署成一个沙箱（方案 §4.3 / 里程碑第 1 批 3.）。
 *
 * 一次部署做的事，按顺序：
 *   1. 读工作区 hardsys.json（系统声明：权限点 / 资源 / 路由）→ 存进 hs_systems.manifest
 *   2. 服务账号：每次部署轮换 token 与身份签名密钥（旧容器反正被替换）
 *   3. scope 默认集、角色映射默认（只在首次）
 *   4. 独立库 jdy2_hs_{slug} + 专属 MySQL 用户（只对自己的库有权）
 *   5. 写 env-file（密钥不走命令行）
 *   6. 销毁旧沙箱、按配额申请新沙箱：无网、只读根、/app 只读挂工作区、两个 unix socket 目录只读挂入
 *   7. 等 /healthz 通过，记部署、切 current_deployment、审计
 *
 * 不是 final：流水线测试用 Mockery 替掉它（真部署要 podman）。
 */
class DeployService
{
    public function __construct(
        private readonly SandboxManager $sandboxes,
        private readonly PermissionResolver $permissions,
        private readonly SessionService $sessions,
        private readonly DatabaseProvisioner $databases,
        private readonly WorkspaceInspector $workspaces,
    ) {}

    /**
     * @param  array{source?:string, cpus?:float, memory_mb?:int, pids_limit?:int, label?:string, health_timeout?:int}  $opts
     */
    public function deploy(HsSystem $system, array $opts = [], ?int $by = null, ?callable $log = null): HsDeployment
    {
        $cfg = (array) config('hardsys.deploy');
        $say = static function (string $line) use (&$dep, $log): void {
            $log && $log($line);
            if (isset($dep) && $dep instanceof HsDeployment) {
                $dep->appendLog($line);
            }
        };

        // 来源只能是本系统自己的工作区（审计 Z-026）。trusted_source 只有命令行 hs:deploy --source 会给（运维手工装配样板）
        $trusted = (bool) ($opts['trusted_source'] ?? false);
        $source = $trusted
            ? $this->workspaces->resolve((string) ($opts['source'] ?? $system->slug))
            : $this->workspaces->resolveFor($system->slug, $opts['source'] ?? null);
        $manifest = $this->workspaces->manifest($source);
        if (! $trusted && (string) $manifest['slug'] !== $system->slug) {
            throw new RuntimeException("hardsys.json 的 slug（{$manifest['slug']}）与系统 {$system->slug} 不一致，拒绝部署");
        }
        $resources = (array) ($manifest['resources'] ?? []);

        // hardsys.json 是 AI 可写的：资源值夹到档位上限，镜像只认白名单（审计 Z-091）
        [$maxCpus, $maxMem, $maxPids] = $this->resourceCaps();
        $cpus = max(0.25, min($maxCpus, (float) ($opts['cpus'] ?? $resources['cpus'] ?? config('hardsys.sandbox.default_cpus'))));
        $mem = max(128, min($maxMem, (int) ($opts['memory_mb'] ?? $resources['memory_mb'] ?? config('hardsys.sandbox.default_memory_mb'))));
        $pids = max(16, min($maxPids, (int) ($opts['pids_limit'] ?? $resources['pids_limit'] ?? config('hardsys.sandbox.default_pids_limit'))));
        $image = (string) ($resources['image'] ?? $cfg['runtime_image']);
        $allowedImages = array_values(array_unique(array_merge([(string) $cfg['runtime_image']], (array) ($cfg['allowed_images'] ?? []))));
        if (! in_array($image, $allowedImages, true)) {
            throw new RuntimeException("hardsys.json 指定的镜像 {$image} 不在部署白名单里（HS_ALLOWED_IMAGES），拒绝部署");
        }

        $dep = HsDeployment::query()->create([
            'system_id' => $system->id,
            'label' => (string) ($opts['label'] ?? 'd'.now()->format('ymdHis')),
            'source_path' => $source,
            'image' => $image,
            'cpus' => $cpus,
            'memory_mb' => $mem,
            'pids_limit' => $pids,
            'status' => 'deploying',
            'created_by' => $by,
        ]);

        try {
            // 1. manifest
            $system->manifest = $manifest;
            if (empty($system->name) && ! empty($manifest['name'])) {
                $system->name = (string) $manifest['name'];
            }
            $system->save();
            $say('manifest：'.count((array) ($manifest['permissions'] ?? [])).' 个权限点');

            // 2. 服务账号（轮换）
            $account = $this->rotateServiceAccount($system);
            $say('服务账号 '.$account['row']->account.' 已轮换（token 前缀 '.$account['row']->token_prefix.'）');

            // 3. scope / 角色映射
            foreach (HsScope::DEFAULT_ENABLED as $s) {
                HsScope::query()->firstOrCreate(['system_id' => $system->id, 'scope' => $s], ['enabled' => true]);
            }
            $seeded = $this->permissions->seedDefaults($system);
            $say('scope 默认 '.count(HsScope::DEFAULT_ENABLED)." 个；角色映射初始化 {$seeded} 条");

            // 4. 库
            $db = $this->databases->ensure($system);
            $dep->forceFill(['db_name' => $db['database'], 'db_user' => $db['username']])->save();
            $say('库 '.$db['database'].' / 用户 '.$db['username'].' 就绪');

            // 5. env-file
            $envFile = $this->writeEnvFile($system, $account['token'], $account['secret'], $db);
            $say('env-file 已写：'.basename($envFile).'（'.count($this->envLines($system, $account['token'], $account['secret'], $db)).' 项，值不记录）');

            // 6. 沙箱：--network none（只有 loopback），不发布端口；入口 / 平台 / 数据库全是 bind-mount 的 unix socket
            $short = $this->sandboxShortName($system);
            // 复核 R2-12：下一行销毁旧沙箱之后就没有回头路了（一套系统只有一个沙箱，新代码起来即上线）。
            // 调用方（流水线）可以传一个 guard，在这最后一刻再确认一次「任务没被取消」；它抛异常就停在这里，旧沙箱原样保留
            if (isset($opts['guard']) && is_callable($opts['guard'])) {
                ($opts['guard'])();
            }
            $this->sandboxes->destroy($short);
            $webDir = $this->webSocketDir($system);
            $this->ensureSocketDir($webDir);
            $sandbox = $this->sandboxes->launch($short, [
                'system_id' => $system->id,
                'company_id' => $system->company_id,
                'image' => $image,
                'cpus' => $cpus,
                'memory_mb' => $mem,
                'pids_limit' => $pids,
                'network' => 'none',
                'read_only' => true,
                'env_file' => $envFile,
                'volumes' => [
                    ['host' => $source, 'container' => (string) $cfg['mount_app'], 'ro' => true],
                    ['host' => (string) config('hardsys.gateway.socket_dir'), 'container' => (string) $cfg['mount_gw'], 'ro' => true],
                    ['host' => (string) $cfg['db_socket_dir'], 'container' => (string) $cfg['mount_db'], 'ro' => true],
                    ['host' => $webDir, 'container' => (string) $cfg['mount_web'], 'ro' => false],
                ],
                'tmpfs' => ['/tmp' => '256m', $cfg['mount_app'].'/storage' => '128m'],
                'workdir' => (string) $cfg['mount_app'],
            ]);
            $dep->forceFill(['sandbox_id' => $sandbox->id])->save();
            $say("沙箱 {$sandbox->name} 已启动：{$cpus}C/{$mem}MB，入口 ".$this->webSocketPath($system));

            // 7. 健康
            $this->waitHealthy($system, (int) ($opts['health_timeout'] ?? $cfg['health_timeout'] ?? 90), $say);

            $previous = $system->current_deployment_id;
            $dep->forceFill(['status' => 'running', 'deployed_at' => now()])->save();
            $system->forceFill(['status' => 'deployed', 'current_deployment_id' => $dep->id])->save();
            if ($previous && $previous !== $dep->id) {
                HsDeployment::query()->where('id', $previous)->where('status', 'running')->update(['status' => 'stopped']);
            }
            // 旧会话里签的身份密钥已轮换，让用户重新入场
            $this->sessions->revokeAllForSystem($system);
            HsAudit::record('admin', 'admin.deploy', ['system_id' => $system->id, 'company_id' => $system->company_id, 'user_id' => $by], 'ok', $system->slug, ['deployment_id' => $dep->id, 'cpus' => $cpus, 'memory_mb' => $mem]);
            $say('部署完成');

            return $dep->refresh();
        } catch (Throwable $e) {
            $dep->forceFill(['status' => 'failed', 'last_error' => mb_substr($e->getMessage(), 0, 500)])->save();
            $say('失败：'.$e->getMessage());
            HsAudit::record('admin', 'admin.deploy', ['system_id' => $system->id, 'company_id' => $system->company_id, 'user_id' => $by], 'error', $system->slug, ['deployment_id' => $dep->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);
            throw $e;
        }
    }

    public function undeploy(HsSystem $system, ?int $by = null): void
    {
        $this->sandboxes->destroy($this->sandboxShortName($system));
        if ($system->current_deployment_id) {
            HsDeployment::query()->where('id', $system->current_deployment_id)->update(['status' => 'stopped']);
        }
        $system->forceFill(['status' => 'disabled', 'current_deployment_id' => null])->save();
        $this->sessions->revokeAllForSystem($system);
        HsAudit::record('admin', 'admin.undeploy', ['system_id' => $system->id, 'company_id' => $system->company_id, 'user_id' => $by], 'ok', $system->slug);
    }

    /** 当前部署的沙箱上游（给 nginx auth_request 回 X-HS-Upstream，形如 unix:/run/jdy2-hs/web/safety/app.sock） */
    public function upstreamOf(HsSystem $system): ?string
    {
        if (! $system->isDeployed()) {
            return null;
        }
        $dep = $system->currentDeployment;
        $sb = $dep?->sandbox;
        if ($sb === null || ! in_array($sb->status, ['running', 'requested'], true)) {
            return null;
        }

        return 'unix:'.$this->webSocketPath($system);
    }

    /**
     * 单沙箱资源上限：cpus / memory 取套餐档位里最大的一档，pids 取配置。
     *
     * @return array{0: float, 1: int, 2: int}
     */
    private function resourceCaps(): array
    {
        $tiers = (array) config('hardsys.plans.tiers', []);
        $maxCpus = 0.0;
        $maxMem = 0;
        foreach ($tiers as $t) {
            $maxCpus = max($maxCpus, (float) ($t['cpus'] ?? 0));
            $maxMem = max($maxMem, (int) ($t['memory_mb'] ?? 0));
        }
        $maxCpus = $maxCpus > 0 ? $maxCpus : (float) config('hardsys.sandbox.default_cpus', 1);
        $maxMem = $maxMem > 0 ? $maxMem : (int) config('hardsys.sandbox.default_memory_mb', 2048);
        $maxPids = max((int) config('hardsys.sandbox.default_pids_limit', 512), (int) config('hardsys.sandbox.max_pids_limit', 2048));

        return [$maxCpus, $maxMem, $maxPids];
    }

    public function sandboxShortName(HsSystem $system): string
    {
        return 'sys-'.$system->slug;
    }

    public function webSocketDir(HsSystem $system): string
    {
        return rtrim((string) config('hardsys.deploy.web_socket_dir'), '/').'/'.$system->slug;
    }

    public function webSocketPath(HsSystem $system): string
    {
        return $this->webSocketDir($system).'/'.config('hardsys.deploy.web_socket_name');
    }

    private function ensureSocketDir(string $dir): void
    {
        if (PHP_OS_FAMILY === 'Windows' || app()->runningUnitTests() || is_dir($dir)) {
            return;   // 开发机 / 单测没有 /run，不建（Windows 下 /run 会落到当前盘根）
        }
        // 控制面以 jdy2-hs 运行，/run/jdy2-hs/web 由 tmpfiles 建好归它；nginx 要能进目录连 socket → 0755
        if (! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new RuntimeException("建不了入口 socket 目录：{$dir}");
        }
    }

    /** @return array{row:HsServiceAccount, token:string, secret:string} */
    private function rotateServiceAccount(HsSystem $system): array
    {
        $account = 'hs_'.str_replace('-', '_', $system->slug);
        $minted = HsServiceAccount::mintToken($account);
        $secret = bin2hex(random_bytes(32));
        $row = HsServiceAccount::query()->updateOrCreate(
            ['system_id' => $system->id],
            ['account' => $account, 'token_hash' => $minted['hash'], 'token_prefix' => $minted['prefix'], 'identity_secret' => $secret, 'enabled' => true],
        );

        return ['row' => $row, 'token' => $minted['token'], 'secret' => $secret];
    }

    /** @param array{database:string, username:string, password:string} $db */
    private function writeEnvFile(HsSystem $system, string $token, string $secret, array $db): string
    {
        $dir = rtrim((string) config('hardsys.deploy.workspaces_path'), '/');
        $path = $dir.'/'.$system->slug.'.env';
        $lines = $this->envLines($system, $token, $secret, $db);
        $body = '';
        foreach ($lines as $k => $v) {
            $body .= $k.'='.$v."\n";
        }
        $tmp = $path.'.tmp';
        if (file_put_contents($tmp, $body) === false) {
            throw new RuntimeException("写不了 env-file：{$path}");
        }
        @chmod($tmp, 0600);
        if (! rename($tmp, $path)) {
            throw new RuntimeException("写不了 env-file：{$path}");
        }

        return $path;
    }

    /**
     * @param  array{database:string, username:string, password:string}  $db
     * @return array<string, string>
     */
    private function envLines(HsSystem $system, string $token, string $secret, array $db): array
    {
        $cfg = (array) config('hardsys.deploy');
        $settings = (array) ($system->settings ?? []);
        if (empty($settings['app_key_enc'])) {
            $settings['app_key_enc'] = Crypt::encryptString('base64:'.base64_encode(random_bytes(32)));
            $system->settings = $settings;
            $system->save();
        }
        $appKey = Crypt::decryptString((string) $settings['app_key_enc']);

        return [
            'APP_NAME' => $this->envQuote($system->name),
            'APP_ENV' => 'production',
            'APP_DEBUG' => 'false',
            'APP_KEY' => $appKey,
            'APP_URL' => rtrim((string) config('hardsys.public_base'), '/').'/hs/'.$system->slug,
            'APP_TIMEZONE' => 'Asia/Shanghai',
            'LOG_CHANNEL' => 'stderr',
            'LOG_LEVEL' => 'info',
            'CACHE_STORE' => 'file',
            'SESSION_DRIVER' => 'array',
            'QUEUE_CONNECTION' => 'sync',
            'HS_SLUG' => $system->slug,
            'HS_SYSTEM_ID' => (string) $system->id,
            'HS_COMPANY_ID' => (string) $system->company_id,
            'HS_BASE_PATH' => '/hs/'.$system->slug,
            'HS_IDENTITY_SECRET' => $secret,
            'HS_SIGN_TTL' => (string) config('hardsys.gateway.sign_ttl'),
            'HS_PLATFORM_SOCKET' => rtrim((string) $cfg['mount_gw'], '/').'/'.config('hardsys.gateway.socket_name'),
            'HS_SERVICE_TOKEN' => $token,
            'HS_STORAGE_PATH' => rtrim((string) $cfg['mount_app'], '/').'/storage',
            'DB_CONNECTION' => 'mysql',
            'DB_SOCKET' => rtrim((string) $cfg['mount_db'], '/').'/'.$cfg['db_socket_name'],
            'DB_HOST' => 'localhost',
            'DB_DATABASE' => $db['database'],
            'DB_USERNAME' => $db['username'],
            'DB_PASSWORD' => $this->envQuote($db['password']),
            'PHP_CLI_SERVER_WORKERS' => '4',
            'HS_PORT' => (string) $cfg['container_port'],
            'HS_SOCKET' => rtrim((string) $cfg['mount_web'], '/').'/'.$cfg['web_socket_name'],
        ];
    }

    private function envQuote(string $v): string
    {
        // podman --env-file 不解析引号，逐字取值；所以这里只做换行防护
        return str_replace(["\r", "\n"], '', $v);
    }

    private function waitHealthy(HsSystem $system, int $seconds, callable $say): void
    {
        // 经容器入口 socket 打 healthz（和 nginx 走的是同一条路）
        $url = "http://hs-sandbox/hs/{$system->slug}/healthz";
        $sock = $this->webSocketPath($system);
        $deadline = microtime(true) + $seconds;
        $last = '';
        while (microtime(true) < $deadline) {
            try {
                $r = Http::timeout(3)->withOptions(['curl' => [CURLOPT_UNIX_SOCKET_PATH => $sock]])->get($url);
                if ($r->successful()) {
                    $say('healthz 通过：'.mb_substr($r->body(), 0, 120));

                    return;
                }
                $last = 'http '.$r->status();
            } catch (Throwable $e) {
                $last = $e->getMessage();
            }
            usleep(1_000_000);
        }
        $logs = '';
        try {
            $logs = $this->sandboxes->runner()->logs(config('hardsys.sandbox.name_prefix').$this->sandboxShortName($system), 40);
        } catch (Throwable) {
        }
        throw new RuntimeException("沙箱 {$seconds}s 内没有通过 healthz（{$last}）。容器日志：\n".mb_substr($logs, -1500));
    }
}
