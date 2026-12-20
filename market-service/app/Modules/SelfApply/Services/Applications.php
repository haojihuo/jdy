<?php

namespace App\Modules\SelfApply\Services;

use App\Modules\Core\Contracts\SellerWhitelist;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Sequence;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 伙伴自助申请上架（契约 §3 /market/partner/apply、/market/admin/applications）。
 * 只有伙伴能申请（伙伴身份由 X-Company-Id 推导）；同一伙伴同时只有一张待审；已在白名单的不用申请。
 * 平台通过 → SellerWhitelist::add($subjectId, 'self_apply', $operatorId)（MB 实现；没实现时是 Null，不报错）。
 */
final class Applications
{
    public const TYPES = ['APP_SYSTEM', 'TEMPLATE', 'AI_TOOL', 'BUNDLE', 'SERVICE', 'ADDON'];

    public function __construct(private readonly SellerWhitelist $whitelist, private readonly Sequence $seq, private readonly Notifier $notifier) {}

    public function submit(array $seller, int $companyId, int $userId, array $in): object
    {
        $sid = (int) $seller['subject_id'];
        if ($this->whitelist->contains($sid)) {
            throw MarketException::duplicate('已有上架资格，不用再申请');
        }
        if (DB::table('mky_applications')->where('subject_id', $sid)->where('status', 'SUBMITTED')->exists()) {
            throw MarketException::duplicate('已有一张申请在审核中');
        }
        $id = DB::table('mky_applications')->insertGetId(['application_no' => $this->seq->next('SA'), 'subject_id' => $sid, 'company_id' => $companyId, 'user_id' => $userId,
            'contact_name' => $in['contact_name'], 'contact_phone' => $in['contact_phone'], 'intro' => mb_substr((string) $in['intro'], 0, 5000),
            'product_types' => json_encode(array_values(array_intersect(self::TYPES, (array) $in['product_types']))), 'samples' => isset($in['samples']) ? json_encode(array_values((array) $in['samples']), JSON_UNESCAPED_UNICODE) : null,
            'qualifications' => isset($in['qualifications']) ? json_encode(array_values((array) $in['qualifications'])) : null, 'status' => 'SUBMITTED', 'created_at' => now(), 'updated_at' => now()]);
        $a = $this->find($id);
        $this->notifier->notify('market.apply.submitted', [['company_id' => 0, 'role' => 'PLATFORM_ADMIN']], ['title' => '有新的上架资格申请', 'content' => $a->application_no,
            'link' => '/platform-manage/market-applications?no='.$a->application_no, 'ref' => 'sa:'.$a->application_no]);

        return $a;
    }

    public function withdraw(object $a): object
    {
        if (DB::table('mky_applications')->where('id', $a->id)->where('status', 'SUBMITTED')->update(['status' => 'WITHDRAWN', 'updated_at' => now()]) !== 1) {
            throw MarketException::stateConflict((string) $a->status, ['SUBMITTED'], '只有审核中的申请能撤回');
        }

        return $this->find((int) $a->id);
    }

    public function review(object $a, int $adminId, string $decision, ?string $note): object
    {
        if ($decision === 'reject' && trim((string) $note) === '') {
            throw MarketException::validation(['note' => ['驳回要写原因']]);
        }
        $to = $decision === 'approve' ? 'APPROVED' : 'REJECTED';
        DB::transaction(function () use ($a, $adminId, $to, $note) {
            if (DB::table('mky_applications')->where('id', $a->id)->where('status', 'SUBMITTED')->update(['status' => $to, 'reviewed_by' => $adminId,
                'review_note' => $note ? mb_substr($note, 0, 500) : null, 'reviewed_at' => Clock::ts(), 'updated_at' => now()]) !== 1) {
                throw MarketException::stateConflict((string) $a->status, ['SUBMITTED'], '这张申请已处理');
            }
            if ($to === 'APPROVED') {
                $this->whitelist->add((int) $a->subject_id, 'self_apply', $adminId);
            }
        });
        $this->notifier->notify('market.apply.reviewed', [['company_id' => (int) $a->company_id, 'role' => 'SUPER_ADMIN']], ['title' => $to === 'APPROVED' ? '上架资格申请已通过' : '上架资格申请未通过',
            'content' => $to === 'APPROVED' ? '现在可以在「伙伴中心 → 市场商品」创建并提审商品' : '原因：'.$note, 'link' => '/partner-center/market-apply', 'ref' => 'sar:'.$a->application_no]);

        return $this->find((int) $a->id);
    }

    public function find(int $id): object
    {
        return DB::table('mky_applications')->where('id', $id)->first() ?? throw MarketException::notFound('申请不存在');
    }

    public function byNo(string $no): object
    {
        return DB::table('mky_applications')->where('application_no', $no)->first() ?? throw MarketException::notFound('申请不存在');
    }

    public function shape(object $a): array
    {
        $x = (array) $a;
        foreach (['product_types', 'samples', 'qualifications'] as $k) {
            $x[$k] = Clock::decode($a->{$k});
        }

        return $x;
    }
}
