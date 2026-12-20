<?php

namespace App\Sync;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * 源表一行 → 一条 ingest 记录（字段见 product/admin-handoff/W1-ingest接口.md）。返回 null = 这一行不进日志中心（游标照样前进）。
 * 记录统一再过一遍 RecordNormalizer + Sanitizer（D4），这里不必自己脱敏，但也**不主动带正文 / 个人字段**：
 * 白名单里本来就没选那些列；before / after / detail 这类结构进 diff，入库时按键名打码、≤8KB。
 * source_id = 「表名:主键」（租户表是「库.表:主键」），同一行重复汇聚由 ingest_keys 去重。
 */
final class Mappers
{
    // ---------------- 操作审计 → audit_logs ----------------

    /** billing / market / partner(pt) 的标准 audit 表：actor_user_id, actor_company_id, action, target_type, target_id, [reason], before, after, ip */
    public static function auditStd(array $r, SourceDef $d): ?array
    {
        $module = (string) ($d->spec['module'] ?? 'misc');
        $actorCid = self::int($r['actor_company_id'] ?? null);
        $side = $actorCid !== null && $actorCid === self::platformCid() ? 'platform' : ($actorCid === null ? 'system' : 'tenant');
        $targetType = self::str($r['target_type'] ?? null);
        $targetId = self::str($r['target_id'] ?? null);
        $company = self::companyFromTarget($targetType, $targetId) ?? ($side === 'tenant' ? $actorCid : null);

        return self::audit($r, $d, [
            'side' => $side,
            'company_id' => $company,
            'actor_user_id' => self::int($r['actor_user_id'] ?? null),
            'actor_company_id' => $actorCid,
            'module' => $module,
            'action' => self::action($module, $r['action'] ?? null),
            'target_type' => $targetType,
            'target_id' => $targetId,
            'reason' => self::str($r['reason'] ?? null),
            'level' => $side === 'platform' ? 3 : 1,
            'diff' => self::diff(['before' => $r['before'] ?? null, 'after' => $r['after'] ?? null]),
            'ip' => self::ip($r['ip'] ?? null),
        ]);
    }

    /** partner pf_audit_logs：平台的流程 / 配置定义变更（actor_id，没有企业） */
    public static function auditPf(array $r, SourceDef $d): ?array
    {
        $module = (string) ($d->spec['module'] ?? 'partner_flow');

        return self::audit($r, $d, [
            'side' => 'platform',
            'actor_user_id' => self::int($r['actor_id'] ?? null),
            'actor_company_id' => self::platformCid(),
            'module' => $module,
            'action' => self::action($module, $r['action'] ?? null),
            'target_type' => self::str($r['target_type'] ?? null),
            'target_id' => self::str($r['target_id'] ?? null),
            'level' => 3,
            'diff' => self::diff(['before' => $r['before'] ?? null, 'after' => $r['after'] ?? null]),
            'ip' => self::ip($r['ip'] ?? null),
        ]);
    }

    /** partner pd_audit_logs：平台员工查看伙伴会话等敏感读（ref_type / ref_id / note） */
    public static function auditPd(array $r, SourceDef $d): ?array
    {
        $module = (string) ($d->spec['module'] ?? 'partner_coop');

        return self::audit($r, $d, [
            'side' => 'platform',
            'actor_user_id' => self::int($r['actor_user_id'] ?? null),
            'actor_company_id' => self::platformCid(),
            'module' => $module,
            'action' => self::action($module, $r['action'] ?? null),
            'target_type' => self::str($r['ref_type'] ?? null),
            'target_id' => self::str($r['ref_id'] ?? null),
            'reason' => self::str($r['note'] ?? null),
            'level' => 2,
            'ip' => self::ip($r['ip'] ?? null),
        ]);
    }

    /** partner dlg_audit_logs：伙伴员工代客户操作（网关 Jdy2DelegationGuard 逐条记；网关 Tap 不重复记委托请求） */
    public static function auditDelegate(array $r, SourceDef $d): ?array
    {
        $method = strtoupper((string) ($r['method'] ?? ''));
        $status = self::int($r['status'] ?? null);

        return self::audit($r, $d, [
            'side' => 'delegate',
            'request_id' => self::str($r['request_id'] ?? null),
            'company_id' => self::int($r['company_id'] ?? null),
            'actor_user_id' => self::int($r['real_user_id'] ?? null),
            'acting_as' => 'delegation:'.(self::int($r['delegation_id'] ?? null) ?? 0).(isset($r['mode']) ? ':'.$r['mode'] : ''),
            'module' => 'delegate',
            'action' => 'delegate.'.(in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true) ? strtolower($method) : 'request'),
            'target_type' => self::str($r['object_type'] ?? null),
            'target_id' => self::str($r['object_id'] ?? null),
            'method' => $method !== '' ? $method : null,
            'route' => self::str($r['route'] ?? null),
            'status' => $status,
            'result' => $status === null || $status < 400 ? 'success' : ($status === 401 || $status === 403 ? 'denied' : 'fail'),
            'duration_ms' => self::int($r['duration_ms'] ?? null),
            'ip' => self::ip($r['ip'] ?? null),
            'ua' => self::str($r['ua'] ?? null),
        ]);
    }

    /** datafactory df_data_factory_audit_logs：tenant_id = 企业，detail_json 进 diff */
    public static function auditDataFactory(array $r, SourceDef $d): ?array
    {
        $detail = self::decode($r['detail_json'] ?? null);
        $diff = ['app_id' => self::int($r['app_id'] ?? null)];
        if ($detail !== null) {
            $diff['detail'] = $detail;
        }

        return self::audit($r, $d, [
            'side' => 'tenant',
            'company_id' => self::int($r['tenant_id'] ?? null),
            'actor_user_id' => self::int($r['operator_id'] ?? null),
            'actor_company_id' => self::int($r['tenant_id'] ?? null),
            'module' => 'datafactory',
            'action' => self::action('datafactory', $r['action'] ?? null),
            'target_type' => self::str($r['entity_type'] ?? null),
            'target_id' => self::str($r['entity_id'] ?? null),
            'diff' => $diff,
            'ip' => self::ip($r['request_ip'] ?? null),
        ]);
    }

    /** company company_status_logs：平台改企业状态（停用 / 恢复…） */
    public static function auditCompanyStatus(array $r, SourceDef $d): ?array
    {
        $op = self::int($r['operator_id'] ?? null);
        $cid = self::int($r['company_id'] ?? null);
        $reason = trim(implode(' ', array_filter([self::str($r['reason_type'] ?? null), self::str($r['reason'] ?? null)])));

        return self::audit($r, $d, [
            'side' => $op ? 'platform' : 'system',
            'company_id' => $cid,
            'actor_user_id' => $op ?: null,
            'actor_company_id' => $op ? self::platformCid() : null,
            'actor_name' => self::str($r['operator_name'] ?? null),
            'module' => 'company',
            'action' => 'company.status_change',
            'target_type' => 'company',
            'target_id' => $cid !== null ? (string) $cid : null,
            'reason' => $reason !== '' ? $reason : null,
            'level' => 3,
            'diff' => ['from_status' => $r['from_status'] ?? null, 'to_status' => $r['to_status'] ?? null],
        ]);
    }

    /** company company_subscription_change_logs：套餐 / 到期变更 */
    public static function auditCompanySubscription(array $r, SourceDef $d): ?array
    {
        $op = self::int($r['operator_user_id'] ?? null);
        $cid = self::int($r['company_id'] ?? null);
        $diff = [];
        foreach (['subscription_id', 'from_plan_id', 'to_plan_id', 'from_expires_at', 'to_expires_at', 'from_status', 'to_status'] as $k) {
            if (array_key_exists($k, $r) && $r[$k] !== null) {
                $diff[$k] = $r[$k];
            }
        }

        return self::audit($r, $d, [
            'side' => $op ? 'platform' : 'system',
            'company_id' => $cid,
            'actor_user_id' => $op ?: null,
            'actor_company_id' => $op ? self::platformCid() : null,
            'module' => 'company',
            'action' => self::action('company.subscription', $r['action'] ?? null),
            'target_type' => 'company',
            'target_id' => $cid !== null ? (string) $cid : null,
            'reason' => self::str($r['remark'] ?? null),
            'level' => 3,
            'diff' => $diff,
        ]);
    }

    // ---------------- 业务事件 → event_index ----------------

    public static function eventAiUsage(array $r, SourceDef $d): ?array
    {
        $summary = sprintf('scene=%s model=%s tokens=%s points=%s', $r['scene'] ?? '-', $r['model'] ?? '-', $r['total_tokens'] ?? 0, isset($r['points']) ? rtrim(rtrim((string) $r['points'], '0'), '.') : '0');

        return self::event($r, $d, [
            'type' => 'ai.usage',
            'company_id' => self::int($r['company_id'] ?? null),
            'user_id' => self::int($r['user_id'] ?? null),
            'ref_service' => 'ai',
            'summary' => $summary,
            'qty' => self::int($r['total_tokens'] ?? null),
        ]);
    }

    public static function eventBillingUsage(array $r, SourceDef $d): ?array
    {
        $micros = is_numeric($r['overage_micros'] ?? null) ? (int) $r['overage_micros'] : 0;
        $summary = sprintf('%s qty=%s overage=%s service=%s', $r['meter_key'] ?? '-', $r['qty'] ?? 0, $r['overage_qty'] ?? 0, $r['service'] ?? '-');

        return self::event($r, $d, [
            'type' => 'billing.usage',
            'company_id' => self::int($r['company_id'] ?? null),
            'user_id' => self::int($r['user_id'] ?? null),
            'ref_service' => 'billing',
            'summary' => $summary,
            'qty' => is_numeric($r['qty'] ?? null) ? (int) $r['qty'] : null,
            // 超额费用：微元 → 分
            'amount' => $micros !== 0 ? intdiv($micros, 10000) : null,
        ]);
    }

    /** 租户库 system_N_approval_actions：审批动作（库名 jdy2_company_<企业>、表名 system_<系统>） */
    public static function eventApproval(array $r, SourceDef $d): ?array
    {
        $action = strtolower((string) ($r['action'] ?? ''));
        if ($action === '' || in_array($action, (array) ($d->spec['skip_actions'] ?? []), true)) {
            return null;
        }

        return self::event($r, $d, [
            'type' => 'approval.'.self::slug($action, 40),
            'company_id' => self::int($d->ctx['company_id'] ?? null),
            'user_id' => self::int($r['actor_id'] ?? null) ?: null,
            'ref_service' => 'workflow',
            'summary' => sprintf('system=%s instance=%s task=%s', $d->ctx['system_id'] ?? '-', $r['instance_id'] ?? '-', $r['task_id'] ?? '-'),
        ]);
    }

    /** installer installer_task_logs：只要开始 / 结束和告警以上；企业从 installer_tasks 查（lookup） */
    public static function eventInstaller(array $r, SourceDef $d, array $lookup = []): ?array
    {
        $step = strtolower((string) ($r['step'] ?? ''));
        $level = strtolower((string) ($r['level'] ?? ''));
        $important = in_array($level, (array) ($d->spec['levels'] ?? []), true);
        if (! $important && ! in_array($step, (array) ($d->spec['steps'] ?? []), true)) {
            return null;
        }
        $task = $lookup[(string) ($r['task_id'] ?? '')] ?? [];

        return self::event($r, $d, [
            'type' => 'installer.'.($important ? 'error' : self::slug($step, 40)),
            'company_id' => self::int($task['company_id'] ?? null),
            'ref_service' => 'installer',
            'ref_table' => 'installer_tasks',
            'ref_id' => isset($r['task_id']) ? (string) $r['task_id'] : null,
            'summary' => sprintf('task=%s kind=%s step=%s level=%s', $r['task_id'] ?? '-', $task['kind'] ?? '-', $step ?: '-', $level ?: '-'),
        ]);
    }

    /** market mkt_events：市场 / 安装 / 授权事件（只取类型和状态，payload 不读） */
    public static function eventMarket(array $r, SourceDef $d): ?array
    {
        $type = self::slug(strtolower((string) ($r['type'] ?? 'event')), 56);

        return self::event($r, $d, [
            'type' => 'market.'.$type,
            'at' => self::at($r['occurred_at'] ?? null, $d->tz) ?? self::at($r['created_at'] ?? null, $d->tz),
            'ref_service' => 'market',
            'summary' => sprintf('%s status=%s source=%s', $r['type'] ?? '-', $r['status'] ?? '-', $r['source'] ?? '-'),
        ]);
    }

    /** partner pr_click_daily：推广点击日汇总（day 那天 00:00 北京时间） */
    public static function eventPromoClicks(array $r, SourceDef $d): ?array
    {
        return self::event($r, $d, [
            'type' => 'promo.click_daily',
            'ref_service' => 'partner',
            'summary' => sprintf('code=%s subject=%s s=%s uniq_ips=%s', $r['code_id'] ?? '-', $r['subject_id'] ?? '-', $r['s'] ?? '-', $r['uniq_ips'] ?? 0),
            'qty' => self::int($r['clicks'] ?? null),
        ]);
    }

    /** 消息中心 taskmessagesendrecord：站内信发送（标题 / 正文不读） */
    public static function eventSiteMessage(array $r, SourceDef $d): ?array
    {
        // jdy2-admin: FD4 安全修复：租户库里的行以库名定企业（行里的 cid 不能把它算到别的企业头上）；平台库才用行里的 cid
        $cid = self::int($d->ctx['company_id'] ?? null) ?? self::int($r['cid'] ?? null);

        return self::event($r, $d, [
            'type' => 'message.site_send',
            'company_id' => $cid,
            'user_id' => self::int($r['adminid'] ?? null),
            'ref_service' => 'crontab',
            'summary' => 'msgtype='.(self::str($r['msgtype'] ?? null) ?? '-'),
        ]);
    }

    // ---------------- 公共 ----------------

    /** @param array<string, mixed> $f */
    private static function audit(array $r, SourceDef $d, array $f): ?array
    {
        $at = self::at($r[$d->timeCol] ?? null, $d->tz);
        if ($at === null) {
            return null;
        }

        return array_filter($f + [
            'kind' => 'audit',
            'source_id' => self::sourceId($r, $d),
            'at' => $at,
            'result' => 'success',
        ], static fn ($v) => $v !== null && $v !== [] && $v !== '');
    }

    /** @param array<string, mixed> $f */
    private static function event(array $r, SourceDef $d, array $f): ?array
    {
        $at = $f['at'] ?? self::at($r[$d->timeCol] ?? null, $d->tz);
        if ($at === null) {
            return null;
        }
        unset($f['at']);

        return array_filter($f + [
            'kind' => 'event',
            'source_id' => self::sourceId($r, $d),
            'at' => $at,
            'ref_table' => $d->table,
            'ref_id' => (string) ($r[$d->idCol] ?? ''),
        ], static fn ($v) => $v !== null && $v !== '');
    }

    private static function sourceId(array $r, SourceDef $d): string
    {
        return $d->refPrefix().':'.($r[$d->idCol] ?? '');
    }

    /** 源服务写的墙上时间（按来源 tz）→ 带时区的 ISO8601 */
    public static function at(mixed $v, string $tz): ?string
    {
        if (! is_string($v) || trim($v) === '' || str_starts_with($v, '0000-00-00')) {
            return null;
        }
        try {
            return CarbonImmutable::parse($v, $tz)->format('Y-m-d\TH:i:s.vP');
        } catch (Throwable) {
            return null;
        }
    }

    private static function platformCid(): int
    {
        return (int) config('logsync.platform_company_id', 1);
    }

    private static function companyFromTarget(?string $type, ?string $id): ?int
    {
        if ($type === null || $id === null || ! ctype_digit($id)) {
            return null;
        }

        return in_array(strtolower($type), ['company', 'tenant', 'customer', 'enterprise'], true) ? (int) $id : null;
    }

    private static function action(string $module, mixed $action): string
    {
        $a = trim((string) $action);
        if ($a === '') {
            return $module.'.unknown';
        }

        return str_contains($a, '.') ? $a : $module.'.'.$a;
    }

    /** @param array<string, mixed> $parts */
    private static function diff(array $parts): ?array
    {
        $out = [];
        foreach ($parts as $k => $v) {
            $v = self::decode($v);
            if ($v !== null) {
                $out[$k] = $v;
            }
        }

        return $out === [] ? null : $out;
    }

    private static function decode(mixed $v): mixed
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (is_string($v)) {
            $j = json_decode($v, true);

            return json_last_error() === JSON_ERROR_NONE ? $j : $v;
        }

        return $v;
    }

    private static function int(mixed $v): ?int
    {
        if ($v === null || $v === '' || is_bool($v) || ! is_numeric($v) || (int) $v < 0) {
            return null;
        }

        return (int) $v;
    }

    private static function str(mixed $v): ?string
    {
        if ($v === null || is_array($v) || is_object($v)) {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' ? null : $s;
    }

    private static function ip(mixed $v): ?string
    {
        $s = self::str($v);
        if ($s === null) {
            return null;
        }
        // 有的表把 X-Forwarded-For 整串存了：取第一个
        $s = trim(explode(',', $s)[0]);

        return filter_var($s, FILTER_VALIDATE_IP) !== false ? $s : null;
    }

    private static function slug(string $s, int $max): string
    {
        $s = (string) preg_replace('/[^a-z0-9_.-]+/', '_', strtolower($s));
        $s = trim($s, '._-');

        return $s === '' ? 'unknown' : substr($s, 0, $max);
    }
}
