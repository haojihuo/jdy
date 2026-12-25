<?php

namespace App\Tools\Capabilities;

use App\Tools\Runtime\ToolException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * 隐患识别服务（POST /v1/hazard/ask）：现场照片 + 说明 → 一条条隐患，每条带类别、等级、法规和标准依据、整改建议。
 *
 * 这是一个现成的专用接口，不是大模型对话：入参、出参都是固定的（下面两张表），
 * 工具定义只能从里面挑，不能自己起名字——和标准证照识别是一个路数。
 *
 * 地址和密钥只从服务端配置读（tools.hazard.*，来自 .env），不进工具定义、不进运行记录、不回给前端。
 */
class HazardApi
{
    /** 外部 AI 授权里的服务商键 */
    public const PROVIDER = 'hazard-api';

    /** 运行记录里记的「模型」 */
    public const MODEL = 'hazard-api';

    /** 接口一次最多收几张图 */
    public const MAX_IMAGES = 4;

    /** 接口收的文字说明上限（字） */
    public const MAX_DESCRIPTION = 2000;

    /**
     * 能用的入参：标识 → [名称, 允许的类型]
     *
     * @var array<string, array{0: string, 1: list<string>}>
     */
    public const INPUTS = [
        'photos' => ['现场照片', ['images', 'image']],
        'description' => ['现场说明', ['long_text', 'text']],
        'industry' => ['行业', ['text', 'enum']],
        'region' => ['地区', ['text', 'enum']],
    ];

    /**
     * 能用的出参：标识 → [名称, 类型]
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const OUTPUTS = [
        'hazards' => ['隐患明细', 'table'],
        'hazard_count' => ['隐患条数', 'number'],
        'summary' => ['识别小结', 'text'],
        'analysis' => ['现场分析', 'long_text'],
        'overall_rectification' => ['综合整改建议', 'long_text'],
        'report' => ['识别报告', 'long_text'],
    ];

    /**
     * 「隐患明细」里能用的列：标识 → [名称, 类型]
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const HAZARD_COLUMNS = [
        'description' => ['隐患描述', 'long_text'],
        'category' => ['隐患类别', 'text'],
        'risk_level' => ['隐患等级', 'text'],
        'legal_basis' => ['法规依据', 'long_text'],
        'rectification' => ['整改建议', 'long_text'],
        'basis_status' => ['依据情况', 'text'],
        'scene' => ['场所', 'text'],
        'domain' => ['专业领域', 'text'],
        'source' => ['登记方式', 'text'],
    ];

    public function isConfigured(): bool
    {
        return $this->baseUrl() !== '' && trim((string) config('tools.hazard.key', '')) !== '';
    }

    /**
     * 问一次。接口同时只处理两个请求，正忙（429）时等一会儿再问，问到规定次数还是忙就报「正忙」。
     *
     * @param  list<array{mime: string, base64: string}>  $images
     * @return array<string, mixed> 接口回答里的 result（另带 markdown）
     *
     * @throws ToolException
     */
    public function ask(array $images, string $description, string $industry = '', string $region = ''): array
    {
        if (! $this->isConfigured()) {
            throw ToolException::unavailable('隐患识别服务还没有配置，请联系平台管理员');
        }
        $body = array_filter([
            'industry' => $industry,
            'region' => $region,
            'description' => $description,
        ], static fn (string $v): bool => $v !== '');
        if ($images !== []) {
            $body['images'] = array_map(static fn (array $i): string => 'data:'.$i['mime'].';base64,'.$i['base64'], $images);
        }
        $body['stream'] = false;

        $tries = max(1, (int) config('tools.hazard.busy_retries', 6));
        $wait = max(1, (int) config('tools.hazard.busy_wait', 8));
        for ($i = 1; ; $i++) {
            $response = $this->post($body);
            if ($response->status() !== 429 || $i >= $tries) {
                break;
            }
            sleep($wait);
        }

        if ($response->status() !== 200) {
            throw $this->failure($response->status(), $this->reason($response->json()));
        }
        $data = $response->json();
        $result = is_array($data) && is_array($data['result'] ?? null) ? $data['result'] : null;
        if ($result === null) {
            throw ToolException::unavailable('隐患识别服务回答的格式不对，请稍后再试', true);
        }
        $result['markdown'] = is_string($data['markdown'] ?? null) ? $data['markdown'] : '';

        return $result;
    }

    /** @param  array<string, mixed>  $body */
    private function post(array $body): \Illuminate\Http\Client\Response
    {
        try {
            return Http::timeout(max(30, (int) config('tools.hazard.timeout', 150)))
                ->connectTimeout(10)
                ->withToken(trim((string) config('tools.hazard.key', '')))
                ->acceptJson()
                ->asJson()
                ->post($this->baseUrl().'/v1/hazard/ask', $body);
        } catch (ConnectionException) {
            // 不带原始报错：里面可能有地址
            throw ToolException::unavailable('连不上隐患识别服务，或者等了太久没有回答，请稍后再试', true);
        } catch (Throwable) {
            throw ToolException::unavailable('调用隐患识别服务出错，请稍后再试', true);
        }
    }

    private function failure(int $status, string $reason): ToolException
    {
        $reason = \App\Tools\Runtime\ErrorText::said($reason);
        $tail = $reason !== '' ? '：'.$reason : '';

        return match (true) {
            $status === 401 || $status === 403 => ToolException::unavailable('隐患识别服务不认平台的密钥，请联系平台管理员'),
            $status === 413 => ToolException::badRequest('照片太大，隐患识别服务收不下，请换小一点的照片'),
            $status === 422 || $status === 400 => ToolException::badRequest('隐患识别服务不接受这次的内容'.$tail),
            $status === 429 => ToolException::unavailable('隐患识别服务正忙，请过一会儿再试', true),
            $status === 502 || $status === 503 => ToolException::unavailable('隐患识别服务暂时不能用'.$tail, true),
            default => ToolException::unavailable("隐患识别服务出错（{$status}）".$tail, true),
        };
    }

    /** 接口报错是 {"error": "原因"}，422 有时是 {"detail": …} */
    private function reason(mixed $data): string
    {
        if (! is_array($data)) {
            return '';
        }
        $raw = $data['error'] ?? $data['detail'] ?? '';
        if (is_array($raw)) {
            $raw = json_encode($raw, JSON_UNESCAPED_UNICODE);
        }

        return mb_substr(trim((string) $raw), 0, 200);
    }

    private function baseUrl(): string
    {
        return rtrim(trim((string) config('tools.hazard.base_url', '')), '/');
    }
}
