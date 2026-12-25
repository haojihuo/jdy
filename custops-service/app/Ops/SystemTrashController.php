<?php

namespace App\Ops;

use App\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Support\Api;
use App\Support\CustopsException;
use App\Support\Times;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * 平台后台「已删除系统留底」（契约 product/60 §3.2）：列表和保留期。数据在 company-service，这里补上哪几条正在走审批。
 * 找回、延长保留不在这里，走运维单（OpsActions 的 recover-system / extend-system-trash，两个人）。
 * 改保留期只影响以后删除的，一个人二次验证后立即生效，写平台操作日志。
 */
final class SystemTrashController extends Controller
{
    public const VIEW_PERM = 'ops:customer:system-trash:view';

    public const EDIT_PERM = 'ops:customer:system-trash:edit';

    public function __construct(
        private readonly OpsIdentity $identity,
        private readonly OpsDownstream $down,
        private readonly OpsRequestService $requests,
        private readonly AuditLogger $audit,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->identity->authorize($request, self::VIEW_PERM);
        $this->requests->expireStale();
        $busy = [];
        foreach (DB::table('cs_ops_requests')->whereIn('action', OpsActions::TRASH)->whereIn('status', ['pending', 'executing'])->orderBy('id')->get() as $r) {
            $busy[$r->company_id.':'.(int) (json_decode((string) $r->params, true)['trash_id'] ?? 0)] = [
                'id' => (int) $r->id, 'action' => $r->action, 'status' => $r->status, 'requested_by_name' => null, 'requested_at' => Times::iso($r->submitted_at)];
        }
        $query = array_filter($request->query(), static fn ($v): bool => is_scalar($v) && $v !== '');
        unset($query['recovering']);
        if (in_array($query['status'] ?? '', ['KEPT', 'RECOVERING'], true)) {
            $query['recovering'] = implode(',', array_keys(array_filter($busy, static fn (array $b): bool => $b['action'] === 'recover-system')));
        }
        $data = $this->company('GET', '/system-trash', $query);
        foreach ($data['items'] as &$row) {
            $row['pending_request'] = $busy[$row['company_id'].':'.$row['trash_id']] ?? null;
        }

        return Api::ok($data);
    }

    public function settings(Request $request): JsonResponse
    {
        $this->identity->authorize($request, self::VIEW_PERM);

        return Api::ok($this->company('GET', '/system-trash/settings'));
    }

    public function saveSettings(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), ['months' => 'required|integer|min:1|max:60', 'reason' => 'required|string|min:4|max:500'])->validate();
        $this->identity->authorize($request, self::EDIT_PERM);
        $this->identity->verify2fa($request);
        $who = $this->identity->resolve($request);
        $out = $this->company('POST', '/system-trash/settings', ['months' => (int) $v['months'], 'reason' => trim((string) $v['reason']), 'operator_user_id' => $who['user_id']]);
        $this->audit->record($request, 'system_trash.settings', 'L3', null, 'system_trash_settings', null, 'success', null,
            ['before' => $out['before'] ?? null, 'after' => $out['months'] ?? null, 'reason' => mb_substr(trim((string) $v['reason']), 0, 200), 'staff_id' => $who['staff_id']]);

        return Api::ok($out);
    }

    /** @return array<string, mixed> */
    private function company(string $method, string $rel, array $body = []): array
    {
        $r = $this->down->call('company', $method, $rel, $body);
        if (! $r['ok'] || ! is_array($r['data'])) {
            if ($r['http'] === 422) {
                throw new CustopsException('VALIDATION_FAILED', $r['message'] !== '' ? $r['message'] : '条件填得不对', 422);
            }
            throw new CustopsException('OPS_DOWNSTREAM_UNAVAILABLE', '留底数据暂时查不到，请稍后重试', 503);
        }

        return $r['data'];
    }
}
