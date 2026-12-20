<?php

namespace App\Publish;

use App\Domain\Actions\AiFlowGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * 单据生成服务（docgen-service）的规则接口：AI 生成的系统把蓝图里的「自动生成单据」落成平台的生成规则，
 * 平台上手工配的规则也从这里读回来（计划模式的引用索引）。
 *
 * docgen 只收网关转发来的请求：带网关入站口令（X-Docgen-Gateway-Token，与网关 .env 的 DOCGEN_GATEWAY_TOKEN 同一把），
 * 再带 X-Company-Id / X-User-Id。本服务和网关一样是平台内部的可信调用方，用的是操作人本人的身份：
 * docgen 照样核对他是不是企业管理员、有没有表单设计维护权限、系统在不在他的搭建范围里（BuildGate）。
 *
 * 没配地址或口令时 configured() 为 false：调用方跳过并照实提醒，不当成失败（开发机、测试环境常见）。
 */
class DocgenClient
{
    private const TIMEOUT = 20;

    public function __construct(
        private readonly int $companyId,
        private readonly int $userId,
    ) {}

    public static function configured(): bool
    {
        return trim((string) config('atomic.docgen_url', '')) !== '' && trim((string) config('atomic.docgen_token', '')) !== '';
    }

    /**
     * 这家企业此刻能不能写生成规则：接没接上、套餐里有没有「单据生成」（f_docgen，基础版及以上；网关对浏览器的写操作也按它拦，
     * 本服务直连 docgen 不经网关，所以自己查一遍）。能写返回 null，不能写返回给人看的原因。billing 问不到时放行（同 PlanGate）。
     */
    public function unavailable(int $systemId = 0): ?string
    {
        if (! self::configured()) {
            return '单据生成服务还没接上（ai-service 没配 docgen 地址或口令），自动生成单据的规则这次没有写进平台';
        }

        try {
            app(\App\Support\Billing\BillingClient::class)->feature($this->companyId, 'f_docgen', $this->userId);
        } catch (\App\Support\Billing\BillingDenied) {
            return '当前套餐没有「单据生成」（基础版及以上才有），自动生成单据的规则这次没有写进平台；升级后再同步一次就会写上';
        } catch (\Throwable) {
            // billing 问不到：放行（同 PlanGate）
        }

        // 只读探一次：连不连得上、这个人能不能配生成规则（平台只许企业管理员配）
        try {
            $this->send('read', 'probe', fn (PendingRequest $c): Response => $c->get($this->url('/rules'), ['source_system_id' => max(1, $systemId)]), false);
        } catch (ImportFailure $e) {
            return match (true) {
                $e->remoteCode === 'DOCGEN_ADMIN_ONLY' || $e->httpStatus === 403 => '平台只许企业管理员配置单据生成规则，你不是企业管理员，自动生成单据的规则这次没有写进平台；请企业管理员再点一次「同步到系统」',
                default => '单据生成服务这会儿连不上（'.$e->getMessage().'），自动生成单据的规则这次没有写进平台，稍后再同步一次',
            };
        }

        return null;
    }

    /**
     * 一套系统的规则（来源或目标在这套系统里的都算）。只读。
     *
     * @return list<array<string, mixed>>
     *
     * @throws ImportFailure
     */
    public function rules(int $systemId): array
    {
        $out = [];
        foreach (['source_system_id', 'target_system_id'] as $key) {
            $response = $this->send('read', (string) $systemId, fn (PendingRequest $c): Response => $c->get($this->url('/rules'), [$key => $systemId]), false);
            foreach (is_array($response->json('items')) ? $response->json('items') : [] as $item) {
                if (is_array($item) && (int) ($item['id'] ?? 0) > 0) {
                    $out[(int) $item['id']] = $item;
                }
            }
        }

        return array_values($out);
    }

    /** @return array<string, mixed>|null 不存在（删掉了）返回 null @throws ImportFailure */
    public function rule(int $id): ?array
    {
        try {
            $response = $this->send('read', (string) $id, fn (PendingRequest $c): Response => $c->get($this->url('/rules/'.$id)), false);
        } catch (ImportFailure $e) {
            if ($e->httpStatus === 404) {
                return null;
            }

            throw $e;
        }

        return is_array($response->json('rule')) ? $response->json('rule') : null;
    }

    /** 新建（草稿）再启用；返回规则编号 @param array<string, mixed> $payload @throws ImportFailure */
    public function create(string $key, array $payload): int
    {
        $response = $this->send('doc_rules', $key, fn (PendingRequest $c): Response => $c->post($this->url('/rules'), $payload));
        $id = (int) ($response->json('rule.id') ?? 0);
        if ($id <= 0) {
            throw new ImportFailure('doc_rules', $key, '单据生成服务没有返回规则编号', $response->status());
        }

        return $id;
    }

    /** @param array<string, mixed> $payload @throws ImportFailure */
    public function update(string $key, int $id, array $payload): void
    {
        $this->send('doc_rules', $key, fn (PendingRequest $c): Response => $c->put($this->url('/rules/'.$id), $payload));
    }

    /** @throws ImportFailure */
    public function enable(string $key, int $id): void
    {
        $this->send('doc_rules', $key, fn (PendingRequest $c): Response => $c->post($this->url('/rules/'.$id.'/enable'), []));
    }

    /** @throws ImportFailure */
    public function disable(string $key, int $id): void
    {
        $this->send('doc_rules', $key, fn (PendingRequest $c): Response => $c->post($this->url('/rules/'.$id.'/disable'), []));
    }

    /** 删一条已经不在的算成功（重试时上一次可能已经删掉了） @throws ImportFailure */
    public function delete(string $key, int $id): void
    {
        try {
            $this->send('doc_rules', $key, fn (PendingRequest $c): Response => $c->delete($this->url('/rules/'.$id)));
        } catch (ImportFailure $e) {
            if ($e->httpStatus !== 404) {
                throw $e;
            }
        }
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws ImportFailure
     */
    private function send(string $step, string $objectKey, callable $call, bool $write = true): Response
    {
        if (! self::configured()) {
            throw new ImportFailure($step, $objectKey, '单据生成服务没有接上（ai-service 没配 docgen 地址或口令）');
        }
        if ($write) {
            AiFlowGuard::assertHumanTriggered('改动正式系统');
        }

        try {
            $response = $call(Http::timeout(self::TIMEOUT)->acceptJson()->withHeaders([
                'X-Docgen-Gateway-Token' => (string) config('atomic.docgen_token'),
                'X-Company-Id' => (string) $this->companyId,
                'X-User-Id' => (string) $this->userId,
            ]));
        } catch (ConnectionException $e) {
            throw new ImportFailure($step, $objectKey, '单据生成服务不可达：'.$e->getMessage());
        }

        if ($response->failed()) {
            $errors = $response->json('errors');
            $message = (string) ($response->json('message') ?? '');
            if (is_array($errors) && $errors !== []) {
                $message = implode('；', array_slice(array_map('strval', array_filter($errors, 'is_string')), 0, 5)) ?: $message;
            }

            throw new ImportFailure($step, $objectKey, '单据生成规则：'.($message !== '' ? $message : 'HTTP '.$response->status()), $response->status(),
                is_string($response->json('code')) ? $response->json('code') : null);
        }

        return $response;
    }

    private function url(string $path): string
    {
        return rtrim((string) config('atomic.docgen_url'), '/').'/api/v1/docgen'.$path;
    }
}
