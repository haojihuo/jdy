<?php

namespace App\Jdy2\CustomerStats;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * jdy2 overlay 新增文件（W3 客户统计）：参数解析与统一返回，口径按 product/admin-handoff/C0-customer-stats契约.md §1。
 *
 * company_ids：逗号串（company_ids=1,2）；数组（company_ids[]=1）也认。十进制正整数、去重、保持请求顺序；
 * 空 / 非数字 / 0 / 负数 → 422 VALIDATION_FAILED；去重后超过上限（jdy2_customer_stats.max_ids，缺省 200）→ 422 TOO_MANY_IDS。
 * 成功：{code:'OK', message:'ok', data:{service, schema_version, generated_at, ...}}；失败：{code, message, data:null}。
 * 时间一律北京时间 ISO 8601（+08:00）；容量一律 MB 两位小数。
 */
final class StatsApi
{
    public const SCHEMA_VERSION = 1;

    public const TZ = 'Asia/Shanghai';

    /** @return list<int>|JsonResponse */
    public static function companyIds(Request $request): array|JsonResponse
    {
        $raw = $request->query('company_ids', $request->input('company_ids'));
        $parts = is_array($raw) ? $raw : explode(',', (string) $raw);
        $ids = [];
        foreach ($parts as $p) {
            if (is_array($p)) {
                return self::error('VALIDATION_FAILED', 'company_ids 只能是正整数', 422);
            }
            $p = trim((string) $p);
            if ($p === '' && count($parts) > 1) {
                return self::error('VALIDATION_FAILED', 'company_ids 只能是正整数', 422);
            }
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
            'data' => ['service' => $service, 'schema_version' => self::SCHEMA_VERSION, 'generated_at' => Carbon::now()->setTimezone(self::TZ)->toIso8601String()] + $data,
        ], 200, [], JSON_UNESCAPED_UNICODE);
    }

    /**
     * 批量接口外壳：companies 以企业号字符串为键（每个请求的企业都有条目），errors 记部分失败。
     *
     * @param  array<int, array<string, mixed>>  $byCompany
     * @param  array<int, string>  $errors
     */
    public static function batch(string $service, array $byCompany, array $errors = []): JsonResponse
    {
        $companies = [];
        foreach ($byCompany as $cid => $row) {
            $companies[(string) $cid] = $row;
        }
        $err = [];
        foreach ($errors as $cid => $code) {
            $err[(string) $cid] = $code;
        }

        return self::ok($service, ['companies' => (object) $companies, 'errors' => (object) $err]);
    }

    /**
     * 只读定义外壳；超过 2 MB → 413 DEFINITION_TOO_LARGE。
     *
     * @param  array<string, mixed>  $extra
     */
    public static function definition(string $service, int $companyId, string $kind, string|int $id, ?string $name, mixed $updatedAt, mixed $definition, array $extra = []): JsonResponse
    {
        $data = [
            'company_id' => $companyId,
            'kind' => $kind,
            'id' => (string) $id,
            'name' => $name,
            'updated_at' => self::iso($updatedAt),
            'readonly' => true,
        ] + $extra + ['definition' => $definition];
        $size = strlen((string) json_encode($data, JSON_UNESCAPED_UNICODE));
        if ($size > (int) config('jdy2_customer_stats.definition_max_bytes', 2 * 1024 * 1024)) {
            return self::error('DEFINITION_TOO_LARGE', '定义超过 2 MB，暂不支持在线查看', 413);
        }

        return self::ok($service, $data);
    }

    public static function error(string $code, string $message, int $status): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message, 'data' => null], $status, [], JSON_UNESCAPED_UNICODE);
    }

    /** 库里的时间（按本服务 app.timezone 存）→ 北京时间 ISO 8601；空 → null */
    public static function iso(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        try {
            $c = $v instanceof \DateTimeInterface ? Carbon::instance($v) : Carbon::parse((string) $v, (string) config('app.timezone', 'UTC'));

            return $c->setTimezone(self::TZ)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }

    /** 字节 → MB（两位小数）；null 保持 null */
    public static function mb(int|float|null $bytes): ?float
    {
        return $bytes === null ? null : round(((float) $bytes) / 1048576, 2);
    }

    /**
     * 递归把疑似密钥 / 连接串的键打码：password / secret / token / passwd / pwd / credential / api_key·access_key 等 / dsn / connection_string 等。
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

        // 不按「键名就是 key / 以 _key 结尾」打码：表单字段的 key、form_key 是定义本身（C0 §3.3 fields[].key），打掉就看不懂了
        return (bool) preg_match('/(pass(word|wd)?|pwd|secret|token|credential|private_?key|access_?key|api_?key|app_?key|sign_?key|encrypt|dsn|conn(ection)?_?str(ing)?|jdbc)/', $k);
    }
}
