<?php

namespace Jdy2\LogClient;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * jdy2 日志中心小客户端（契约 product/22 D2；接口说明 product/admin-handoff/W1-ingest接口.md）。
 *
 * 用法（宿主是 Laravel 服务，composer 用 path 仓库引 ../packages/jdy-log-client，见包内 README 段落在交接单里）：
 *   LogClient::audit(['side' => 'platform', 'company_id' => 12, 'actor_user_id' => 900, 'module' => 'customer',
 *                     'action' => 'customer.view_detail', 'target_type' => 'company', 'target_id' => '12', 'result' => 'success']);
 *   LogClient::auditRequest($request, ['module' => 'customer', 'action' => 'customer.view_detail', 'target_id' => '12']);
 *   LogClient::event([...]); LogClient::security([...]); LogClient::login([...]);
 *
 * 只写本地 outbox（一次 INSERT），不发网络请求；永不抛异常，返回 false 表示这条没记下（已写 warning 日志）。
 * 投递：命令 jdy-log:flush（每分钟），按 source_id 幂等，失败退避重投；log-service 拒收的单条直接丢弃（记 warning）。
 * 脱敏在这里先做一遍（与 log-service 同规则）：diff / detail 里的口令类键名、文本里的手机号、Bearer 令牌。
 */
final class LogClient
{
    public const KINDS = ['login', 'audit', 'event', 'security'];

    /** @param array<string, mixed> $fields */
    public static function audit(array $fields): bool
    {
        return self::record('audit', $fields);
    }

    /** @param array<string, mixed> $fields */
    public static function event(array $fields): bool
    {
        return self::record('event', $fields);
    }

    /** @param array<string, mixed> $fields */
    public static function security(array $fields): bool
    {
        return self::record('security', $fields);
    }

    /** @param array<string, mixed> $fields  可以传原始账号 account（这里只留掩码和 HMAC，原值不落盘） */
    public static function login(array $fields): bool
    {
        return self::record('login', $fields);
    }

    /**
     * 网关转发来的请求上记一条审计：操作人取 X-User-Id / X-Company-Id，平台端（X-Platform-Admin: 1）默认 side=platform，
     * 再带上 IP、UA、request_id、method、路径。$fields 里给了的优先。
     *
     * @param  array<string, mixed>  $fields
     */
    public static function auditRequest(Request $request, array $fields): bool
    {
        try {
            $ctx = [
                'actor_user_id' => ((int) $request->headers->get('X-User-Id', 0)) ?: null,
                'actor_company_id' => ((int) $request->headers->get('X-Company-Id', 0)) ?: null,
                'side' => $request->headers->get('X-Platform-Admin') === '1' ? 'platform' : 'tenant',
                'ip' => self::clientIp($request),
                'ua' => (string) $request->userAgent(),
                'method' => $request->getMethod(),
                'route' => '/'.ltrim($request->path(), '/'),
                'request_id' => self::requestId($request),
            ];
            if (! isset($fields['result'])) {
                $ctx['result'] = 'success';
            }

            return self::record('audit', $fields + array_filter($ctx, static fn ($v) => $v !== null && $v !== ''));
        } catch (Throwable $e) {
            self::warn('jdy_log.audit_request_failed', $e);

            return false;
        }
    }

    /** @param array<string, mixed> $fields */
    public static function record(string $kind, array $fields): bool
    {
        try {
            if (! (bool) config('jdy_log.enabled', true) || ! in_array($kind, self::KINDS, true)) {
                return false;
            }

            return app(Outbox::class)->push(self::build($kind, $fields));
        } catch (Throwable $e) {
            self::warn('jdy_log.record_failed', $e);

            return false;
        }
    }

    /**
     * 组装一条 ingest 记录（公开给测试和网关以外的自定义投递用）。
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    public static function build(string $kind, array $fields): array
    {
        unset($fields['kind'], $fields['source']);
        $rec = ['kind' => $kind];
        $sid = isset($fields['source_id']) && is_scalar($fields['source_id']) ? (string) $fields['source_id'] : '';
        $rec['source_id'] = preg_match('/^[A-Za-z0-9._:@\/-]{1,128}$/', $sid) ? $sid : 'c-'.strtolower((string) Str::ulid());
        unset($fields['source_id']);
        $rec['at'] = isset($fields['at']) && $fields['at'] !== '' ? $fields['at'] : CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.v\Z');
        unset($fields['at']);
        if (! isset($fields['request_id']) && app()->bound('request')) {
            $rid = self::requestId(app('request'));
            if ($rid !== null) {
                $rec['request_id'] = $rid;
            }
        }

        if ($kind === 'login' && isset($fields['account']) && is_scalar($fields['account'])) {
            $raw = (string) $fields['account'];
            $fields['account_masked'] = Sanitizer::maskAccount($raw);
            $key = (string) config('jdy_log.hash_key', '');
            if ($key !== '') {
                $fields['account_hash'] = Sanitizer::accountHash($raw, $key);
            }
        }
        unset($fields['account']);

        foreach ($fields as $k => $v) {
            if (! is_string($k)) {
                continue;
            }
            if ($k === 'diff' || $k === 'detail') {
                $rec[$k] = Sanitizer::structure(is_array($v) ? $v : ['value' => $v]);
            } elseif (Sanitizer::isSecretKey($k)) {
                continue; // 顶层出现口令类字段：整个丢掉
            } elseif (is_string($v)) {
                $rec[$k] = Sanitizer::text($v, 255);
            } elseif (is_int($v) || is_float($v) || is_bool($v) || $v === null) {
                $rec[$k] = $v;
            }
        }

        return $rec;
    }

    public static function requestId(Request $request): ?string
    {
        $rid = (string) $request->headers->get('X-Request-Id', '');

        return preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $rid) ? $rid : null;
    }

    /** 网关转发时真实客户端 IP 在 X-Real-IP / X-Forwarded-For 第一个；都没有用直连地址 */
    public static function clientIp(Request $request): ?string
    {
        foreach ([(string) $request->headers->get('X-Real-IP', ''), trim(explode(',', (string) $request->headers->get('X-Forwarded-For', ''))[0])] as $ip) {
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                return $ip;
            }
        }

        return $request->ip();
    }

    /** X-Service-Name：配置优先，否则 APP_NAME 去掉 jdy2- 前缀 */
    public static function serviceName(): string
    {
        $name = strtolower(trim((string) config('jdy_log.service', '')));
        if ($name === '') {
            $name = strtolower((string) config('app.name', 'app'));
            $name = (string) preg_replace('/^jdy2[-_]/', '', $name);
        }
        $name = trim((string) preg_replace('/[^a-z0-9._-]+/', '-', $name), '-');

        return preg_match('/^[a-z0-9][a-z0-9._-]{1,47}$/', $name) ? $name : 'unknown-service';
    }

    private static function warn(string $msg, Throwable $e): void
    {
        try {
            Log::warning($msg, ['error' => (new \ReflectionClass($e))->getShortName(), 'message' => mb_substr($e->getMessage(), 0, 200)]);
        } catch (Throwable) {
            // 连日志都写不了就算了：绝不影响业务请求
        }
    }
}
