<?php

namespace App\Ops;

use App\Support\CustopsException;
use App\Support\SelfReview;
use App\Support\Times;
use Illuminate\Support\Facades\DB;

/**
 * 运维单 cs_ops_requests：发起 → 复核 → 执行 → 结果（Y2；A2 §3.4 C7，契约 24 F2 / F4）。
 *   发起：校验参数并冻结（params）、记现状（before）；同一企业同一动作只允许一张待审（409 OPS_PENDING_EXISTS）。
 *   复核通过：另一位员工（按 staff_id，兼容 user_id；403 TWO_PERSON_REQUIRED）→ 立即用冻结参数调原服务执行 → 成功 / 失败写回单子 → 通知客户。
 *   拒绝（必须写原因）/ 撤回（只有提交人）/ 过期（pending_ttl_hours）。
 *   结果未知（下游超时 / 5xx）：复核人可「重试执行」，幂等键相同（cs-ops-<id>），不会重复执行。
 * 对外形状：X4 ReviewChange（通用双审组件直接渲染）；业务字段放 meta。
 */
final class OpsRequestService
{
    public function __construct(private readonly OpsDownstream $down, private readonly OpsNotifier $notifier)
    {
    }

    /** 企业是否在客户中心（快照里有），且不是平台企业 */
    public function assertCustomer(int $companyId): object
    {
        $row = DB::table('cs_customer_snapshot')->where('company_id', $companyId)->first();
        if ($row === null) {
            throw new CustopsException('CUSTOMER_NOT_FOUND', '客户不存在', 404);
        }
        if (in_array($companyId, (array) config('custops.platform_company_ids', [1]), true)) {
            throw new CustopsException('OPS_PLATFORM_COMPANY', '平台企业不能在客户中心做运维动作', 422);
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $identity OpsIdentity::resolve()
     * @return array<string, mixed> ReviewChange
     */
    public function submit(int $companyId, string $action, array $params, string $reason, array $identity, bool $twoFa): array
    {
        $snap = $this->assertCustomer($companyId);
        $def = OpsActions::def($action);
        $level = OpsActions::level($action, $params);
        $before = $this->before($companyId, $action, $params, $snap);
        if (isset($before['system_name'])) { // jdy2-close: name —— 单子标题、站内信要写清是哪个系统
            $params['system_name'] = $before['system_name'];
            $params['system_id'] = $before['system_id'];
        }
        $now = Times::now();

        $id = DB::transaction(function () use ($companyId, $action, $def, $level, $params, $before, $reason, $identity, $twoFa, $now): int {
            if (in_array($action, OpsActions::TRASH, true)) { // jdy2-close: one per trash —— 按这一条留底判重，同一家企业的别的留底不受影响
                $busy = DB::table('cs_ops_requests')->where('company_id', $companyId)->whereIn('action', OpsActions::TRASH)
                    ->where(static fn ($q) => $q->where('status', 'executing')->orWhere(static fn ($w) => $w->where('status', 'pending')->where('expires_at', '>', Times::db($now))))
                    ->lockForUpdate()->get(['params']);
                foreach ($busy as $b) {
                    if ((int) (json_decode((string) $b->params, true)['trash_id'] ?? 0) === (int) $params['trash_id']) {
                        throw new CustopsException('OPS_PENDING_EXISTS', '这个系统已有一张找回或延长的单子在走，请先处理它', 409);
                    }
                }
            }
            $dup = DB::table('cs_ops_requests')->where('company_id', $companyId)->where('action', $action)->where('status', 'pending')
                ->where('expires_at', '>', Times::db($now))->lockForUpdate()->exists();
            $dup = $dup && ! in_array($action, OpsActions::TRASH, true); // jdy2-close: skip company dup
            if ($dup) {
                throw new CustopsException('OPS_PENDING_EXISTS', '这家企业已有一张「'.$def['label'].'」待复核，请先处理它', 409);
            }

            return (int) DB::table('cs_ops_requests')->insertGetId([
                'company_id' => $companyId, 'action' => $action, 'level' => $level, 'perm' => $def['perm'],
                'params' => json_encode($params, JSON_UNESCAPED_UNICODE), 'before' => json_encode($before, JSON_UNESCAPED_UNICODE),
                'reason' => mb_substr($reason, 0, 500), 'status' => 'pending',
                'submitted_by_user' => (int) $identity['user_id'], 'submitted_by_staff' => $identity['staff_id'], 'submit_2fa' => $twoFa,
                'submitted_at' => Times::db($now), 'expires_at' => Times::db($now->addHours((int) config('custops_ops.pending_ttl_hours', 72))),
                'notify' => $def['notify'], 'notify_status' => 'none',
                'created_at' => Times::db($now), 'updated_at' => Times::db($now),
            ]);
        });

        return $this->find($id, $identity);
    }

    /**
     * 复核通过并执行。返回 [ReviewChange, 执行后的行]。
     *
     * @return array{0: array<string, mixed>, 1: object}
     */
    public function approve(int $companyId, int $id, string $note, array $identity, bool $twoFa, ?string $requestId): array
    {
        $now = Times::now();
        DB::transaction(function () use ($companyId, $id, $note, $identity, $twoFa, $now): void {
            $r = $this->lockPending($companyId, $id);
            $this->assertNotSelf($r, $identity, '不能复核自己发起的运维单，请另一位员工复核');
            DB::table('cs_ops_requests')->where('id', $id)->update([
                'status' => 'executing', 'reviewed_by_user' => (int) $identity['user_id'], 'reviewed_by_staff' => $identity['staff_id'],
                'review_2fa' => $twoFa, 'reviewed_at' => Times::db($now), 'review_note' => $note === '' ? null : mb_substr($note, 0, 500),
                'updated_at' => Times::db($now),
            ]);
        });
        $row = $this->execute($id, $requestId);

        return [$this->find($id, $identity), $row];
    }

    /** 结果未知时重试执行（复核人或其他非提交人；同一幂等键） */
    public function retry(int $companyId, int $id, array $identity, ?string $requestId): array
    {
        DB::transaction(function () use ($companyId, $id, $identity): void {
            $r = DB::table('cs_ops_requests')->where('id', $id)->where('company_id', $companyId)->lockForUpdate()->first();
            if ($r === null) {
                throw new CustopsException('CHANGE_NOT_FOUND', '运维单不存在', 404);
            }
            $stuck = $r->status === 'executing' && Times::parse((string) $r->updated_at)?->lt(Times::now()->subMinutes(10));
            if (! (($r->status === 'failed' && (bool) $r->outcome_unknown) || $stuck)) {
                throw new CustopsException('OPS_NOT_RETRYABLE', '只有「结果未知」的运维单可以重试；明确失败的请重新发起', 409);
            }
            $this->assertNotSelf($r, $identity, '不能由发起人重试执行，请复核人处理');
            DB::table('cs_ops_requests')->where('id', $id)->update(['status' => 'executing', 'updated_at' => Times::db(Times::now())]);
        });
        $row = $this->execute($id, $requestId);

        return [$this->find($id, $identity), $row];
    }

    public function reject(int $companyId, int $id, string $reason, array $identity): array
    {
        if (trim($reason) === '') {
            throw new CustopsException('REASON_REQUIRED', '请写明拒绝原因', 422, ['errors' => ['reason' => ['请写明拒绝原因']]]);
        }
        DB::transaction(function () use ($companyId, $id, $reason, $identity): void {
            $r = $this->lockPending($companyId, $id);
            $this->assertNotSelf($r, $identity, '不能复核自己发起的运维单；不想要了请撤回');
            DB::table('cs_ops_requests')->where('id', $id)->update([
                'status' => 'rejected', 'reviewed_by_user' => (int) $identity['user_id'], 'reviewed_by_staff' => $identity['staff_id'],
                'reviewed_at' => Times::db(Times::now()), 'review_note' => mb_substr(trim($reason), 0, 500), 'updated_at' => Times::db(Times::now()),
            ]);
        });

        return $this->find($id, $identity);
    }

    public function withdraw(int $companyId, int $id, string $reason, array $identity): array
    {
        DB::transaction(function () use ($companyId, $id, $reason, $identity): void {
            $r = $this->lockPending($companyId, $id);
            if (! OpsIdentity::samePerson($r->submitted_by_staff === null ? null : (int) $r->submitted_by_staff, (int) $r->submitted_by_user,
                $identity['staff_id'], (int) $identity['user_id'])) {
                throw new CustopsException('NOT_REQUESTER', '只有发起人可以撤回', 403);
            }
            DB::table('cs_ops_requests')->where('id', $id)->update(['status' => 'withdrawn', 'reviewed_at' => Times::db(Times::now()),
                'review_note' => trim($reason) === '' ? null : mb_substr(trim($reason), 0, 500), 'updated_at' => Times::db(Times::now())]);
        });

        return $this->find($id, $identity);
    }

    /** companyId 为 null = 不限企业（审单接口路径里没有企业号） */
    public function row(?int $companyId, int $id): object
    {
        $r = DB::table('cs_ops_requests')->where('id', $id)->when($companyId !== null, fn ($q) => $q->where('company_id', $companyId))->first();
        if ($r === null) {
            throw new CustopsException('CHANGE_NOT_FOUND', '运维单不存在', 404);
        }

        return $r;
    }

    public function find(int $id, array $viewer): array
    {
        $r = DB::table('cs_ops_requests')->where('id', $id)->first();
        if ($r === null) {
            throw new CustopsException('CHANGE_NOT_FOUND', '运维单不存在', 404);
        }

        return $this->present($r, $viewer);
    }

    /**
     * X4 §1：status = pending | history | all；companyId 为 null = 全平台（运维待办）。
     *
     * @return array{items: list<array<string, mixed>>, pending_count: int}
     */
    public function list(?int $companyId, array $viewer, string $status, int $limit): array
    {
        $this->expireStale();
        $q = DB::table('cs_ops_requests');
        if ($companyId !== null) {
            $q->where('company_id', $companyId);
        }
        $pending = (clone $q)->where('status', 'pending')->count();
        if ($status === 'pending') {
            $q->where('status', 'pending');
        } elseif ($status === 'history') {
            $q->where('status', '!=', 'pending');
        }
        $items = $q->orderByDesc('id')->limit($limit)->get()->map(fn ($r) => $this->present($r, $viewer))->all();

        return ['items' => $items, 'pending_count' => $pending];
    }

    /** 过期的待审单批量标 expired（列表时顺手做） */
    public function expireStale(): void
    {
        DB::table('cs_ops_requests')->where('status', 'pending')->where('expires_at', '<=', Times::db(Times::now()))
            ->update(['status' => 'expired', 'updated_at' => Times::db(Times::now())]);
    }

    /**
     * 用冻结参数执行一次（调用方已把状态置为 executing）。
     */
    public function execute(int $id, ?string $requestId): object
    {
        $r = DB::table('cs_ops_requests')->where('id', $id)->first();
        $p = (array) json_decode((string) $r->params, true);
        $cid = (int) $r->company_id;
        $idem = 'cs-ops-'.$id;
        $common = ['reason' => (string) $r->reason, 'op_key' => $idem, 'operator_user_id' => (int) $r->reviewed_by_user,
            'operator_staff_id' => $r->reviewed_by_staff === null ? null : (int) $r->reviewed_by_staff,
            'submitter_user_id' => (int) $r->submitted_by_user, 'ops_request_id' => $id];

        $no = $r->action === 'recover-system' ? app(TrashLicense::class)->refusal($cid, (int) ($p['system_id'] ?? 0)) : null; // jdy2-close: license again —— 等复核的这段时间可能刚退了款
        if ($no !== null) {
            $res = ['ok' => false, 'code' => $no[0], 'message' => $no[1], 'data' => null, 'unknown' => false];
        } else        if ($r->action === 'reset-admin') {
            $n = $this->notifier->send($cid, '【平台通知】企业超管密码重置入口',
                '平台已按贵企业的申请（运维单 #'.$id.'）发送超管密码重置入口：请打开登录页的「忘记密码」，用超管本人绑定的手机号接收验证码后设置新密码。'
                .'平台不会设置、也不会索要任何密码；如果不是贵企业发起的申请，请忽略并联系平台客服。',
                (string) config('custops_ops.notify.reset_link', '/login/reset-pwd'), 'cs-ops-reset-'.$id, 'urgent');
            $res = match ($n['status']) {
                'sent' => ['ok' => true, 'code' => 'OK', 'message' => '', 'data' => ['sent' => true], 'unknown' => false],
                'skipped' => ['ok' => false, 'code' => 'NOTIFY_NOT_CONFIGURED', 'message' => '站内信通道未接入，没有发出', 'data' => null, 'unknown' => false],
                default => ['ok' => false, 'code' => 'NOTIFY_FAILED', 'message' => '站内信没发出去（'.$n['error'].'）', 'data' => null, 'unknown' => $n['error'] === 'UNREACHABLE'],
            };
        } else {
            [$svc, $rel, $body] = match ($r->action) {
                'suspend' => ['company', '/companies/'.$cid.'/suspend', $common + ['reason_type' => $p['reason_type'] ?? 'other']],
                'resume' => ['company', '/companies/'.$cid.'/restore', $common],
                'freeze', 'unfreeze' => ['billing', '/'.$cid.'/freeze', $common + ['frozen' => $r->action === 'freeze', 'scope' => $p['scope'] ?? 'all']],
                'extend' => ['billing', '/'.$cid.'/extend', $common + ['days' => (int) $p['days'], 'kind' => 'EXTEND']],
                'gift' => match ($p['kind'] ?? '') {
                    'days' => ['billing', '/'.$cid.'/extend', $common + ['days' => (int) $p['days'], 'kind' => 'GIFT_DAYS']],
                    'pack' => ['billing', '/'.$cid.'/grant', $common + ['pack_code' => (string) $p['pack_code'], 'valid_days' => $p['valid_days'] ?? null]],
                    default => ['billing', '/'.$cid.'/grant', $common + ['meter' => (string) $p['meter'], 'qty' => (int) $p['qty'], 'valid_days' => (int) ($p['valid_days'] ?? 365)]],
                },
                'change-edition' => ['billing', '/'.$cid.'/edition', $common + ['edition_code' => (string) $p['edition_code'], 'expires_at' => $p['expires_at'] ?? null, 'cycle' => $p['cycle'] ?? null]],
                'release-extend' => ['billing_release', '/companies/'.$cid.'/extend', $common + ['days' => (int) $p['days']]],
                'release-force' => ['billing_release', '/companies/'.$cid.'/force', $common + ['codes' => (array) $p['codes']]],
                'release-pause', 'release-unpause', 'release-restore' => ['billing_release', '/companies/'.$cid.'/'.substr((string) $r->action, 8), $common],
                'revoke-partner' => ['partner', '/delegations/'.(int) $p['delegation_id'].'/terminate', $common + ['company_id' => $cid]],
                'recover-system' => ['company', '/companies/'.$cid.'/system-trash/'.(int) $p['trash_id'].'/recover', $common],
                'extend-system-trash' => ['company', '/companies/'.$cid.'/system-trash/'.(int) $p['trash_id'].'/extend', $common + ['months' => (int) $p['months']]],
            };
            $res = $this->down->call($svc, 'POST', $rel, $body, $idem, $requestId);
        }

        $now = Times::db(Times::now());
        $upd = ['attempts' => (int) $r->attempts + 1, 'executed_at' => $now, 'updated_at' => $now];
        if ($res['ok']) {
            $upd += ['status' => 'succeeded', 'result' => json_encode($this->compact($res['data']), JSON_UNESCAPED_UNICODE), 'error_code' => null, 'error_message' => null,
                'outcome_unknown' => false, 'notify_status' => (bool) $r->notify ? 'pending' : 'none', 'notify_next_at' => (bool) $r->notify ? $now : null];
        } else {
            $upd += ['status' => 'failed', 'error_code' => mb_substr($res['code'], 0, 64), 'error_message' => mb_substr($res['message'] !== '' ? $res['message'] : '执行失败', 0, 500),
                'outcome_unknown' => (bool) $res['unknown']];
        }
        DB::table('cs_ops_requests')->where('id', $id)->update($upd);
        if ($res['ok'] && (bool) $r->notify) {
            $this->notifyOne($id);
        }

        return DB::table('cs_ops_requests')->where('id', $id)->first();
    }

    /** 发一张单子的客户通知（执行成功后立即调一次；失败的由 custops:ops-notify 重试） */
    public function notifyOne(int $id): string
    {
        $r = DB::table('cs_ops_requests')->where('id', $id)->first();
        if ($r === null || ! in_array($r->notify_status, ['pending', 'failed'], true)) {
            return (string) ($r->notify_status ?? 'none');
        }
        [$title, $content] = $this->message($r);
        $n = $this->notifier->send((int) $r->company_id, $title, $content, '', 'cs-ops-notify-'.$id);
        $tries = (int) $r->notify_attempts + 1;
        $final = $n['status'] === 'failed' && $tries >= (int) config('custops_ops.notify.max_tries', 5);
        DB::table('cs_ops_requests')->where('id', $id)->update([
            'notify_status' => $n['status'] === 'failed' && ! $final ? 'failed' : ($n['status'] === 'failed' ? 'failed_final' : $n['status']),
            'notify_attempts' => $tries, 'notify_error' => $n['error'] === null ? null : mb_substr($n['error'], 0, 200),
            'notify_next_at' => $n['status'] === 'failed' && ! $final ? Times::db(Times::now()->addMinutes([1, 5, 15, 60][min($tries - 1, 3)])) : null,
            'updated_at' => Times::db(Times::now()),
        ]);

        return $n['status'];
    }

    /** custops:ops-notify：补发到点的失败通知 */
    public function dispatchNotifications(int $limit = 100): array
    {
        $stats = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $ids = DB::table('cs_ops_requests')->whereIn('notify_status', ['pending', 'failed'])->where('notify_next_at', '<=', Times::db(Times::now()))
            ->orderBy('id')->limit($limit)->pluck('id');
        foreach ($ids as $id) {
            $s = $this->notifyOne((int) $id);
            $stats[$s === 'sent' ? 'sent' : ($s === 'skipped' ? 'skipped' : 'failed')]++;
        }

        return $stats;
    }

    /** @return array{0: string, 1: string} 站内信标题与正文：只写动作和结果，不写内部原因与员工信息 */
    private function message(object $r): array
    {
        $p = (array) json_decode((string) $r->params, true);
        $res = (array) json_decode((string) ($r->result ?? 'null'), true);
        $tail = '（平台运维单 #'.$r->id.'）如有疑问请联系平台客服。';
        $types = ['violation' => '违反平台规则', 'overdue' => '欠费', 'other' => '平台运营需要'];
        $scope = ['auto_deduct' => '钱包自动扣费', 'overage' => '超额续用', 'all' => '钱包自动扣费与超额续用'];
        $exp = isset($res['expires_at']) && is_string($res['expires_at']) ? '，新的到期时间：'.mb_substr($res['expires_at'], 0, 10) : '';

        return match ($r->action) {
            'suspend' => ['【平台通知】企业已被暂停使用', '因'.($types[$p['reason_type'] ?? 'other'] ?? '平台运营需要').'，平台已暂停贵企业的使用，成员暂时无法登录。'.$tail],
            'resume' => ['【平台通知】企业已恢复使用', '平台已恢复贵企业的正常使用，成员可以重新登录。'.$tail],
            'freeze' => ['【平台通知】企业计费已冻结', '平台已冻结贵企业的'.($scope[$p['scope'] ?? 'all'] ?? '').'。'.$tail],
            'unfreeze' => ['【平台通知】企业计费已解冻', '平台已恢复贵企业的'.($scope[$p['scope'] ?? 'all'] ?? '').'。'.$tail],
            'extend' => ['【平台通知】订阅已延期', '平台已为贵企业的订阅延期 '.(int) ($p['days'] ?? 0).' 天'.$exp.'。'.$tail],
            'gift' => ['【平台通知】平台赠送已到账', '平台已向贵企业赠送：'.OpsActions::describe('gift', $p).$exp.'。'.$tail],
            'change-edition' => ['【平台通知】企业版本已调整', '平台已将贵企业的版本调整为 '.($p['edition_code'] ?? '').$exp.'。'.$tail],
            'revoke-partner' => ['【平台通知】服务商委托已终止', '平台已终止贵企业的一张服务商委托（委托单 '.(string) ($res['no'] ?? '#'.(int) ($p['delegation_id'] ?? 0)).'），该服务商不再能协助操作贵企业。'.$tail],
            'recover-system' => ['【平台通知】已删除的系统已找回', '平台已为贵企业找回系统「'.($p['system_name'] ?? '').'」。它现在是「已关闭」，请到系统设置里筛选「已关闭」，点「恢复」后使用。'.$tail],
            default => ['【平台通知】平台操作', OpsActions::describe((string) $r->action, $p).'。'.$tail],
        };
    }

    /**
     * 发起时的现状（给复核人看 diff）：企业状态、版本、到期来自快照；冻结标记、委托单状态问下游（拿不到就留空，不挡发起）。
     * 撤销服务商授权：委托单必须属于这家企业且还没终止，否则 422。
     */
    private function before(int $companyId, string $action, array $params, object $snap): array
    {
        $b = ['company_status' => $snap->company_status, 'edition_code' => $snap->edition_code, 'expires_at' => Times::iso($snap->expires_at),
            'sub_status' => $snap->sub_status];
        if (in_array($action, ['freeze', 'unfreeze'], true)) {
            $s = $this->down->call('billing', 'GET', '/'.$companyId.'/state', [], null, null, 3);
            if ($s['ok'] && is_array($s['data'])) {
                $b['auto_deduct_frozen'] = (bool) ($s['data']['auto_deduct_frozen'] ?? false);
                $b['overage_suspended'] = (bool) ($s['data']['overage_suspended'] ?? false);
            }
        }
        if (self::isRelease($action)) {
            // 发起时就看得到现状；没有到期记录的直接说清楚，不等批准后才失败
            $d = $this->down->call('billing_release', 'GET', '/cases', ['company_id' => $companyId], null, null, 5);
            if (! $d['ok']) {
                throw new CustopsException('OPS_DOWNSTREAM_UNAVAILABLE', '查不到这家企业的到期记录（'.$d['message'].'），稍后再试', 503);
            }
            $case = collect((array) ($d['data']['items'] ?? []))->first(static fn ($c): bool => is_array($c) && in_array($c['status'] ?? null, ['BUFFER', 'KEPT'], true));
            if ($case === null) {
                throw new CustopsException('RELEASE_STATE', '这家企业没有正在进行的到期记录', 409);
            }
            $b['release_status'] = $case['status'] === 'BUFFER' ? '缓冲中' : '已停用，数据保留中';
            $b['release_last_on'] = Times::parse((string) ($case['next_on'] ?? ''))?->subDay()->format('Y-m-d');
        }
        if (in_array($action, OpsActions::TRASH, true)) { // jdy2-close: before
            $t = $this->down->call('company', 'GET', '/companies/'.$companyId.'/system-trash/'.(int) $params['trash_id'], [], null, null, 5);
            if (! $t['ok']) {
                throw $t['http'] === 404
                    ? new CustopsException('SYSTEM_TRASH_NOT_FOUND', '没有找到这条留底记录', 422)
                    : new CustopsException('OPS_DOWNSTREAM_UNAVAILABLE', '暂时查不到这条留底，稍后再试', 503);
            }
            if (($t['data']['status'] ?? null) !== 'KEPT') {
                throw new CustopsException('SYSTEM_TRASH_STATE', '这个系统不在留底中，不能找回或延长', 409);
            }
            $b['system_name'] = (string) $t['data']['name'];
            $b['system_id'] = (int) ($t['data']['system_id'] ?? 0);
            if ($action === 'recover-system' && ($no = app(TrashLicense::class)->refusal($companyId, $b['system_id'])) !== null) {
                throw new CustopsException($no[0], $no[1], $no[2]);
            }
            $b['trash_expires_at'] = $t['data']['expires_at'] ?? null;
            $b['trash_deleted_at'] = $t['data']['deleted_at'] ?? null;
        }
        if ($action === 'revoke-partner') {
            $d = $this->down->call('partner', 'GET', '/companies/'.$companyId.'/delegations', [], null, null, 5);
            if (! $d['ok']) {
                throw new CustopsException('OPS_DOWNSTREAM_UNAVAILABLE', '查不到这家企业的服务商委托（'.$d['message'].'），稍后再试', 503);
            }
            $hit = collect((array) ($d['data']['items'] ?? []))->firstWhere('id', (int) $params['delegation_id']);
            if (! is_array($hit)) {
                throw new CustopsException('OPS_DELEGATION_NOT_FOUND', '这家企业没有这张进行中的委托单', 422);
            }
            $b['delegation_status'] = $hit['status'] ?? null;
            $b['delegation_no'] = $hit['no'] ?? null;
            $b['partner_name'] = $hit['partner_name'] ?? null;
        }

        return $b;
    }

    private function lockPending(int $companyId, int $id): object
    {
        $r = DB::table('cs_ops_requests')->where('id', $id)->where('company_id', $companyId)->lockForUpdate()->first();
        if ($r === null) {
            throw new CustopsException('CHANGE_NOT_FOUND', '运维单不存在', 404);
        }
        if ($r->status === 'pending' && Times::parse((string) $r->expires_at)?->lte(Times::now())) {
            // 状态改 expired 由 expireStale()（列表时）做；这里在事务里抛错会回滚，所以只拒绝
            throw new CustopsException('CHANGE_NOT_PENDING', '这张运维单已过期，请重新发起', 409);
        }
        if ($r->status !== 'pending') {
            throw new CustopsException('CHANGE_NOT_PENDING', '这张运维单已经处理过了（'.$r->status.'）', 409);
        }

        return $r;
    }

    private function assertNotSelf(object $r, array $identity, string $message): void
    {
        // 到期与数据释放关系到客户数据：临时放开双人复核对它不起作用，认不出员工也不让过
        $release = self::isRelease((string) $r->action);
        if ($release && ($r->submitted_by_staff === null || $identity['staff_id'] === null)) {
            throw new CustopsException('OPS_UNAVAILABLE', '认不出员工身份，暂时不能处理这张单子', 503);
        }
        if (($release || SelfReview::until() === null) && OpsIdentity::samePerson($r->submitted_by_staff === null ? null : (int) $r->submitted_by_staff, (int) $r->submitted_by_user,
            $identity['staff_id'], (int) $identity['user_id'])) {
            throw new CustopsException('TWO_PERSON_REQUIRED', $message, 403);
        }
    }

    private static function isRelease(string $action): bool
    {
        return str_starts_with($action, 'release-');
    }

    /** 执行结果只留小摘要（不存下游整段返回） */
    private function compact(mixed $data): mixed
    {
        if (! is_array($data)) {
            return $data;
        }
        $keep = ['status', 'company_status', 'edition_code', 'expires_at', 'grace_ends_at', 'auto_deduct_frozen', 'overage_suspended', 'pack_instance_ids',
            'meter', 'qty', 'pack_code', 'no', 'delegation_status', 'already', 'replayed', 'case_id', 'due_on', 'keep_until', 'paused', 'logged_out_count', 'warnings', 'sent', 'trash_id', 'system_id'];

        return array_intersect_key($data, array_flip($keep));
    }

    /** X4 ReviewChange */
    public function present(object $r, array $viewer): array
    {
        $p = (array) json_decode((string) $r->params, true);
        $before = (array) json_decode((string) ($r->before ?? 'null'), true);
        $def = OpsActions::has((string) $r->action) ? OpsActions::def((string) $r->action) : ['label' => (string) $r->action, 'effect' => ''];
        $pending = $r->status === 'pending';
        $mine = OpsIdentity::samePerson($r->submitted_by_staff === null ? null : (int) $r->submitted_by_staff, (int) $r->submitted_by_user,
            $viewer['staff_id'] ?? null, (int) ($viewer['user_id'] ?? 0));
        // 放开期内按「不是自己的」给前端：共用的审核卡片对 requested_by_me 一律不给通过按钮
        $waived = $mine && ! self::isRelease((string) $r->action) && in_array($r->status, ['pending', 'failed'], true) && SelfReview::until() !== null;
        $mine = $mine && ! $waived;
        $status = match ((string) $r->status) {
            'pending', 'rejected', 'withdrawn' => (string) $r->status,
            'expired' => 'withdrawn',
            default => 'approved',   // executing / succeeded / failed：复核已通过，执行结果见 meta.exec_status
        };
        $exec = match ((string) $r->status) {
            'executing' => '执行中',
            'succeeded' => '已执行成功',
            'failed' => ((bool) $r->outcome_unknown ? '结果未知（可重试执行）：' : '执行失败：').$r->error_message,
            'expired' => '已过期作废',
            default => null,
        };
        $snap = DB::table('cs_customer_snapshot')->where('company_id', $r->company_id)->value('name');
        $retryable = ($r->status === 'failed' && (bool) $r->outcome_unknown) && ! $mine;

        return [
            'id' => (int) $r->id,
            'status' => $status,
            'title' => $def['label'].'：'.($snap ?: '企业 #'.$r->company_id),
            'summary' => ($waived && $pending ? SelfReview::notice() : '').OpsActions::describe((string) $r->action, $p).' · '.$r->level.($exec !== null ? ' · '.$exec : ''),
            'effect' => $def['effect'],
            'subject' => ['type' => 'customer', 'id' => (string) $r->company_id, 'label' => $snap ?: '企业 #'.$r->company_id],
            'note' => (string) $r->reason,
            'requested_by' => (int) $r->submitted_by_user,
            'requested_by_name' => null,
            'requested_at' => Times::iso($r->submitted_at),
            'requested_by_me' => $mine,
            'self_review_waived' => $waived,
            'reviewed_by' => $r->reviewed_by_user === null ? null : (int) $r->reviewed_by_user,
            'reviewed_by_name' => null,
            'reviewed_at' => Times::iso($r->reviewed_at),
            'review_note' => $r->review_note,
            'diff' => OpsActions::diff((string) $r->action, $p, $before),
            'actions' => ['approve' => $pending && ! $mine, 'reject' => $pending && ! $mine, 'withdraw' => $pending && $mine],
            'meta' => [
                'company_id' => (int) $r->company_id,
                'action' => (string) $r->action,
                'level' => (string) $r->level,
                'perm' => (string) $r->perm,
                'needs_2fa' => $r->level === 'L3',
                'params' => $p,
                'raw_status' => (string) $r->status,
                'exec_status' => $exec,
                'result' => json_decode((string) ($r->result ?? 'null'), true),
                'error_code' => $r->error_code,
                'outcome_unknown' => (bool) $r->outcome_unknown,
                'retryable' => $retryable,
                'attempts' => (int) $r->attempts,
                'executed_at' => Times::iso($r->executed_at),
                'expires_at' => Times::iso($r->expires_at),
                'submitted_by_staff' => $r->submitted_by_staff === null ? null : (int) $r->submitted_by_staff,
                'reviewed_by_staff' => $r->reviewed_by_staff === null ? null : (int) $r->reviewed_by_staff,
                'submit_2fa' => (bool) $r->submit_2fa,
                'review_2fa' => (bool) $r->review_2fa,
                'notify' => (bool) $r->notify,
                'notify_status' => (string) $r->notify_status,
            ],
        ];
    }
}
