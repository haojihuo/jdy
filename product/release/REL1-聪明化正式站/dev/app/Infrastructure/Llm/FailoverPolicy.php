<?php

namespace App\Infrastructure\Llm;

use App\Infrastructure\DeepSeek\DeepSeekException;

/**
 * 一次调用最终失败后要不要换备用（契约 A1：超时、5xx、429、限流、余额不足），以及失败原因的分类（熔断日志 / 状态页 / 探测结果用）。
 *
 *   换：连不上 / 超时 / 流断（retryable 且无状态码）、5xx、429、401 / 402 / 403（密钥、账户、欠费）、
 *       404 或报错里说型号不存在、报错里说余额 / 额度不足 / 欠费 / 过载；返回空内容（retryable）；
 *       **Kimi 的参数类 400 / 422**（XA · RA P1-2）：型号名不存在、json_mode（response_format）不支持、reasoning_effort /
 *       max_completion_tokens 等参数不被接受、invalid_request_error —— Kimi 接入没有用真实密钥调通过，参数兼容性没核，
 *       这类错误换到原来的 DeepSeek 一定能过，所以按「该换」处理，并计入熔断（连续几次后整个歇掉，期间直接走备用）；
 *   不换：其它供应商的 4xx（请求写错了，换一家也过不了）、内容审核拦截、执行层判额（QuotaGuard 抛的不是 DeepSeekException）。
 */
final class FailoverPolicy
{
    /** 失败原因码 → 中文说明（日志里两样都写，状态页显示中文） */
    public const REASONS = [
        'content_filter' => '内容审核拦截（不换备用）',
        'quota' => '余额 / 额度不足、欠费、限流或过载',
        'transport' => '超时 / 连不上 / 流中断 / 空回复',
        'server_error' => '服务端 5xx',
        'auth' => '密钥无效或无权限（401 / 403）',
        'billing' => '账户欠费（402）',
        'not_found' => '接口或型号不存在（404）',
        'rate_limited' => '限流（429）',
        'timeout' => '请求超时或冲突（408 / 409）',
        'model_not_found' => '型号名不存在',
        'param_rejected' => '参数不被接受（型号名 / json_mode / reasoning_effort / max_completion_tokens 等，Kimi 参数类 400）',
        'bad_request' => '请求不合法（4xx，不换备用）',
        'other' => '其它错误（不换备用）',
    ];

    public static function shouldSwitch(DeepSeekException $e, ?string $provider = null): bool
    {
        return self::classify($e, $provider)['switch'];
    }

    /**
     * @return array{code: string, text: string, switch: bool}
     */
    public static function classify(DeepSeekException $e, ?string $provider = null): array
    {
        $body = strtolower((string) $e->responseBody.' '.$e->getMessage());
        $status = $e->httpStatus;
        $out = static fn (string $code, bool $switch): array => ['code' => $code, 'text' => self::REASONS[$code] ?? $code, 'switch' => $switch];

        if (preg_match('/content_filter|sensitive|high risk|risk_control|data_inspection/', $body) === 1) {
            return $out('content_filter', false);
        }
        if (preg_match('/insufficient|balance|quota|arrear|suspend|overload|exceeded_current_quota|rate_limit/', $body) === 1) {
            return $out('quota', true);
        }
        if ($status === null) {
            return $out($e->retryable ? 'transport' : 'other', $e->retryable);
        }
        if ($status >= 500) {
            return $out('server_error', true);
        }
        $byStatus = [401 => 'auth', 403 => 'auth', 402 => 'billing', 404 => 'not_found', 408 => 'timeout', 409 => 'timeout', 429 => 'rate_limited'];
        if (isset($byStatus[$status])) {
            return $out($byStatus[$status], true);
        }
        if (in_array($status, [400, 422], true)) {
            if (preg_match('/model[^"]{0,40}(not[ _]found|not exist|does not exist|invalid|unsupported)|not found the model|no such model/', $body) === 1) {
                return $out('model_not_found', true);
            }
            // Kimi：参数类 400 一律换备用（型号 / json_mode / 思考力度 / 输出长度等参数兼容性没有真实调通核过）
            if ($provider === 'kimi') {
                return $out('param_rejected', true);
            }

            return $out('bad_request', false);
        }

        return $out('bad_request', false);
    }
}
