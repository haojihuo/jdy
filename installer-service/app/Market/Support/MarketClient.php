<?php

namespace App\Market\Support;

use App\Support\InstallerException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/**
 * installer → market（契约 §5.3）：
 *  - install-token/verify：一次性安装令牌（30 分钟、绑定企业与授权）；fail-closed。
 *  - install-check：真正开始装 / 升级前再问一次版本有没有被召回（建任务时核过令牌，排队期间可能被召回）。
 *  - installer-events：经 ins_task_events 外发箱投递（event_uid 幂等，market 收不到就退避重投；任务结束时、installer:market-events 时冲刷）。
 *  - 网关 platform-info（兼容检查）。
 * 测试里换成假实现（容器 instance）。
 */
class MarketClient
{
    public const EVENT_TYPES = ['installation.created', 'installation.succeeded', 'installation.partial', 'installation.failed', 'installation.rolled_back',
        'installation.upgraded', 'installation.uninstalled', 'installation.rollback_incomplete', 'build.done', 'verify.done', 'smoke.done', 'drill.done', 'sign.done', 'enforce.done'];

    /** @return array{company_id: int, license_id: int, version_id: int, package_sha256: string, mode: string} */
    public function verifyToken(string $token): array
    {
        $d = $this->call('GET', '/api/v1/internal/market/install-token/verify', ['token' => $token]);

        return ['company_id' => (int) ($d['company_id'] ?? 0), 'license_id' => (int) ($d['license_id'] ?? 0), 'version_id' => (int) ($d['version_id'] ?? 0),
            'package_sha256' => (string) ($d['package_sha256'] ?? ''), 'mode' => (string) ($d['mode'] ?? 'COPY')];
    }

    /**
     * 版本被召回就抛 VERSION_RECALLED。市场连不上、超时、返回看不懂：试 3 次，还不行就不装（UPSTREAM_UNAVAILABLE，市场那边会自动重试）；
     * 404 = 市场还是没有这个接口的旧版本：放行并记日志，和加这道检查之前一样。
     *
     * @param  list<int|string|null>  $versionIds
     */
    public function assertNotRecalled(array $versionIds): void
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $versionIds), static fn (int $v): bool => $v > 0)));
        if ($ids === []) {
            return;
        }
        for ($i = 1; ; $i++) {
            try {
                $d = $this->call('GET', '/api/v1/internal/market/install-check', ['version_ids' => implode(',', $ids)]);
                if (! isset($d['recalled']) || ! is_array($d['recalled'])) {
                    throw new InstallerException('UPSTREAM_UNAVAILABLE', 'market-service 返回看不懂', 503, ['service' => 'market-service']);
                }
                break;
            } catch (InstallerException $e) {
                if ($e->status === 404) {
                    Log::warning('installer.recall_check_missing', ['version_ids' => $ids]);

                    return;
                }
                if ($i >= 3) {
                    throw new InstallerException('UPSTREAM_UNAVAILABLE', '暂时查不到这个版本能不能装，稍后会自动再试', 503, ['service' => 'market-service']);
                }
                Sleep::for(2)->seconds();
            }
        }
        if (array_intersect($ids, array_map('intval', $d['recalled'])) !== []) {
            throw new InstallerException('VERSION_RECALLED', '这个版本已召回或停止安装，没有安装', 409);
        }
    }

    /** 网关平台版本（拿不到返回 null，调用方用本地配置兜底） */
    public function platformInfo(): ?array
    {
        try {
            return ServiceHttp::send('gateway', 'GET', config('installer_market.gateway.url').'/api/v1/internal/market/platform-info',
                ['X-Market-Internal-Token' => (string) config('installer_market.gateway.token')]);
        } catch (\Throwable) {
            return null;
        }
    }

    /** 记一条事件（与业务写入同事务调用更好；失败不影响任务） */
    public function emit(string $type, int $taskId, int $companyId, array $fields, array $data, ?string $uid = null): void
    {
        if (! in_array($type, self::EVENT_TYPES, true)) {
            throw new \InvalidArgumentException('未知事件 '.$type);
        }
        $uid ??= 'ins:'.$taskId.':'.$type;
        if (str_starts_with($type, 'installation.')) {
            $fields = $this->installationFields($taskId, $fields);
        }
        $payload = ['event_uid' => $uid, 'type' => $type, 'task_id' => (string) $taskId, 'company_id' => $companyId] + $fields + ['data' => $data];
        DB::table('ins_task_events')->insertOrIgnore(['task_id' => $taskId, 'event_uid' => $uid, 'type' => $type, 'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'status' => 'PENDING', 'tries' => 0, 'next_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    /**
     * MS2：installation.* 事件一律带 license_id（market 靠它找授权 / 试装；没有就补 null 键）；
     * 任务或实例带试装标识时另带 trial_no（试装 72h 授权之外的兜底关联键）。
     */
    private function installationFields(int $taskId, array $fields): array
    {
        $payload = json_decode((string) (DB::table('installer_tasks')->where('id', $taskId)->value('payload') ?? ''), true) ?: [];
        $iid = (int) ($fields['installation_id'] ?? 0);
        $inst = $iid > 0 ? DB::table('ins_installations')->where('id', $iid)->first() : null;
        if (($fields['license_id'] ?? null) === null) {
            $lid = $payload['license_id'] ?? DB::table('ins_task_ext')->where('task_id', $taskId)->value('license_id') ?? $inst?->license_id;
            $fields['license_id'] = $lid !== null ? (int) $lid : null;
        }
        $trial = $payload['trial_no'] ?? $inst?->trial_no ?? null;
        if ($trial !== null && $trial !== '' && ! isset($fields['trial_no'])) {
            $fields['trial_no'] = (string) $trial;
        }

        return $fields;
    }

    /** 冲刷外发箱；返回投递成功条数 */
    public function flush(int $limit = 50, ?int $taskId = null): int
    {
        $q = DB::table('ins_task_events')->where('status', 'PENDING')->where('next_at', '<=', now())->orderBy('id')->limit($limit);
        if ($taskId !== null) {
            $q->where('task_id', $taskId);
        }
        $sent = 0;
        foreach ($q->get() as $row) {
            try {
                $this->call('POST', '/api/v1/internal/market/installer-events', json_decode((string) $row->payload_json, true));
                DB::table('ins_task_events')->where('id', $row->id)->update(['status' => 'SENT', 'tries' => $row->tries + 1, 'last_error' => null, 'updated_at' => now()]);
                $sent++;
            } catch (\Throwable $e) {
                $tries = (int) $row->tries + 1;
                DB::table('ins_task_events')->where('id', $row->id)->update(['tries' => $tries, 'last_error' => mb_substr($e->getMessage(), 0, 500),
                    'next_at' => now()->addMinutes(min(60, 2 ** min($tries, 6))), 'updated_at' => now()]);
                Log::warning('installer.market_event_failed', ['id' => $row->id, 'type' => $row->type, 'error' => $e->getMessage()]);
            }
        }

        return $sent;
    }

    protected function call(string $method, string $path, array $body): array
    {
        $token = (string) config('installer_market.market.token');
        if ($token === '') {
            throw new InstallerException('UPSTREAM_UNAVAILABLE', '没有配置 INSTALLER_MARKET_TOKEN', 503, ['service' => 'market-service']);
        }

        return ServiceHttp::send('market-service', $method, config('installer_market.market.url').$path, ['X-Market-Internal-Token' => $token], $body);
    }
}
