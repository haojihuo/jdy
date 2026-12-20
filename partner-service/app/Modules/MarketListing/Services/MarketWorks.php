<?php

namespace App\Modules\MarketListing\Services;

use App\Modules\Core\Services\Notifier;
use App\Support\Clock;
use App\Support\PartnerException;
use Illuminate\Support\Facades\DB;

/**
 * 作品与同意（契约 §5.1 P4，MZ8，P5 §8）：读写 dlg_partner_works / dlg_work_consents（表归委托模块，已在线上；本模块只读 + 新增记录，不改委托代码）。
 *
 * 规则：
 *   - 只有「新建系统」类委托（types 含 build_new）、委托单 reuse_consent ≠ none、且委托已验收（ACCEPTANCE / COMPLETED / CLOSED）才能另存为作品；
 *   - reuse_consent = full：不用逐包同意；= generic_only：客户超管必须对**这个包哈希**点同意，包哈希变了（新版本）要重新同意；
 *   - 客户同意页在企业端（app-market_work-consent，经 market 代理调本接口，company_id 由 market 从可信头带来）。
 */
class MarketWorks
{
    public const DONE_STATUSES = ['ACCEPTANCE', 'COMPLETED', 'CLOSED'];

    public function __construct(private readonly Notifier $notifier) {}

    /** @return list<array<string, mixed>> */
    public function listFor(int $subjectId): array
    {
        return DB::table('dlg_partner_works')->where('partner_subject_id', $subjectId)->orderByDesc('id')->limit(200)->get()
            ->map(fn ($w) => $this->shape($w, false))->all();
    }

    /** 伙伴视角（subject_id）或客户视角（company_id）读一个作品；都对不上 = 404（不泄露存在性） */
    public function show(int $workId, ?int $subjectId, ?int $companyId): array
    {
        $w = DB::table('dlg_partner_works')->where('id', $workId)->first() ?? throw PartnerException::notFound('作品不存在');
        $d = $w->source_delegation_id ? DB::table('dlg_delegations')->where('id', $w->source_delegation_id)->first() : null;
        if ($subjectId !== null && (int) $w->partner_subject_id === $subjectId) {
            return $this->shape($w, true);
        }
        if ($companyId !== null && $d !== null && (int) $d->customer_company_id === $companyId) {
            // 客户只看到同意需要的信息：哪家伙伴、哪张委托、哪个包、要复用到哪
            return ['id' => (int) $w->id, 'title' => $w->title, 'partner_name' => $d->partner_name, 'delegation_no' => $d->no, 'package_hash' => $w->package_hash,
                'reuse_consent' => $d->reuse_consent, 'consent' => $this->latestConsent((int) $w->id, (string) $w->package_hash),
                'pending_request' => DB::table('pml_work_consent_requests')->where('work_id', $w->id)->where('package_hash', (string) $w->package_hash)->where('status', 'PENDING')->exists()];
        }
        throw PartnerException::notFound('作品不存在');
    }

    /** 另存为作品（从委托作品导入）{source_delegation_id, title, package_hash?, package_file_id?} */
    public function create(int $subjectId, array $in): array
    {
        $did = (int) ($in['source_delegation_id'] ?? 0);
        $d = DB::table('dlg_delegations')->where('id', $did)->first();
        if ($d === null || (int) $d->partner_subject_id !== $subjectId) {
            throw PartnerException::notFound('委托不存在');
        }
        $types = Clock::decode($d->types);
        if (! in_array('build_new', $types, true)) {
            throw PartnerException::validation(['source_delegation_id' => ['只有「新建系统」类委托的成果能另存为作品；修改客户已有系统的成果不能上架']]);
        }
        if (($d->reuse_consent ?? 'none') === 'none') {
            throw PartnerException::validation(['source_delegation_id' => ['这张委托约定了「交付物不可复用」，不能另存为作品']]);
        }
        if (! in_array((string) $d->status, self::DONE_STATUSES, true)) {
            throw PartnerException::stateConflict((string) $d->status, self::DONE_STATUSES, '委托验收后才能另存为作品');
        }
        $existing = DB::table('dlg_partner_works')->where('partner_subject_id', $subjectId)->where('source_delegation_id', $did)->first();
        if ($existing !== null) {
            return $this->shape($existing, true);
        }
        $id = (int) DB::table('dlg_partner_works')->insertGetId([
            'partner_subject_id' => $subjectId, 'source_kind' => 'sandbox_work', 'source_delegation_id' => $did,
            'package_file_id' => isset($in['package_file_id']) ? mb_substr((string) $in['package_file_id'], 0, 64) : null,
            'package_hash' => isset($in['package_hash']) ? strtolower(mb_substr((string) $in['package_hash'], 0, 64)) : null,
            'title' => mb_substr((string) ($in['title'] ?? ('委托 '.$d->no.' 的作品')), 0, 128), 'status' => 'draft', 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->shape(DB::table('dlg_partner_works')->where('id', $id)->first(), true);
    }

    /** 新打出的包登记到作品上（包哈希变了 = 以前的同意对新包不算数） */
    public function setPackage(int $workId, int $subjectId, string $hash, ?string $fileId): array
    {
        $w = $this->owned($workId, $subjectId);
        DB::table('dlg_partner_works')->where('id', $w->id)->update(['package_hash' => strtolower(mb_substr($hash, 0, 64)),
            'package_file_id' => $fileId !== null ? mb_substr($fileId, 0, 64) : $w->package_file_id, 'status' => 'packaged', 'updated_at' => now()]);

        return $this->shape(DB::table('dlg_partner_works')->where('id', $w->id)->first(), true);
    }

    /** 伙伴发起客户同意：通知客户超管（链接到企业端同意页） */
    public function requestConsent(int $workId, int $subjectId, ?string $hash): array
    {
        $w = $this->owned($workId, $subjectId);
        $hash = strtolower((string) ($hash ?: $w->package_hash));
        if ($hash === '' || $hash !== strtolower((string) $w->package_hash)) {
            throw PartnerException::validation(['package_hash' => ['先打包，再对这个包发起同意（包哈希要和作品当前的包一致）']]);
        }
        $d = DB::table('dlg_delegations')->where('id', $w->source_delegation_id)->first() ?? throw PartnerException::notFound('委托不存在');
        if ($d->reuse_consent === 'full') {
            return ['required' => false, 'reuse_consent' => 'full', 'status' => 'NOT_REQUIRED'];
        }
        $c = $this->latestConsent((int) $w->id, $hash);
        if ($c !== null && $c['decision'] === 'AGREE') {
            return ['required' => true, 'status' => 'AGREED', 'consent' => $c];
        }
        DB::table('pml_work_consent_requests')->insertOrIgnore(['work_id' => $w->id, 'package_hash' => $hash, 'customer_company_id' => (int) $d->customer_company_id,
            'status' => 'PENDING', 'requested_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $this->notifier->notify('market.work_consent.requested', [['company_id' => (int) $d->customer_company_id, 'role' => 'SUPER_ADMIN']], [
            'title' => '服务商请求复用委托成果', 'content' => ($d->partner_name ?: '服务商').'希望把委托 '.$d->no.' 的通用成果做成应用上架市场（不含贵企业数据），请确认是否同意',
            'link' => (string) config('market_listing.consent_link').$w->id, 'ref' => 'wc:'.$w->id.':'.$hash,
        ]);

        return ['required' => true, 'status' => 'PENDING'];
    }

    /** 客户超管同意 / 拒绝（company_id、user_id 由 market 从网关可信头带来） */
    public function decide(int $workId, int $companyId, int $userId, string $decision, ?string $hash): array
    {
        $w = DB::table('dlg_partner_works')->where('id', $workId)->first() ?? throw PartnerException::notFound('作品不存在');
        $d = $w->source_delegation_id ? DB::table('dlg_delegations')->where('id', $w->source_delegation_id)->first() : null;
        if ($d === null || (int) $d->customer_company_id !== $companyId) {
            throw PartnerException::notFound('作品不存在');
        }
        $current = strtolower((string) $w->package_hash);
        if ($current === '') {
            throw PartnerException::stateConflict('NO_PACKAGE', [], '服务商还没有打包，暂时不能同意');
        }
        if ($hash !== null && $hash !== '' && strtolower($hash) !== $current) {
            throw PartnerException::stateConflict('PACKAGE_CHANGED', [], '服务商已更新了包，请刷新后对最新的包重新确认');
        }
        $decision = strtoupper($decision) === 'AGREE' ? 'AGREE' : 'REJECT';
        $id = (int) DB::table('dlg_work_consents')->insertGetId(['work_id' => $w->id, 'delegation_id' => (int) $d->id, 'customer_company_id' => $companyId,
            'package_hash' => $current, 'decided_by' => $userId, 'decision' => $decision, 'decided_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pml_work_consent_requests')->where('work_id', $w->id)->where('package_hash', $current)->where('status', 'PENDING')
            ->update(['status' => $decision === 'AGREE' ? 'AGREED' : 'REJECTED', 'decided_at' => now(), 'updated_at' => now()]);
        $partnerCompany = DB::table('pt_subjects')->where('id', $w->partner_subject_id)->value('company_id');
        if ($partnerCompany) {
            $this->notifier->notify('market.work_consent.decided', [['company_id' => (int) $partnerCompany, 'role' => 'PARTNER_ADMIN']], [
                'title' => '客户'.($decision === 'AGREE' ? '同意' : '拒绝').'复用作品「'.$w->title.'」', 'content' => '委托 '.$d->no.'，包 '.substr($current, 0, 12),
                'link' => '/partner-center/market-works', 'ref' => 'wcd:'.$id,
            ]);
        }

        return ['consent_id' => $id, 'decision' => $decision, 'package_hash' => $current];
    }

    /** 按包哈希校验来源合法性（M2 §2.4 机审 ⑧）：market 提审、审核通过前调 */
    public function verify(int $workId, int $subjectId, string $hash): array
    {
        $w = $this->owned($workId, $subjectId);
        $d = DB::table('dlg_delegations')->where('id', $w->source_delegation_id)->first();
        $hash = strtolower($hash);
        if ($d === null || ($d->reuse_consent ?? 'none') === 'none') {
            return ['ok' => false, 'reason' => 'REUSE_NOT_GRANTED', 'consent_ref' => null];
        }
        if ($hash === '' || $hash !== strtolower((string) $w->package_hash)) {
            return ['ok' => false, 'reason' => 'PACKAGE_MISMATCH', 'consent_ref' => null];
        }
        if ($d->reuse_consent === 'full') {
            return ['ok' => true, 'reason' => 'FULL_GRANT', 'consent_ref' => 'grant:full:delegation:'.$d->id];
        }
        $c = $this->latestConsent((int) $w->id, $hash);

        return $c !== null && $c['decision'] === 'AGREE'
            ? ['ok' => true, 'reason' => 'CONSENTED', 'consent_ref' => 'consent:'.$c['id']]
            : ['ok' => false, 'reason' => $c === null ? 'CONSENT_MISSING' : 'CONSENT_REJECTED', 'consent_ref' => null];
    }

    private function owned(int $workId, int $subjectId): object
    {
        $w = DB::table('dlg_partner_works')->where('id', $workId)->first();
        if ($w === null || (int) $w->partner_subject_id !== $subjectId) {
            throw PartnerException::notFound('作品不存在');
        }

        return $w;
    }

    private function latestConsent(int $workId, string $hash): ?array
    {
        $c = DB::table('dlg_work_consents')->where('work_id', $workId)->where('package_hash', strtolower($hash))->orderByDesc('id')->first();

        return $c === null ? null : ['id' => (int) $c->id, 'decision' => (string) $c->decision, 'decided_at' => (string) $c->decided_at];
    }

    private function shape(object $w, bool $detail): array
    {
        $d = $w->source_delegation_id ? DB::table('dlg_delegations')->where('id', $w->source_delegation_id)->first(['id', 'no', 'reuse_consent', 'status', 'types']) : null;
        $out = ['id' => (int) $w->id, 'title' => $w->title, 'source_kind' => $w->source_kind, 'source_delegation_id' => $w->source_delegation_id !== null ? (int) $w->source_delegation_id : null,
            'delegation_no' => $d->no ?? null, 'reuse_consent' => $d->reuse_consent ?? null, 'package_hash' => $w->package_hash, 'package_file_id' => $w->package_file_id,
            'status' => $w->status, 'created_at' => (string) $w->created_at];
        if ($detail) {
            // 委托沙箱作品的源企业 = 委托的沙箱企业：market 让 installer 从这里导出（MI package_export.company_id）
            $out['sandbox_company_id'] = isset($d->sandbox_company_id) ? (int) $d->sandbox_company_id : null;
            $out['consent'] = $w->package_hash ? $this->latestConsent((int) $w->id, (string) $w->package_hash) : null;
            $out['consent_required'] = ($d->reuse_consent ?? 'none') === 'generic_only';
        }

        return $out;
    }
}
