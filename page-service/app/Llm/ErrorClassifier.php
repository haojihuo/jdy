<?php

namespace App\Llm;

/**
 * 把各家的报错归成 LlmException 的几类（探查文档 §5.3、§5.4）。
 * 三家报错的样子不一样：Kimi、千问看 HTTP 状态码 + error.type / error.code；智谱常常回 400，真正的错误号写在回答里（error.code = "1211"）。
 * 这些规则是照文档和现有代码定的，探查时一个都没真遇到过；认不出来的 4xx 按「我们自己写错了」算（不换、不重试），5xx 按一时的故障算。
 */
final class ErrorClassifier
{
    /** 智谱：账户、密钥、型号的问题 */
    private const ZHIPU_REFUSED = ['1000', '1001', '1002', '1003', '1004', '1110', '1111', '1112', '1113', '1120', '1211', '1220', '1221', '1222', '1304', '1308', '1309'];

    private const ZHIPU_RATE = ['1302', '1303', '1305'];

    private const ZHIPU_FILTER = ['1300', '1301'];

    private const ZHIPU_TRANSIENT = ['500', '1200', '1230', '1234'];

    /**
     * @param  string  $body  回答的开头一段（出错时不是流，是一段 JSON）
     * @return array{kind: string, code: string, message: string}
     */
    public static function classify(string $style, int $status, string $body): array
    {
        $json = json_decode($body, true);
        $error = is_array($json) ? ($json['error'] ?? $json) : [];
        $error = is_array($error) ? $error : [];
        $code = (string) ($error['code'] ?? '');
        $type = (string) ($error['type'] ?? '');
        $message = trim((string) ($error['message'] ?? $error['msg'] ?? ''));
        if ($message === '') {
            $message = mb_substr(trim($body), 0, 200);
        }
        // 有的厂商报「密钥不对」时会把密钥（或者它的一截）带在报错里：这段话要进日志和调用记录，先抹掉
        $message = preg_replace(
            ['/\b(sk-|Bearer\s+)[A-Za-z0-9._\-]{6,}/i', '/\b[A-Fa-f0-9]{32}\.[A-Za-z0-9]{8,}\b/'],
            ['$1***', '***'],
            $message
        ) ?? $message;
        $tag = $code !== '' ? $code : $type;
        $hay = strtolower($code.' '.$type);

        $kind = match (true) {
            $style === 'zhipu' && in_array($code, self::ZHIPU_REFUSED, true) => LlmException::REFUSED,
            $style === 'zhipu' && in_array($code, self::ZHIPU_RATE, true) => LlmException::RATE_LIMIT,
            $style === 'zhipu' && in_array($code, self::ZHIPU_FILTER, true) => LlmException::CONTENT_FILTER,
            $style === 'zhipu' && in_array($code, self::ZHIPU_TRANSIENT, true) => LlmException::TRANSIENT,
            // 欠费、没开通、额度用完：三家各有各的叫法
            str_contains($hay, 'exceeded_current_quota') || str_contains($hay, 'arrearage') || str_contains($hay, 'unpurchased')
                || str_contains($hay, 'insufficient_quota') || str_contains($hay, 'insufficient_balance') => LlmException::REFUSED,
            $status === 401 || $status === 403 => LlmException::REFUSED,
            $status === 404 || str_contains($hay, 'model_not_found') || str_contains($hay, 'resource_not_found') => LlmException::REFUSED,
            str_contains($hay, 'content_filter') || str_contains($hay, 'data_inspection') || str_contains($hay, 'datainspection') => LlmException::CONTENT_FILTER,
            str_contains($hay, 'engine_overloaded') || str_contains($hay, 'overloaded') => LlmException::TRANSIENT,
            $status === 429 => LlmException::RATE_LIMIT,
            $status >= 500 => LlmException::TRANSIENT,
            default => LlmException::BAD_REQUEST,
        };

        return ['kind' => $kind, 'code' => mb_substr($tag, 0, 64), 'message' => mb_substr($message, 0, 300)];
    }
}
