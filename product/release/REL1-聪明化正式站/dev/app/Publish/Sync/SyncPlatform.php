<?php

namespace App\Publish\Sync;

use App\Domain\Actions\AiFlowGuard;
use App\Publish\ImportFailure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * 原子同步额外要用的两个平台接口：只读探一下平台通不通（预检），恢复删掉的栏目（退回）。
 *
 * 不加进 {@see \App\Publish\TenantWriter}：那个文件不归本块，而且它是「导入器的写接口集合」。
 * 请求头与它完全一致（X-Company-Id / X-User-Id / X-Operator-Id + 服务间凭证），失败同样抛 ImportFailure。
 *
 * 栏目删除在平台上是标记删除（company-service SystemColumnService::softDelete），有 restore 接口；
 * 2026-12-17 开发服实测：删了再恢复，栏目回到原处，表单里的数据、发布权限都还在（见交接单 P-C）。
 */
class SyncPlatform
{
    private const TIMEOUT = 30;

    public function __construct(
        private readonly int $companyId,
        private readonly int $userId,
    ) {}

    /**
     * 只读探一下：读这套系统本身。连不上、被拒、系统不在了都抛错，预检据此整趟不写。
     *
     * @throws ImportFailure
     */
    public function probe(int $appId): void
    {
        $this->send('precheck', (string) $appId, fn (PendingRequest $c): Response => $c->get(
            $this->url('company', '/api/v1/system-apps/'.$appId),
        ));
    }

    /**
     * 恢复一个标记删除的栏目。分组级联删除时子栏目不会跟着恢复（实测），所以每个栏目各恢复各的。
     *
     * @throws ImportFailure
     */
    public function restoreColumn(int $appId, int $columnId): void
    {
        AiFlowGuard::assertHumanTriggered('改动正式系统');

        $this->send('columns', (string) $columnId, fn (PendingRequest $c): Response => $c->post(
            $this->url('company', '/api/v1/system-apps/'.$appId.'/columns/'.$columnId.'/restore'),
            [],
        ));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws ImportFailure
     */
    private function send(string $step, string $objectKey, callable $call): Response
    {
        try {
            $response = $call($this->client());
        } catch (ConnectionException $e) {
            throw new ImportFailure($step, $objectKey, '服务不可达：'.$e->getMessage());
        }

        if ($response->failed()) {
            $message = (string) ($response->json('message') ?? '');

            throw new ImportFailure(
                $step,
                $objectKey,
                $message !== '' ? $message : 'HTTP '.$response->status(),
                $response->status(),
                is_string($response->json('code')) ? $response->json('code') : null,
            );
        }

        return $response;
    }

    private function client(): PendingRequest
    {
        return Http::timeout(self::TIMEOUT)
            ->acceptJson()
            ->withHeaders([
                'X-Company-Id' => (string) $this->companyId,
                'X-User-Id' => (string) $this->userId,
                'X-Operator-Id' => (string) $this->userId,
            ] + \App\Support\ServiceAuth::token());
    }

    private function url(string $service, string $path): string
    {
        return rtrim((string) config('atomic.'.$service.'_url'), '/').$path;
    }
}
