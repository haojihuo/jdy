<?php

namespace App\CustomerStats;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * W3 客户统计（product/22 §1 W3）新增文件：参数解析与统一返回，按 product/admin-handoff/C0-customer-stats契约.md §1。
 *
 * company_ids：逗号串（company_ids=1,2）或数组（company_ids[]=1）都认；十进制正整数、去重、保持请求顺序；
 *   空 / 非数字 / 0 / 负数 → 422 VALIDATION_FAILED；去重后超过 200（jdy2_customer_stats.max_ids）→ 422 TOO_MANY_IDS。
 * 成功 {code:'OK', message:'ok', data:{service, schema_version, generated_at, ...}}；失败 {code, message, data:null}。
 * 时间一律北京时间 ISO 8601（+08:00）；容量 MB 两位小数。
 */
final class StatsApi
{
    public const SCHEMA_VERSION = 1;

    public const TZ = 'Asia/Shanghai';

    /** @return list<int>|JsonResponse */
    public static function companyIds(Request $request): array|JsonResponse
    {
        $raw = $request->query('company_ids');
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);
        $ids = [];
        foreach ($parts as $p) {
            if (is_array($p)) {
                return self::error('VALIDATION_FAILED', 'company_ids 只能是正整数', 422);
            }
            $p = trim((string) $p);
            if ($p === '') {
                continue;
            }
            if (! ctype_digit($p) || strlen($p) > 18 || (int) $p <= 0) {
                return self::error('VALIDATION_FAILED', 'company_ids 只能是正整数', 422);
            }
            $ids[(int) $p] = true;
        }
        if ($ids === []) {
            return self::error('VALIDATION_FAILED', 'company_ids 必填', 422);
        }
        $max = max(1, (int) config('jdy2_customer_stats.max_ids', 200));
        if (count($ids) > $max) {
            return self::error('TOO_MANY_IDS', 'company_ids 最多 '.$max.' 个', 422);
        }

        return array_keys($ids);
    }

    /** @param array<string, mixed> $data */
    public static function ok(string $service, array $data): JsonResponse
    {
        return response()->json([
            'code' => 'OK',
            'message' => 'ok',
            'data' => ['service' => $service, 'schema_version' => self::SCHEMA_VERSION, 'generated_at' => self::now()] + $data,
        ], 200, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * 批量外壳：data.companies 以企业号字符串为键，请求了的企业每家都有条目。
     *
     * @param  array<int, array<string, mixed>>  $byCompany
     * @param  array<int, string>  $errors
     */
    public static function batch(string $service, array $byCompany, array $errors = []): JsonResponse
    {
        $companies = new \stdClass;
        foreach ($byCompany as $cid => $row) {
            $companies->{(string) $cid} = (object) $row;
        }
        $err = new \stdClass;
        foreach ($errors as $cid => $code) {
            $err->{(string) $cid} = $code;
        }

        return self::ok($service, ['companies' => $companies, 'errors' => $err]);
    }

    /** 依赖库连不上等：整体 503，不带 SQL / 路径 */
    public static function guard(string $service, callable $fn): JsonResponse
    {
        try {
            return $fn();
        } catch (Throwable $e) {
            Log::warning('customer_stats.unavailable', ['service' => $service, 'error' => class_basename($e)]);

            return self::error('STATS_UNAVAILABLE', '统计暂不可用', 503);
        }
    }

    public static function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status, [], JSON_UNESCAPED_UNICODE);
    }

    public static function now(): string
    {
        return Carbon::now()->setTimezone(self::TZ)->toIso8601String();
    }

    /** 库里的时间（按应用时区存）→ 北京时间 ISO 8601 */
    public static function iso(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            return Carbon::parse((string) $v)->setTimezone(self::TZ)->toIso8601String();
        } catch (Throwable) {
            return null;
        }
    }

    public static function mb(int|float $bytes): float
    {
        return round(((float) $bytes) / 1048576, 2);
    }

    /**
     * 递归把疑似密钥的键打码（定义里不该有，但防御一层）：password / secret / token / passwd / pwd / access_key / private_key / api_key / app_key 等。
     *
     * @param  mixed  $value
     * @return mixed
     */
    public static function maskSecrets($value)
    {
        if (! is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $k => $v) {
            if (is_string($k) && self::isSecretKey($k)) {
                $out[$k] = ($v === null || $v === '') ? $v : '***';

                continue;
            }
            $out[$k] = self::maskSecrets($v);
        }

        return $out;
    }

    public static function isSecretKey(string $key): bool
    {
        $k = strtolower(str_replace(['-', ' '], '_', $key));

        // 不按「以 key 结尾」打码：字段标识 key / form_key / source_key 不是密钥，打了反而看不懂定义
        return (bool) preg_match('/(pass(word|wd)?|pwd|secret|token|credential|private_?key|access_?key|api_?key|app_?key|sign_?key|encrypt)/', $k);
    }

    /** 文本里去掉 URL 查询串与疑似 token（长随机串、Bearer、key=value 形式的口令） */
    public static function scrubText(string $s): string
    {
        $s = (string) preg_replace('#(https?://[^\s"\'?<>]+)\?[^\s"\'<>]*#i', '$1', $s);
        $s = (string) preg_replace('/\b(Bearer)\s+[A-Za-z0-9._\-]+/i', '$1 ***', $s);
        $s = (string) preg_replace('/((?:pass(?:word|wd)?|pwd|secret|token|api_?key|app_?key|access_?key)\s*["\']?\s*[:=]\s*["\']?)[^"\'\s,;}]+/i', '$1***', $s);

        return (string) preg_replace('/\b[A-Za-z0-9_\-]{32,}\b/', '***', $s);
    }
}
