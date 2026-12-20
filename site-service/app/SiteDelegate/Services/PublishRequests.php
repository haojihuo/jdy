<?php

namespace App\SiteDelegate\Services;

use App\Site\Support\SiteActor;
use App\Site\Support\SiteException;
use App\SiteDelegate\Models\DelegateGrant;
use App\SiteDelegate\Models\DelegatePublishRequest;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 「确认发布」（J5）：客户没勾「允许服务商直接发布」时，代建身份点发布 = 生成一张待客户确认的申请（客户端待办）。
 *   - 同一授权同时只有一张 pending：再点发布就刷新那一张（记下最新 revision 与说明）；
 *   - 客户批准 = 以**客户自己的身份**发布当前草稿（S1 Publisher，S5 的内容安全照常生效）；草稿在申请之后又被改过，
 *     要客户明确 confirm_changed=true 才发（防止服务商申请后偷偷改内容）；
 *   - 客户驳回带原因；服务商可以撤回自己的申请；超过 publish_request_days 没处理自动作废（读的时候顺手作废）；
 *   - 授权失效（过期 / 撤销）后申请不能再批准。
 */
class PublishRequests
{
    public function __construct(private readonly SiteCore $core) {}

    public function submit(DelegateGrant $grant, int $userId, string $note, SiteActor $actor): DelegatePublishRequest
    {
        $site = $this->core->siteOf((int) $grant->company_id);
        if ($site === null) {
            throw SiteException::notFound('客户还没有开通官网，先在编辑器里建站');
        }
        $req = DB::transaction(function () use ($grant, $site, $userId, $note) {
            $pending = DelegatePublishRequest::query()->where('grant_id', $grant->id)->where('status', 'pending')->lockForUpdate()->first();
            $fields = ['site_id' => (int) $site->id, 'site_revision' => (int) $site->revision, 'requested_by' => $userId,
                'note' => $note !== '' ? mb_substr($note, 0, 200) : null];
            if ($pending !== null) {
                $pending->forceFill($fields + ['updated_at' => now()])->save();

                return $pending;
            }

            return DelegatePublishRequest::query()->create($fields + [
                'request_no' => Grants::newNo('SP'), 'grant_id' => (int) $grant->id, 'company_id' => (int) $grant->company_id,
                'partner_subject_id' => (int) $grant->partner_subject_id, 'status' => 'pending',
            ]);
        });
        DelegateAudit::record($actor, 'publish_request', $site, $grant, ['request_no' => $req->request_no, 'revision' => (int) $req->site_revision]);

        return $req;
    }

    /** @return list<array<string, mixed>> */
    public function listForCompany(int $companyId, ?string $status): array
    {
        $this->expireStale($companyId);
        $q = DelegatePublishRequest::query()->where('company_id', $companyId);
        if ($status !== null && $status !== '' && $status !== 'all') {
            $q->where('status', $status);
        }
        $grants = DelegateGrant::query()->where('company_id', $companyId)->get()->keyBy('id');
        $site = $this->core->siteOf($companyId);

        return $q->orderByDesc('id')->limit(100)->get()->map(function (DelegatePublishRequest $r) use ($grants, $site) {
            $g = $grants[$r->grant_id] ?? null;

            return self::shape($r) + [
                'grant_no' => $g?->grant_no,
                'partner_name' => $g?->partner_name,
                'grant_effective' => $g?->isEffective() ?? false,
                'changed_since_request' => $site !== null && (int) $site->revision !== (int) $r->site_revision,
                'current_revision' => $site !== null ? (int) $site->revision : null,
            ];
        })->all();
    }

    public function pendingCount(int $companyId): int
    {
        $this->expireStale($companyId);

        return DelegatePublishRequest::query()->where('company_id', $companyId)->where('status', 'pending')->count();
    }

    public function approve(int $companyId, string $requestNo, bool $confirmChanged, SiteActor $actor): DelegatePublishRequest
    {
        $req = $this->ownedByCompany($companyId, $requestNo);
        if ($req->status !== 'pending') {
            throw new SiteException(409, 'SITE_DELEGATE_REQUEST_CLOSED', '这张发布申请已经处理过了');
        }
        $grant = DelegateGrant::query()->find($req->grant_id);
        if ($grant === null || ! $grant->isEffective()) {
            $req->forceFill(['status' => 'cancelled', 'reason' => '授权已失效', 'decided_at' => now()])->save();
            throw new SiteException(409, 'SITE_DELEGATE_INACTIVE', '服务商的代建授权已失效，这张申请作废；如需上线请自己发布');
        }
        $site = $this->core->siteOf($companyId);
        if ($site === null) {
            throw SiteException::notFound();
        }
        if ((int) $site->revision !== (int) $req->site_revision && ! $confirmChanged) {
            throw new SiteException(409, 'SITE_DELEGATE_DRAFT_CHANGED', '服务商提交申请之后草稿又改过，请先预览确认，再勾选「已确认最新内容」后批准',
                ['requested_revision' => (int) $req->site_revision, 'current_revision' => (int) $site->revision]);
        }
        // 先占住（并发两次点批准只发一次）
        $won = DelegatePublishRequest::query()->where('id', $req->id)->where('status', 'pending')
            ->update(['status' => 'approved', 'decided_by' => $actor->userId, 'decided_at' => now(), 'updated_at' => now()]);
        if ($won === 0) {
            throw new SiteException(409, 'SITE_DELEGATE_REQUEST_CLOSED', '这张发布申请已经处理过了');
        }
        $note = '代建发布（服务商 '.($grant->partner_name ?: '#'.$grant->partner_subject_id).'，申请 '.$req->request_no.'）';
        try {
            $res = $this->core->publish($site, $actor, mb_substr($note, 0, 200));
        } catch (Throwable $e) {
            DelegatePublishRequest::query()->where('id', $req->id)->update(['status' => 'pending', 'decided_by' => null, 'decided_at' => null, 'updated_at' => now()]);
            DelegateAudit::record($actor, 'publish_approve', $site, $grant, ['request_no' => $req->request_no, 'error' => class_basename($e)], 'failure');
            throw $e;
        }
        $req->refresh()->forceFill(['result_version' => $res['version']])->save();
        DelegateAudit::record($actor, 'publish_approve', $site, $grant, ['request_no' => $req->request_no, 'version' => $res['version']]);

        return $req->refresh();
    }

    public function reject(int $companyId, string $requestNo, string $reason, SiteActor $actor): DelegatePublishRequest
    {
        $req = $this->ownedByCompany($companyId, $requestNo);
        $reason = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $reason));
        if ($reason === '') {
            throw new SiteException(422, 'SITE_INVALID', '请写驳回原因', ['errors' => [['path' => 'reason', 'code' => 'required', 'message' => '请写驳回原因']]]);
        }
        $n = DelegatePublishRequest::query()->where('id', $req->id)->where('status', 'pending')
            ->update(['status' => 'rejected', 'reason' => mb_substr($reason, 0, 200), 'decided_by' => $actor->userId, 'decided_at' => now(), 'updated_at' => now()]);
        if ($n === 0) {
            throw new SiteException(409, 'SITE_DELEGATE_REQUEST_CLOSED', '这张发布申请已经处理过了');
        }
        $grant = DelegateGrant::query()->find($req->grant_id);
        if ($grant !== null) {
            DelegateAudit::record($actor, 'publish_reject', $this->core->siteOf($companyId), $grant, ['request_no' => $req->request_no]);
        }

        return $req->refresh();
    }

    public function cancelByPartner(DelegateGrant $grant, string $requestNo, SiteActor $actor): DelegatePublishRequest
    {
        $req = DelegatePublishRequest::query()->where('request_no', $requestNo)->where('grant_id', $grant->id)->first();
        if ($req === null) {
            throw new SiteException(404, 'SITE_DELEGATE_NOT_FOUND', '发布申请不存在');
        }
        $n = DelegatePublishRequest::query()->where('id', $req->id)->where('status', 'pending')
            ->update(['status' => 'cancelled', 'reason' => '服务商撤回', 'decided_at' => now(), 'updated_at' => now()]);
        if ($n === 0) {
            throw new SiteException(409, 'SITE_DELEGATE_REQUEST_CLOSED', '这张发布申请已经处理过了');
        }
        DelegateAudit::record($actor, 'publish_cancel', $this->core->siteOf((int) $grant->company_id), $grant, ['request_no' => $req->request_no]);

        return $req->refresh();
    }

    private function expireStale(int $companyId): void
    {
        DelegatePublishRequest::query()->where('company_id', $companyId)->where('status', 'pending')
            ->where('updated_at', '<', now()->subDays((int) config('site_delegate.publish_request_days', 7)))
            ->update(['status' => 'expired', 'reason' => '超过有效期未处理', 'decided_at' => now(), 'updated_at' => now()]);
    }

    private function ownedByCompany(int $companyId, string $requestNo): DelegatePublishRequest
    {
        $req = preg_match('/^SP[0-9A-Z]{8,30}$/', $requestNo) === 1
            ? DelegatePublishRequest::query()->where('request_no', $requestNo)->first() : null;
        if ($req === null || (int) $req->company_id !== $companyId) {
            throw new SiteException(404, 'SITE_DELEGATE_NOT_FOUND', '发布申请不存在');
        }

        return $req;
    }

    /** @return array<string, mixed> */
    public static function shape(DelegatePublishRequest $r): array
    {
        return [
            'request_no' => (string) $r->request_no,
            'status' => (string) $r->status,
            'site_revision' => (int) $r->site_revision,
            'note' => $r->note,
            'requested_by' => (int) $r->requested_by,
            'reason' => $r->reason,
            'result_version' => $r->result_version,
            'created_at' => Grants::iso($r->created_at),
            'updated_at' => Grants::iso($r->updated_at),
            'decided_at' => Grants::iso($r->decided_at),
        ];
    }
}
