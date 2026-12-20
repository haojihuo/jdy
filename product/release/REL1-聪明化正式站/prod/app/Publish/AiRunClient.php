<?php

namespace App\Publish;

use App\Domain\Actions\AiFlowGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 网关 → ai-service 的导入运行记录接口。
 *
 * 蓝图与运行记录都存在 ai-service，落库权限在网关，所以一次导入是两边配合：
 * 网关先 claim 拿到蓝图与 run，落库过程中 patch 进度，最后 finish 定状态。
 */
class AiRunClient
{
    private const TIMEOUT = 30;

    public function __construct(
        private readonly int $companyId,
        private readonly int $userId,
    ) {}

    /**
     * 领取一次导入。返回 ai-service 的原始响应，422 之类的业务拒绝原样交给调用方处理。
     */
    public function claim(int $sessionId): Response
    {
        AiFlowGuard::assertHumanTriggered('发布系统');

        return $this->client()->post($this->url($sessionId));
    }

    /** @param  'import'|'sync'|'demo'|null  $kind  不传时 ai-service 只看会改结构的两种 */
    public function latest(int $sessionId, ?string $kind = null): Response
    {
        return $this->client()->get($this->url($sessionId).'/latest', $kind !== null ? ['kind' => $kind] : []);
    }

    /** 领一趟演示数据：返回 run + 填表计划（拓扑排好序的表单与字段说明） */
    public function claimDemo(int $sessionId): Response
    {
        AiFlowGuard::assertHumanTriggered('生成演示数据');

        return $this->client()->post($this->url($sessionId, 'demo-runs'));
    }

    /**
     * 让 AI 给一张表单编几行。编数据的往返比落库慢得多，单独给长超时。
     *
     * @param  array<string, mixed>  $payload  {form_key, count, parent_samples, hint}
     */
    public function demoRows(int $sessionId, array $payload): Response
    {
        return $this->client()->timeout(180)->post($this->url($sessionId, 'demo-data').'/rows', $payload);
    }

    /**
     * 回报进度。
     *
     * 刻意吞掉异常：进度回报失败不该让一次已经在写租户库的导入中断 ——
     * 真实对象都建出来了却因为「进度没记上」回滚，是最糟的结果。
     * 最终的 finish 会把完整进度补齐。
     *
     * @param  array<string, mixed>  $progress
     * @param  array<string, mixed>  $idMap
     */
    public function patch(int $sessionId, int $runId, array $progress, array $idMap): void
    {
        $payload = ['progress' => $progress, 'id_map' => $idMap];
        $appId = (int) ($idMap['app']['id'] ?? 0);

        if ($appId > 0) {
            $payload['system_app_id'] = $appId;
        }

        try {
            $this->client()->patch($this->url($sessionId).'/'.$runId, $payload);
        } catch (ConnectionException $e) {
            Log::warning('ai import progress report failed', [
                'session_id' => $sessionId,
                'run_id' => $runId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /** @param array<string, mixed> $payload {status, progress, id_map, errors, system_app_id} */
    public function finish(int $sessionId, int $runId, array $payload): Response
    {
        return $this->client()->post($this->url($sessionId).'/'.$runId.'/finish', $payload);
    }

    /** 领取一次发布后的差异同步：返回 run + 最新蓝图 + 已落库的基准蓝图 */
    public function claimSync(int $sessionId): Response
    {
        AiFlowGuard::assertHumanTriggered('同步到正式系统');

        return $this->client()->post($this->url($sessionId, 'sync-runs'));
    }

    /** @param array<string, mixed> $payload {status, changes, id_map, errors} */
    public function finishSync(int $sessionId, int $runId, array $payload): Response
    {
        return $this->client()->post($this->url($sessionId, 'sync-runs').'/'.$runId.'/finish', $payload);
    }

    private function url(int $sessionId, string $resource = 'import-runs'): string
    {
        return rtrim((string) config('atomic.self_url'), '/').'/api/v1/ai/sessions/'.$sessionId.'/'.$resource;
    }

    private function client(): PendingRequest
    {
        return Http::timeout(self::TIMEOUT)
            ->acceptJson()
            ->asJson()
            ->withHeaders([
                'X-Company-Id' => (string) $this->companyId,
                'X-User-Id' => (string) $this->userId,
                // 内部调用凭证：import-runs / sync-runs / demo-runs 只认这个头，浏览器经网关透传拿不到
                'X-Ai-Internal-Token' => (string) config('atomic.internal_token'),
            ]);
    }
}
