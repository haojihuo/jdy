<?php

namespace App\Release;

use App\Audit\AuditLogger;
use App\Http\Controllers\Controller;
use App\Ops\OpsIdentity;
use App\Support\Api;
use App\Support\CustopsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** 平台端「到期与数据释放」（契约 67 §7）。看的直接问计费；改的在这里判权限、二次验证和双人，再交给计费。没有删数据的接口。 */
class ReleaseController extends Controller
{
    public const VIEW = 'ops:customer:data-release:view';

    public const EDIT = 'ops:customer:data-release:edit';

    public const APPROVE = 'ops:customer:data-release:approve';

    private const FILTERS = ['status', 'held', 'edition', 'days_max', 'company_id', 'page', 'per_page', 'kind', 'case_id'];

    public function __construct(
        private readonly ReleaseChangeService $svc,
        private readonly OpsIdentity $identity,
        private readonly AuditLogger $audit,
    ) {
    }

    public function read(Request $request, string $what): JsonResponse
    {
        $this->identity->authorize($request, self::VIEW);

        return Api::ok($this->svc->ask('GET', '/'.$what, $request->only(self::FILTERS)));
    }

    public function case(Request $request, int $id): JsonResponse
    {
        $this->identity->authorize($request, self::VIEW);

        return Api::ok($this->svc->ask('GET', '/cases/'.$id));
    }

    public function rules(Request $request): JsonResponse
    {
        $this->identity->authorize($request, self::VIEW);

        return Api::ok($this->svc->ask('GET', '/rules') + ['pending' => $this->svc->pendingRule($this->identity->resolve($request))]);
    }

    public function preview(Request $request): JsonResponse
    {
        $this->identity->authorize($request, self::VIEW);

        return Api::ok($this->svc->ask('POST', '/rules/preview', ['config' => $request->input('config')]));
    }

    /** 暂停要快：一个人就能停，不要二次验证 */
    public function pause(Request $request): JsonResponse
    {
        $this->identity->authorize($request, self::EDIT);
        $reason = $this->reason($request);

        return $this->logged($request, 'pause', null, fn (): array => $this->svc->ask('POST', '/pause', ['reason' => $reason, 'operator_user_id' => $this->identity->resolve($request)['user_id']]));
    }

    public function phone(Request $request, int $id): JsonResponse
    {
        $this->identity->authorize($request, self::EDIT);
        $in = $request->validate(['result' => 'required|in:REACHED,FAILED', 'note' => 'required|string|min:4|max:500']);
        $this->identity->verify2fa($request);

        return $this->logged($request, 'phone_notice', $id, fn (): array => $this->svc->ask('POST', '/cases/'.$id.'/phone-notice', $in + ['operator_user_id' => $this->identity->resolve($request)['user_id']]));
    }

    public function changes(Request $request): JsonResponse
    {
        $this->identity->authorize($request, self::VIEW);
        $in = $request->validate(['status' => 'nullable|in:pending,history,all', 'limit' => 'nullable|integer|min:1|max:200']);

        return Api::ok($this->svc->list((string) ($in['status'] ?? 'all'), (int) ($in['limit'] ?? 50), $this->identity->resolve($request)));
    }

    public function submit(Request $request): JsonResponse
    {
        $this->identity->authorize($request, self::EDIT);
        $in = $request->validate(['kind' => 'required|in:'.implode(',', ReleaseChangeService::KINDS), 'base_version' => 'required_if:kind,rule|integer|min:0', 'batch_id' => 'required_if:kind,batch|integer|min:1']);
        $in += ['reason' => $this->reason($request), 'config' => $request->input('config')];
        $this->identity->verify2fa($request);

        return $this->logged($request, 'submit', null, fn (): array => $this->svc->submit($in, $this->identity->resolve($request)), 201);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $this->identity->authorize($request, self::APPROVE);
        $in = $request->validate(['note' => 'nullable|string|max:500']);
        $this->identity->verify2fa($request);

        return $this->logged($request, 'approve', $id, fn (): array => $this->svc->approve($id, trim((string) ($in['note'] ?? '')), $this->identity->resolve($request)));
    }

    public function reject(Request $request, int $id): JsonResponse
    {
        $this->identity->authorize($request, self::APPROVE);
        $reason = $this->reason($request);

        return $this->logged($request, 'reject', $id, fn (): array => $this->svc->reject($id, $reason, $this->identity->resolve($request)));
    }

    public function withdraw(Request $request, int $id): JsonResponse
    {
        $this->identity->authorize($request, self::VIEW);
        $in = $request->validate(['reason' => 'nullable|string|max:500']);

        return $this->logged($request, 'withdraw', $id, fn (): array => $this->svc->withdraw($id, trim((string) ($in['reason'] ?? '')), $this->identity->resolve($request)));
    }

    private function reason(Request $request): string
    {
        return trim((string) $request->validate(['reason' => 'required|string|min:4|max:500'])['reason']);
    }

    /** @param \Closure(): array<string, mixed> $fn */
    private function logged(Request $request, string $step, ?int $id, \Closure $fn, int $status = 200): JsonResponse
    {
        try {
            $out = $fn();
        } catch (CustopsException $e) {
            $this->audit->record($request, 'data_release.'.$step, 'L3', null, 'data_release', $id === null ? null : (string) $id, 'fail', $e->errorCode);
            throw $e;
        }
        $this->audit->record($request, 'data_release.'.$step, 'L3', null, 'data_release', (string) ($id ?? $out['id'] ?? ''), 'success', null, [
            'kind' => $out['meta']['kind'] ?? null, 'summary' => $out['summary'] ?? null, 'reason' => mb_substr((string) $request->input('reason', ''), 0, 200),
        ]);

        return Api::ok($out, 'ok', $status);
    }
}
