<?php

namespace App\Modules\Delegation\Services;

use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 数据维护委托的变更账本（P5 §3.6）与回滚。
 *
 * 写入：网关在每个委托写请求「转发之前」POST 前镜像（拿不到 id 就拒绝这次写，fail-closed），成功后 PUT 后镜像。
 * 回滚：按实例分组，取该实例在所选范围内「最早一条的前镜像」为目标、「最晚一条的后镜像」为当前应有状态：
 *   - 最早是新增 → 撤销新增（软删），最晚的后镜像 updated_at 对不上 = 委托之后又被别人改过 → 跳过；
 *   - 最晚是删除 → 恢复软删（状态还原成删除前），若更早还有修改，恢复后的回退无法做版本校验 → 记 PARTIAL；
 *   - 其余 → 用最早的前镜像回退一版，带「最晚后镜像的 updated_at」做并发校验，对不上跳过（不覆盖别人后来的修改）。
 * XB2（RB2 P2-4）：同一实例多条账本时先核对账本链是否连续——每条的后镜像 updated_at 必须等于下一条的前镜像 updated_at。
 *   不等 = 伙伴两次修改之间客户（或别人）改过这条记录，按第一次修改前的前镜像回退会把客户的修改一起抹掉 → 整组跳过
 *   （CHANGED_BETWEEN，人工处理）；缺 updated_at 无法核对 → 跳过（CHAIN_UNVERIFIABLE）。「先改后删」与纯修改两条路径都受这条约束。
 * 回滚只能逆序整体做，所以结果按实例给出，每条账本都写 rollback_result。
 */
class DataChanges
{
    public function __construct(private readonly Upstream $up) {}

    /** @param array<string, mixed> $in 网关 POST 的体 */
    public function record(object $d, array $in): int
    {
        $requestId = mb_substr((string) ($in['request_id'] ?? ''), 0, 64);
        if ($requestId !== '') {
            $existing = DB::table('dlg_data_changes')->where('request_id', $requestId)->value('id');
            if ($existing !== null) {
                return (int) $existing;
            }
        }
        $op = (string) ($in['op'] ?? '');
        if (! in_array($op, ['create', 'update', 'delete'], true)) {
            throw PartnerException::validation(['op' => ['只能是 create / update / delete']]);
        }

        return (int) DB::table('dlg_data_changes')->insertGetId([
            'delegation_id' => (int) $d->id,
            'request_id' => $requestId !== '' ? $requestId : null,
            'user_id' => (int) ($in['user_id'] ?? 0),
            'company_id' => (int) $d->customer_company_id,
            'system_id' => (int) ($in['system_id'] ?? 0),
            'column_id' => (int) ($in['column_id'] ?? 0),
            'definition_id' => (int) ($in['definition_id'] ?? 0),
            'instance_id' => isset($in['instance_id']) && $in['instance_id'] !== null ? mb_substr((string) $in['instance_id'], 0, 32) : null,
            'op' => $op,
            'status' => 'pending',
            'before_json' => isset($in['before']) && is_array($in['before']) ? json_encode($in['before'], JSON_UNESCAPED_UNICODE) : null,
            'batch_id' => isset($in['batch_id']) && $in['batch_id'] !== '' ? mb_substr((string) $in['batch_id'], 0, 64) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @param array<string, mixed> $in */
    public function finish(int $id, array $in): void
    {
        $status = (string) ($in['status'] ?? '');
        if (! in_array($status, ['applied', 'failed'], true)) {
            throw PartnerException::validation(['status' => ['只能是 applied / failed']]);
        }
        $row = ['status' => $status, 'http_status' => (int) ($in['http_status'] ?? 0) ?: null, 'updated_at' => now()];
        if (isset($in['after']) && is_array($in['after'])) {
            $row['after_json'] = json_encode($in['after'], JSON_UNESCAPED_UNICODE);
        }
        if (! empty($in['instance_id'])) {
            $row['instance_id'] = mb_substr((string) $in['instance_id'], 0, 32);
        }
        DB::table('dlg_data_changes')->where('id', $id)->update($row);
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    public function list(int $delegationId, ?string $batchId, int $page, int $size): array
    {
        $q = DB::table('dlg_data_changes')->where('delegation_id', $delegationId)->where('status', '!=', 'failed');
        if ($batchId !== null && $batchId !== '') {
            $q->where('batch_id', $batchId);
        }
        $total = (clone $q)->count();
        $rows = $q->orderByDesc('id')->forPage($page, $size)->get();

        return ['items' => $rows->map(fn ($r) => $this->shape($r))->all(), 'total' => $total];
    }

    /**
     * @param  array{ids?: list<int>, batch_id?: string, all?: bool}  $sel
     * @return array{ok:int, skipped: list<array{id:int, reason:string}>, failed: list<array{id:int, reason:string}>}
     */
    public function rollback(object $d, array $sel, int $operatorId): array
    {
        $q = DB::table('dlg_data_changes')->where('delegation_id', (int) $d->id)->where('status', 'applied')->whereNull('rolled_back_at');
        if (! empty($sel['ids'])) {
            $q->whereIn('id', array_map('intval', (array) $sel['ids']));
        } elseif (! empty($sel['batch_id'])) {
            $q->where('batch_id', (string) $sel['batch_id']);
        } elseif (empty($sel['all'])) {
            throw PartnerException::validation(['ids' => ['请指定要回滚的记录、批次或全部']]);
        }
        $rows = $q->orderBy('id')->get();
        $groups = [];
        foreach ($rows as $r) {
            if ($r->instance_id === null || $r->instance_id === '') {
                $this->mark([(int) $r->id], 'SKIPPED:NO_INSTANCE', $operatorId);

                continue;
            }
            $groups[$r->definition_id.':'.$r->instance_id][] = $r;
        }

        $res = ['ok' => 0, 'skipped' => [], 'failed' => []];
        // 越晚的实例越先处理（逆序）
        foreach (array_reverse($groups) as $list) {
            $ids = array_map(static fn ($r) => (int) $r->id, $list);
            $first = $list[0];
            $last = $list[count($list) - 1];
            $broken = self::chainBroken($list);
            [$result, $reason] = $broken !== null ? ['skipped', $broken] : $this->revertOne($d, $first, $last, count($list) > 1);
            $this->mark($ids, $result === 'ok' ? 'OK' : strtoupper($result).':'.$reason, $operatorId);
            foreach ($ids as $id) {
                if ($result === 'ok') {
                    $res['ok']++;
                } elseif ($result === 'skipped') {
                    $res['skipped'][] = ['id' => $id, 'reason' => $reason];
                } else {
                    $res['failed'][] = ['id' => $id, 'reason' => $reason];
                }
            }
        }

        return $res;
    }

    /**
     * 账本链是否连续（XB2，RB2 P2-4）：返回 null = 连续；否则跳过原因。
     *
     * @param  list<object>  $list  同一实例、按 id 升序
     */
    private static function chainBroken(array $list): ?string
    {
        for ($i = 0; $i < count($list) - 1; $i++) {
            $a = (string) (self::payload($list[$i]->after_json)['updated_at'] ?? '');
            $b = (string) (self::payload($list[$i + 1]->before_json)['updated_at'] ?? '');
            if ($a === '' || $b === '') {
                return 'CHAIN_UNVERIFIABLE';
            }
            if ($a !== $b) {
                return 'CHANGED_BETWEEN';
            }
        }

        return null;
    }

    /** @return array{0: string, 1: string} [ok|skipped|failed, reason] */
    private function revertOne(object $d, object $first, object $last, bool $multiple): array
    {
        $base = ['company_id' => (int) $d->customer_company_id, 'system_id' => (int) $first->system_id, 'definition_id' => (int) $first->definition_id];
        $after = self::payload($last->after_json);
        $before = self::payload($first->before_json);
        $id = (string) $first->instance_id;
        try {
            if ($first->op === 'create') {
                if ($last->op === 'delete') {
                    return ['ok', ''];
                }
                $expect = (string) ($after['updated_at'] ?? '');

                return $this->item($this->forms($d, 'soft-delete', $base + ['instance_ids' => [$id], 'expect_updated_at' => $expect !== '' ? [$id => $expect] : null]));
            }
            if ($last->op === 'delete') {
                $lastBefore = self::payload($last->before_json);
                $status = (string) ($lastBefore['status'] ?? 'submitted');
                $body = $base + ['instance_ids' => [$id], 'statuses' => [$id => in_array($status, ['draft', 'submitted'], true) ? $status : 'submitted']];
                // W3 / W4（F §5 第 20 条）：先改后删 → forms 恢复删除后按第一次修改前的前镜像回写（restore 的 revert 参数，
                // 回写失败时 forms 回 PARTIAL_RESTORED_ONLY）。参数进回滚票据，forms 以票据为准
                if ($multiple && $first->op === 'update' && $before !== []) {
                    $body['revert'] = [$id => [
                        'values' => (array) ($before['root_values'] ?? $before['values'] ?? []),
                        'subform_values' => isset($before['subform_values']) && is_array($before['subform_values']) ? $before['subform_values'] : null,
                    ]];
                }
                $r = $this->item($this->forms($d, 'restore', $body));
                if ($r[0] === 'ok' && $multiple && $first->op !== 'delete' && ! isset($body['revert'])) {
                    return ['skipped', 'PARTIAL_RESTORED_ONLY'];
                }

                return $r;
            }
            // update（可能有多次）：回到最早的前镜像
            $expect = (string) ($after['updated_at'] ?? '');
            if ($expect === '' || $before === []) {
                return ['skipped', 'NO_IMAGE'];
            }

            return $this->item($this->forms($d, 'revert', $base + [
                'instance_id' => $id,
                'values' => (array) ($before['root_values'] ?? $before['values'] ?? []),
                'subform_values' => isset($before['subform_values']) && is_array($before['subform_values']) ? $before['subform_values'] : null,
                'expect_updated_at' => $expect,
            ]));
        } catch (PartnerException $e) {
            return ['failed', $e->errorCode];
        } catch (Throwable $e) {
            return ['failed', 'ERROR'];
        }
    }

    /**
     * 调 forms 回滚口：先把这次要做的事（企业、表单、实例、回退值）存成一次性票据，只把票据原文随请求发出。
     * forms 拿票据回 partner 兑换，参数一律以票据为准（X2 / R1 P1-5：forms 原来信请求体里的 company_id）。
     * 请求体里仍带原参数，只给日志和旧版本对照用，forms 不再采信。
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function forms(object $d, string $action, array $body): array
    {
        $ticket = self::issueTicket($d, $action, $body);

        return $this->up->forms($action, $body + ['ticket' => $ticket]);
    }

    /** @param array<string, mixed> $payload */
    public static function issueTicket(object $d, string $action, array $payload): string
    {
        $ticket = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $payload['company_id'] = (int) $d->customer_company_id;
        DB::table('dlg_rollback_tickets')->insert([
            'ticket_hash' => hash('sha256', $ticket), 'delegation_id' => (int) $d->id, 'company_id' => (int) $d->customer_company_id,
            'action' => $action, 'payload_json' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'expires_at' => Clock::now()->addSeconds((int) config('delegation.rollback_ticket_ttl', 120))->format('Y-m-d H:i:s'),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $ticket;
    }

    /**
     * forms 兑换票据：一次性（条件更新 used_at）、未过期、动作一致才给参数；否则 null。
     *
     * @return array<string, mixed>|null
     */
    public static function redeemTicket(string $ticket, string $action): ?array
    {
        if ($ticket === '' || strlen($ticket) > 128) {
            return null;
        }
        $row = DB::table('dlg_rollback_tickets')->where('ticket_hash', hash('sha256', $ticket))->first();
        if ($row === null || $row->used_at !== null || (string) $row->action !== $action
            || Clock::now()->greaterThan(\Carbon\CarbonImmutable::parse((string) $row->expires_at, Clock::TZ))) {
            return null;
        }
        $n = DB::table('dlg_rollback_tickets')->where('id', $row->id)->whereNull('used_at')->update(['used_at' => now(), 'updated_at' => now()]);
        if ($n === 0) {
            return null;
        }
        $payload = Clock::decode($row->payload_json);
        // 企业号以票据行为准（生成时取自委托单的 customer_company_id）
        $payload['company_id'] = (int) $row->company_id;

        return $payload + ['delegation_id' => (int) $row->delegation_id];
    }

    /** @return array{0: string, 1: string} */
    private function item(array $data): array
    {
        $it = (array) (($data['items'] ?? [])[0] ?? []);
        $result = (string) ($it['result'] ?? 'failed');

        return [in_array($result, ['ok', 'skipped', 'failed'], true) ? $result : 'failed', (string) ($it['reason'] ?? '')];
    }

    /** @param list<int> $ids */
    private function mark(array $ids, string $result, int $operatorId): void
    {
        DB::table('dlg_data_changes')->whereIn('id', $ids)->update([
            'rolled_back_at' => str_starts_with($result, 'OK') ? now() : null,
            'rollback_result' => mb_substr($result, 0, 64), 'rolled_back_by' => $operatorId, 'updated_at' => now(),
        ]);
    }

    /** 网关存的是 forms detail 的原样响应：可能直接是对象，也可能包在 data 里 */
    public static function payload(?string $json): array
    {
        $v = Clock::decode($json);
        if (isset($v['data']) && is_array($v['data']) && ! isset($v['root_values'])) {
            return $v['data'];
        }

        return $v;
    }

    private function shape(object $r): array
    {
        return [
            'id' => (int) $r->id, 'batch_id' => $r->batch_id, 'user_id' => (int) $r->user_id, 'op' => (string) $r->op,
            'system_id' => (int) $r->system_id, 'column_id' => (int) $r->column_id, 'definition_id' => (int) $r->definition_id,
            'instance_id' => $r->instance_id, 'before' => $r->before_json !== null ? self::payload($r->before_json) : null,
            'after' => $r->after_json !== null ? self::payload($r->after_json) : null, 'status' => (string) $r->status,
            'created_at' => $r->created_at, 'rolled_back_at' => $r->rolled_back_at, 'rollback_result' => $r->rollback_result,
        ];
    }
}
