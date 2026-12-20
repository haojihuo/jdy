<?php

namespace App\Domain\CustomPage;

use App\Support\Billing\DelegateAttribution;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * 调 page-service 的「按需求书生成页面」内部接口（契约 17 · A9）。
 *
 * 地址：config('atomic.page_url')，缺省 http://127.0.0.1:9224（22-page-service.sh 的缺省端口）。
 * 口令：X-Ai-Internal-Token 头里带**专用口令** PAGE_INTERNAL_AI_TOKEN（XA · RA P2-11：jdy2.conf 的 JDY2_PAGE_INTERNAL_AI_TOKEN，
 * 08 / 22 只写进 ai-service 与 page-service 两边）；不再用网关、写死系统也有的 AI_INTERNAL_TOKEN。没配 = 不调。
 * 接口挂在 /api/v1/page-internal/*，不在网关转发的 /api/v1/pages/* 下面，浏览器够不着。
 * 发布人不明（userId ≤ 0）时不调用（以前会冒充 1 号用户去问，靠 page-service 403 兜底）。
 * 委托场景（W3）：入站请求 / 队列任务带着的委托归属原样透传成 X-Delegate-Id / X-Delegate-Payer-Company-Id。
 */
class PageServiceClient
{
    private const TIMEOUT = 20;

    /**
     * 这家企业能不能用页面 AI（在不在 JDY2_PAGE_AI_COMPANIES 名单里、模型配没配好）。问不到当作不能用。
     *
     * @return array{enabled: bool, reason: string|null}
     */
    public function capability(int $companyId, int $userId): array
    {
        if ($userId <= 0) {
            return ['enabled' => false, 'reason' => '不知道是谁发布的系统，无法让页面 AI 做页面；需求书已保存，请重新发布。'];
        }
        if (self::token() === '') {
            return ['enabled' => false, 'reason' => '自定义页面服务的内部口令没有配置，需求书已保存，请联系平台。'];
        }

        return Cache::remember('ai:page-ai-capability:'.$companyId, 60, function () use ($companyId, $userId): array {
            try {
                $res = $this->client($companyId, $userId)->get($this->url('/api/v1/page-internal/spec-capability'));
                if ($res->successful()) {
                    return ['enabled' => (bool) $res->json('enabled'), 'reason' => $res->json('reason')];
                }

                return ['enabled' => false, 'reason' => '自定义页面服务暂时不可用（'.$res->status().'），需求书已保存，稍后可重试。'];
            } catch (Throwable) {
                return ['enabled' => false, 'reason' => '自定义页面服务连不上，需求书已保存，稍后可重试。'];
            }
        });
    }

    public function forgetCapability(int $companyId): void
    {
        Cache::forget('ai:page-ai-capability:'.$companyId);
    }

    /**
     * 交一份需求书：page-service 给这个栏目建页面（已有就用已有的），排一轮自动模式的页面助手任务。
     *
     * @param  array<string, mixed>  $payload  system_id, column_id, name, spec_text, spec, auto_publish, ref
     * @return array{page_id: int, run_id: int, status: string}
     *
     * @throws RuntimeException
     */
    public function start(int $companyId, int $userId, array $payload): array
    {
        if ($userId <= 0) {
            throw new RuntimeException('不知道是谁发布的系统，无法让页面 AI 做页面。');
        }
        if (self::token() === '') {
            throw new RuntimeException('自定义页面服务的内部口令没有配置（PAGE_INTERNAL_AI_TOKEN）。');
        }
        try {
            $res = $this->client($companyId, $userId)->post($this->url('/api/v1/page-internal/spec-runs'), $payload);
        } catch (Throwable $e) {
            throw new RuntimeException('自定义页面服务连不上：'.mb_substr($e->getMessage(), 0, 200));
        }
        if (! $res->successful()) {
            $msg = (string) ($res->json('message') ?? '');
            throw new RuntimeException(($msg !== '' ? $msg : '自定义页面服务拒绝了这次生成').'（'.$res->status().(is_string($res->json('code')) ? ' '.$res->json('code') : '').'）');
        }

        return [
            'page_id' => (int) $res->json('page_id'),
            'run_id' => (int) $res->json('run_id'),
            'status' => (string) ($res->json('status') ?? 'running'),
        ];
    }

    /**
     * 一个页面的生成进度。问不到回 null（调用方保持原状态）。
     *
     * @return array<string, mixed>|null
     */
    public function status(int $companyId, int $userId, int $pageId): ?array
    {
        if ($userId <= 0 || self::token() === '') {
            return null;
        }
        try {
            $res = $this->client($companyId, $userId)->get($this->url('/api/v1/page-internal/spec-runs/'.$pageId));

            return $res->successful() && is_array($res->json()) ? $res->json() : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function client(int $companyId, int $userId): PendingRequest
    {
        $headers = [
            'X-Ai-Internal-Token' => self::token(),
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
        ];
        $delegate = DelegateAttribution::current();
        if ($delegate !== null) {
            $headers['X-Delegate-Id'] = (string) $delegate['delegate_id'];
            if ($delegate['payer_company_id'] > 0) {
                $headers['X-Delegate-Payer-Company-Id'] = (string) $delegate['payer_company_id'];
            }
        }

        return Http::timeout(self::TIMEOUT)->connectTimeout(5)->acceptJson()->withHeaders($headers);
    }

    private static function token(): string
    {
        return (string) config('ai_models.page_service.internal_token', '');
    }

    private function url(string $path): string
    {
        return rtrim((string) config('atomic.page_url', 'http://127.0.0.1:9224'), '/').$path;
    }
}
