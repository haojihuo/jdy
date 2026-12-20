<?php

namespace App\Modules\Core\Services;

use Illuminate\Http\Client\Response;

/**
 * 通知没发出去时：给运维看得懂的原因 + 要不要再试。
 *   内容 / 参数被拒收（400、405、413、422）：再发多少次都一样，立即记失败；
 *   其余（连不上、超时、5xx、限流、口令或地址没配好）：可能恢复，按退避时间再试。
 * 原因里带上 HTTP 状态和对方的错误码；不带地址、口令和对方返回的详细报错。
 */
final class NotifyFailure
{
    private const REASONS = [
        'invalid_link' => '链接格式不对（必须是以 / 开头的站内地址）',
        'title_and_content_required' => '标题或正文是空的',
        'invalid_user_id' => '没有指定收件人',
        'invalid_company_id' => '企业编号不对',
        'invalid_json' => '请求内容不是有效格式',
        'invalid_idempotency_key' => '去重编号太长',
        'token_required' => '服务间口令不对',
        'not_configured' => '对方没有配置服务间口令',
        'not_found' => '接口地址不对，或请求绕了公网',
        'method_not_allowed' => '请求方式不对',
        'insert_failed' => '写入收件箱失败',
    ];

    private const PERMANENT = [400, 405, 413, 422];

    /** @return array{0: false, 1: string, 2: bool} [false, 原因, 是否再试] */
    public static function fromResponse(string $target, Response $res): array
    {
        $status = $res->status();
        $body = $res->json();
        $raw = is_array($body) ? ($body['error'] ?? $body['code'] ?? '') : '';
        $code = is_scalar($raw) && preg_match('/^[\w.\-]{1,64}$/', (string) $raw) ? (string) $raw : '';
        $why = self::REASONS[$code] ?? match (true) {
            $status === 401 || $status === 403 => '没有访问权限',
            $status === 404 => '接口地址不对',
            $status === 408 || $status === 504 => '处理超时',
            $status === 429 => '请求太频繁',
            $status >= 500 => '对方服务出错',
            default => '对方不接受这条内容',
        };

        return [false, $target.($status >= 500 ? '暂时不可用：' : '没有接收：').$why.'（HTTP '.$status.($code !== '' ? ' '.$code : '').'）', ! in_array($status, self::PERMANENT, true)];
    }

    /** @return array{0: false, 1: string, 2: bool} */
    public static function unreachable(string $target): array
    {
        return [false, '连不上'.$target.'（超时或服务没有启动）', true];
    }
}
