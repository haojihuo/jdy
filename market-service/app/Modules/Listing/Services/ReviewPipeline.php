<?php

namespace App\Modules\Listing\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Core\Services\InstallerClient;
use App\Modules\Core\Services\MarketEvents;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Outbox;
use App\Modules\Core\Services\Sequence;
use App\Modules\Listing\Support\Fingerprint;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 版本审核编排（M2 §2.4、M3 §3.4，契约 §7.3）。MB 编排，MI 执行：
 *   提审 → package_verify（G1–G4）→ G8 指纹查重（MB）→ smoke_install（G5、G6）→ 版本 ≥ 2 加 upgrade_drill（G7）→ 人审 → package_sign → RELEASED。
 *   资料变更（MATERIAL）免试装；组合 / 服务（LISTING）没有包，直接人审。
 *
 * G8 阈值（总控定）：相似度 ≥ 0.85 转人审重点项（flag SIMILAR），≥ 0.95 标「疑似重复上架」（flag DUPLICATE_SUSPECTED）；不自动驳回，由人审裁定。
 * 本伙伴自己的商品不算抄袭（派生、同系列），比对时排除。
 * 每一步只经 ProductStateMachine 改状态；installer 事件可能重复投递，按审核单阶段幂等。
 */
final class ReviewPipeline
{
    public const SIMILAR = 0.85;

    public const DUPLICATE = 0.95;

    /** 驳回原因里属于「安全类」的（扣分事件带 security=true，M2 §6.2 #4） */
    public const SECURITY_REASONS = ['SCRIPT', 'DATA_RESIDUE', 'MALICIOUS_LINK', 'LEAK', 'PII', 'CONTENT_UNSAFE', 'SECURITY'];

    public const REASON_CODES = ['INFO_MISMATCH', 'SCREENSHOT_FAKE', 'EXAGGERATED', 'SUPPORT_UNREALISTIC', 'PRICE_UNREASONABLE', 'BUNDLE_UNREASONABLE', 'IP_ISSUE',
        'PLAGIARISM', 'DUPLICATE_LISTING', 'SCRIPT', 'DATA_RESIDUE', 'MALICIOUS_LINK', 'LEAK', 'PII', 'CONTENT_UNSAFE', 'SECURITY', 'QUALITY', 'OTHER'];

    public function __construct(
        private readonly ProductStateMachine $sm,
        private readonly InstallerClient $installer,
        private readonly Catalog $catalog,
        private readonly Notifier $notifier,
        private readonly Outbox $outbox,
        private readonly Quota $quota,
    ) {}

    public function open(array $p, ?array $version, array $judge, int $userId, bool $firstListing, array $extra = []): array
    {
        $kind = $version === null ? 'LISTING' : 'PACKAGE';
        $no = app(Sequence::class)->next('RV');
        $id = (int) DB::table('mkl_reviews')->insertGetId(['review_no' => $no, 'product_id' => (int) $p['id'], 'version_id' => $version['id'] ?? null,
            'owner_partner_id' => (int) $p['owner_partner_id'], 'owner_company_id' => (int) $p['owner_company_id'], 'kind' => $kind, 'level' => $judge['level'],
            'diff_score' => $judge['diff_score'], 'stage' => $kind === 'LISTING' ? 'MANUAL_REVIEW' : 'MACHINE_REVIEW', 'status' => $kind === 'LISTING' ? 'MANUAL' : 'RUNNING',
            // 钉住提审时的包：批准、签名时都要还是这一个（见 swapped）
            'reports' => Clock::json(['judge' => $judge] + ($version !== null ? ['submitted' => ['package_sha256' => strtolower((string) $version['package_sha256'])]] : []) + array_filter($extra)), 'flags' => Clock::json([]), 'submitted_by' => $userId, 'open_key' => 1,
            'created_at' => now(), 'updated_at' => now()]);
        $this->log($id, 'SUBMIT', 'submitted', ['level' => $judge['level'], 'reasons' => $judge['reasons'], 'first_listing' => $firstListing], $userId);
        if ($firstListing) {
            $this->sm->transition((int) $p['id'], 'IN_REVIEW', '提审', $userId, ['review_id' => $id]);
        }
        if ($kind === 'LISTING') {
            $this->toManual($id);

            return $this->shape($id);
        }
        $this->sm->versionTransition((int) $version['id'], 'MACHINE_REVIEW', '提审：机审', $userId, ['review_id' => $id]);
        if (\App\Modules\SiteItems\Services\SiteReview::handles($p)) { // Q1：官网素材不走 installer，自动检查 + 人审 + 直接发布（SiteReview）
            return app(\App\Modules\SiteItems\Services\SiteReview::class)->afterOpen($id, $p, $version);
        }
        // MI.md §4 MB：package_verify {package_sha256, build_id?, previous_sha256?}；build_id 是 installer 的构建号（源企业泄漏扫描词从构建记录取）
        $build = DB::table('mkl_builds')->where('version_id', (int) $version['id'])->orderByDesc('id')->first();
        $prevSha = DB::table('mkt_product_versions')->where('product_id', (int) $p['id'])->whereIn('review_status', ['RELEASED', 'SUPERSEDED'])->orderByDesc('version_no')->value('package_sha256');
        try {
            $task = $this->installer->createTask(['task_type' => 'package_verify', 'company_id' => 0, 'version_id' => (int) $version['id'],
                'package_sha256' => $version['package_sha256'], 'payload' => array_filter(['review_id' => $id, 'product_id' => (int) $p['id'], 'build_id' => $build->installer_build_id ?? null,
                    'previous_sha256' => $prevSha, 'level' => $judge['level']], static fn ($v) => $v !== null), 'idempotency_key' => 'mkl:verify:'.$id]);
        } catch (MarketException $e) {
            $this->rollbackOpen($id, $p, $version, $firstListing, $e->getMessage());
            throw $e;
        }
        DB::table('mkl_reviews')->where('id', $id)->update(['verify_task_id' => (string) $task['task_id'], 'updated_at' => now()]);
        $this->catchUp('verify.done', (string) $task['task_id']);

        return $this->shape($id);
    }

    /**
     * installer.*.done 统一入口（payload = installer 回投的整条事件：{event_uid, type, task_id, company_id, data}）。
     * 成败口径照 MI.md §4：verify / smoke / drill 看 data.passed；sign.done 成功时带 data.package_sha256（签名包），失败时 {passed:false, status:FAILED}。
     */
    public function onInstallerEvent(string $type, array $e): void
    {
        $task = (string) ($e['task_id'] ?? '');
        if ($task === '') {
            return;
        }
        $kind = substr($type, strlen('installer.'));
        $col = ['verify.done' => 'verify_task_id', 'smoke.done' => 'smoke_task_id', 'drill.done' => 'drill_task_id', 'sign.done' => 'sign_task_id'][$kind] ?? null;
        if ($col === null) {
            return;
        }
        $r = DB::table('mkl_reviews')->where($col, $task)->first();
        if ($r === null) {
            return;
        }
        $d = (array) ($e['data'] ?? []);
        $ok = $kind === 'sign.done'
            ? ! empty($d['package_sha256']) && ($d['passed'] ?? true) !== false && strtoupper((string) ($d['status'] ?? '')) !== 'FAILED'
            : (bool) ($d['passed'] ?? $d['ok'] ?? (($d['status'] ?? '') === 'PASSED'));
        match ($kind) {
            'verify.done' => $r->stage === 'MACHINE_REVIEW' && $r->status === 'RUNNING' ? $this->afterVerify($r, $ok, $d) : null,
            'smoke.done' => $r->stage === 'SMOKE_INSTALL' && $r->status === 'RUNNING' ? $this->afterSmoke($r, $ok, $d) : null,
            'drill.done' => $r->stage === 'UPGRADE_DRILL' && $r->status === 'RUNNING' ? $this->afterDrill($r, $ok, $d) : null,
            'sign.done' => $r->stage === 'SIGNING' ? $this->afterSign($r, $ok, $d) : null,
        };
    }

    /** 人审通过：有包的 → package_sign（签完才 RELEASED）；组合 / 服务 → 商品直接 APPROVED */
    public function approve(int $id, int $reviewerId, ?string $note): array
    {
        $r = $this->row($id);
        if ($r->status !== 'MANUAL') {
            throw MarketException::stateConflict((string) $r->status, ['MANUAL'], '只有待人审的单子能通过');
        }
        // 平台自营：提审人不能自己审，用同一员工的另一个账号也不行
        if ($reviewerId <= 0 || $reviewerId === (int) $r->submitted_by || (class_exists(\Jdy2\OpsClient\SameStaff::class) && \Jdy2\OpsClient\SameStaff::same((int) $r->submitted_by, $reviewerId))) {
            throw MarketException::dualReviewRequired();
        }
        if ($r->version_id && $this->swapped($r)) {
            $this->void($r, '提审之后安装包被换过，这次审核作废，请重新提审', $reviewerId);
            throw MarketException::stateConflict('PACKAGE_CHANGED', ['MANUAL'], '提审之后安装包被换过，这次审核已作废，请重新提审');
        }
        $p = $this->catalog->product((int) $r->product_id) ?? throw MarketException::productNotFound();
        if ($p['source_type'] === 'sandbox_work' && $r->version_id) {
            // M2 §2.4 ⑧：人审通过前再按包哈希校验一次客户同意（客户可能中途撤回 / 包被换）
            $v = $this->catalog->version((int) $r->version_id);
            $chk = app(PartnerWorks::class)->verify((int) $p['source_ref'], (int) $p['owner_partner_id'], (string) $v['package_sha256']);
            if (empty($chk['ok'])) {
                throw MarketException::validation(['source' => ['客户同意已失效：'.($chk['reason'] ?? '')]], '来源不合法，不能通过');
            }
        }
        // 两个人同时点批准：锁住审核单再看一次状态，只有一个能往下走
        $sign = DB::transaction(function () use ($id, $r, $p, $reviewerId, $note): bool {
            $now = DB::table('mkl_reviews')->where('id', $id)->lockForUpdate()->first();
            if ($now->status !== 'MANUAL') {
                throw MarketException::stateConflict((string) $now->status, ['MANUAL'], '只有待人审的单子能通过');
            }
            DB::table('mkl_reviews')->where('id', $id)->update(['reviewer_id' => $reviewerId, 'updated_at' => now()]);
            $this->log($id, 'MANUAL_REVIEW', 'approved', ['note' => $note], $reviewerId);
            if ($r->kind === 'LISTING') {
                if ($p['status'] === 'IN_REVIEW') {
                    $this->sm->transition((int) $p['id'], 'APPROVED', '人审通过', $reviewerId, ['review_id' => $id]);
                }
                $this->close($id, 'APPROVED', 'DONE');
                $this->tellOwner($r, '「'.$p['title'].'」审核通过', '可以在「商品管理」上架了', 'rv-ok:'.$id);

                return false;
            }
            $this->sm->versionTransition((int) $r->version_id, 'APPROVED', '人审通过', $reviewerId, ['review_id' => $id]);
            if (\App\Modules\SiteItems\Services\SiteReview::handles($p)) { // Q1：官网素材没有签名，人审通过即发布
                app(\App\Modules\SiteItems\Services\SiteReview::class)->release($this->row($id), $reviewerId);

                return false;
            }
            DB::table('mkl_reviews')->where('id', $id)->update(['stage' => 'SIGNING', 'status' => 'SIGNING', 'sign_task_id' => null, 'updated_at' => now()]);

            return true;
        });
        $sign && $this->requestSign($r); // 没来得及发出去：reconcile 看到「签名中、没有任务号」会补发

        return $this->shape($id);
    }

    /** 现在的包还是不是提审时那一个。$signed：签名后会换成签名包的校验值，这也算对 */
    private function swapped(object $r, ?string $signed = null): bool
    {
        $pin = $this->pinned($r);

        return $pin !== '' && ! in_array(strtolower((string) DB::table('mkt_product_versions')->where('id', $r->version_id)->value('package_sha256')), array_filter([$pin, $signed]), true);
    }

    /** 提审时的包校验值。这次改动之前提的单子没有记，用最后一次打包的结果代替 */
    private function pinned(object $r): string
    {
        return strtolower((string) (Clock::decode($r->reports)['submitted']['package_sha256']
            ?? DB::table('mkl_builds')->where('version_id', $r->version_id)->where('status', 'DONE')->orderByDesc('id')->value('package_sha256') ?? ''));
    }

    /** 审核作废：版本退回，首次上架的商品回到已驳回，要重新提审 */
    private function void(object $r, string $why, int $operatorId = 0): void
    {
        DB::transaction(function () use ($r, $why, $operatorId): void {
            DB::table('mkl_reviews')->where('id', $r->id)->update(['reason_code' => 'INFO_MISMATCH', 'reason' => $why, 'updated_at' => now()]);
            $this->log((int) $r->id, (string) $r->stage, 'rejected', ['code' => 'INFO_MISMATCH', 'reason' => $why], $operatorId);
            $from = (string) DB::table('mkt_product_versions')->where('id', $r->version_id)->value('review_status');
            $to = $from === 'APPROVED' ? 'WITHDRAWN' : 'REJECTED';
            if (in_array($to, ProductStateMachine::VERSION[$from] ?? [], true)) {
                $this->sm->versionTransition((int) $r->version_id, $to, $why, $operatorId ?: null, ['review_id' => (int) $r->id]);
            }
            $p = $this->catalog->product((int) $r->product_id);
            if ($p !== null && $p['status'] === 'IN_REVIEW') {
                $this->sm->transition((int) $r->product_id, 'REJECTED', $why, $operatorId ?: null, ['review_id' => (int) $r->id]);
                if (empty($p['first_listed_at'])) {
                    $this->quota->release((int) $r->product_id, 'rejected');
                }
            }
            $this->close((int) $r->id, 'REJECTED', 'DONE');
            $this->tellOwner($r, '「'.($p['title'] ?? '').'」审核作废', $why, 'rv-no:'.$r->id);
        });
    }

    /** 签名任务（人审通过后；签名失败可由平台重试） */
    public function requestSign(object $r): void
    {
        $v = $this->catalog->version((int) $r->version_id);
        try {
            // 托管商品（install_mode=MANAGED）签名包加密存放（MI package_sign.encrypt）
            $managed = DB::table('mkt_products')->where('id', $r->product_id)->value('install_mode') === 'MANAGED';
            $task = $this->installer->createTask(['task_type' => 'package_sign', 'company_id' => 0, 'version_id' => (int) $r->version_id,
                'package_sha256' => $v['package_sha256'] ?? null, 'payload' => ['review_id' => (int) $r->id, 'product_id' => (int) $r->product_id, 'encrypt' => $managed],
                'idempotency_key' => 'mkl:sign:'.$r->id.':'.((int) DB::table('mkl_review_logs')->where('review_id', $r->id)->where('event', 'sign_requested')->count() + 1)]);
        } catch (MarketException $e) {
            DB::table('mkl_reviews')->where('id', $r->id)->update(['stage' => 'SIGNING', 'status' => 'SIGN_FAILED', 'updated_at' => now()]);
            // unsent：没拿到 installer 的答复（任务可能已建成）。reconcile 用同一个幂等键自动重发，不会签两次
            $this->log((int) $r->id, 'SIGNING', 'sign_failed', ['error' => $e->getMessage()] + ($e->errorCode === 'UPSTREAM_UNAVAILABLE' ? ['unsent' => true] : []));

            return;
        }
        DB::table('mkl_reviews')->where('id', $r->id)->update(['stage' => 'SIGNING', 'status' => 'SIGNING', 'sign_task_id' => (string) $task['task_id'], 'updated_at' => now()]);
        $this->log((int) $r->id, 'SIGNING', 'sign_requested', ['task_id' => $task['task_id']]);
        $this->catchUp('sign.done', (string) $task['task_id']);
    }

    /**
     * 任务号落库后回头看一眼结果是不是已经到了。installer 建完任务立即执行，签名这类很快的任务，结果可能比建任务的应答先到：
     * 那时审核单上还没有任务号，onInstallerEvent 认不出来，事件又只投一次，单子就一直停在本阶段。
     * 收事件的一方先写 mkt_events 再找审核单，这里先写任务号再查 mkt_events，两边至少有一边能看到对方。
     */
    private function catchUp(string $kind, string $taskId): bool
    {
        // uid 的拼法：installer MarketClient::emit「ins:<任务>:<类型>」+ InternalController::installerEvents 加的「inst:」
        $e = DB::table('mkt_events')->where('event_uid', 'inst:ins:'.$taskId.':'.$kind)->first();
        if ($e === null) {
            return false;
        }
        try {
            $this->onInstallerEvent('installer.'.$kind, Clock::decode($e->payload));
        } catch (\Throwable $x) {
            Log::warning('listing.catch_up_failed', ['task_id' => $taskId, 'kind' => $kind, 'error' => $x->getMessage()]); // reconcile 再补
        }

        return true;
    }

    /**
     * 停住的审核单自动补做（market:listing-sweep 每 5 分钟）：
     *   ① 本阶段的结果已经收到却没处理（处理中途进程被杀等）→ 按存下的事件再处理一次；
     *   ② 签名中、没收到结果 → 直接问 installer 任务到哪了：签好了就发布，失败了转「签名失败」（平台可重试），还在排队就继续等；
     *   ③ 签名请求没得到答复 → 用同一个幂等键重发，最多 10 次，之后留给平台手动重试。
     * 只处理 1 分钟没动静的单子；发布仍然只认 installer 给出的签名包，且未签名包必须就是本版本审核的那一个。
     */
    public function reconcile(int $limit = 200): array
    {
        $out = ['replayed' => 0, 'polled' => 0, 'resent' => 0];
        $rows = DB::table('mkl_reviews')->where('updated_at', '<=', now()->subMinute())
            ->where(fn ($q) => $q->where(fn ($w) => $w->where('status', 'RUNNING')->whereIn('stage', ['MACHINE_REVIEW', 'SMOKE_INSTALL', 'UPGRADE_DRILL']))->orWhere('stage', 'SIGNING'))
            ->orderBy('updated_at')->limit($limit)->get();
        foreach ($rows as $r) {
            try {
                [$kind, $task] = match ($r->stage) {
                    'MACHINE_REVIEW' => ['verify.done', $r->verify_task_id],
                    'SMOKE_INSTALL' => ['smoke.done', $r->smoke_task_id],
                    'UPGRADE_DRILL' => ['drill.done', $r->drill_task_id],
                    default => ['sign.done', $r->sign_task_id],
                };
                if ($r->status === 'SIGN_FAILED') {
                    $logs = DB::table('mkl_review_logs')->where('review_id', $r->id)->where('event', 'sign_failed')->orderByDesc('id')->pluck('data')->map(fn ($d) => ! empty(Clock::decode($d)['unsent']));
                    if ($logs->first() === true && $logs->filter()->count() < 10) {
                        $this->requestSign($r);
                        $out['resent']++;
                    }
                } elseif ($r->status === 'SIGNING' && (string) $task === '') {
                    $this->requestSign($r);
                    $out['resent']++;
                } elseif ((string) $task !== '' && $this->catchUp($kind, (string) $task)) {
                    $out['replayed']++;
                } elseif ($r->status === 'SIGNING' && (string) $task !== '') {
                    $out['polled'] += $this->pollSign($r) ? 1 : 0;
                }
            } catch (\Throwable $x) {
                Log::warning('listing.reconcile_failed', ['review_id' => $r->id, 'error' => $x->getMessage()]);
            }
        }

        return $out;
    }

    private function pollSign(object $r): bool
    {
        try {
            $t = $this->installer->task((string) $r->sign_task_id);
        } catch (MarketException $e) {
            if ($e->errorCode !== 'UPSTREAM_NOT_SUPPORTED') {
                return false; // installer 暂时不可用：下一轮再问
            }
            $t = ['status' => 'FAILED', 'result' => ['message' => 'installer 上没有这个签名任务']];
        }
        $status = strtoupper((string) ($t['status'] ?? ''));
        if (in_array($status, ['', 'PENDING', 'RUNNING', 'COMPENSATING'], true)) {
            return false;
        }
        $d = (array) ($t['result'] ?? []);
        $data = ['passed' => false, 'status' => 'FAILED', 'error' => mb_substr((string) ($d['message'] ?? $t['error'] ?? $status), 0, 300)];
        if ($status === 'SUCCEEDED') {
            $unsigned = strtolower((string) ($d['unsigned_sha256'] ?? ''));
            $signed = strtolower((string) ($d['package_sha256'] ?? ''));
            $cur = strtolower((string) DB::table('mkt_product_versions')->where('id', $r->version_id)->value('package_sha256'));
            $match = $unsigned !== '' && ($cur === $unsigned || $cur === $signed); // 等于 $signed = 上次处理到一半，sha 已经换过
            $data = $match && preg_match('/^[0-9a-f]{64}$/', $signed) ? array_diff_key($d, ['outcome' => 1]) : ['error' => '签名结果对不上本版本的包'] + $data;
        }
        $this->onInstallerEvent('installer.sign.done', ['task_id' => (string) $r->sign_task_id, 'data' => $data]);

        return true;
    }

    public function retrySign(int $id): array
    {
        $r = $this->row($id);
        if ($r->status !== 'SIGN_FAILED') {
            throw MarketException::stateConflict((string) $r->status, ['SIGN_FAILED'], '只有签名失败的单子能重试');
        }
        $this->requestSign($r);

        return $this->shape($id);
    }

    /** 驳回：标准原因码 + 说明 + 定位（表单 / 字段）；从未上架的还配额 */
    public function reject(int $id, string $code, string $reason, array $locate, int $operatorId, string $stage = 'MANUAL_REVIEW'): array
    {
        $r = $this->row($id);
        if (! in_array($r->status, ['RUNNING', 'MANUAL'], true)) {
            throw MarketException::stateConflict((string) $r->status, ['RUNNING', 'MANUAL'], '审核单已结束');
        }
        if (! in_array($code, self::REASON_CODES, true)) {
            throw MarketException::validation(['reason_code' => ['原因码不对']]);
        }
        DB::table('mkl_reviews')->where('id', $id)->update(['reason_code' => $code, 'reason' => mb_substr($reason, 0, 500), 'locate' => Clock::json($locate ?: null),
            'reviewer_id' => $operatorId ?: null, 'updated_at' => now()]);
        $this->log($id, $stage, 'rejected', ['code' => $code, 'reason' => $reason, 'locate' => $locate], $operatorId);
        if ($r->version_id) {
            $this->sm->versionTransition((int) $r->version_id, 'REJECTED', $code.'：'.$reason, $operatorId ?: null, ['review_id' => $id]);
        }
        $p = $this->catalog->product((int) $r->product_id);
        if ($p !== null && $p['status'] === 'IN_REVIEW') {
            $this->sm->transition((int) $r->product_id, 'REJECTED', $code.'：'.$reason, $operatorId ?: null, ['review_id' => $id]);
            if (empty($p['first_listed_at'])) {
                $this->quota->release((int) $r->product_id, 'rejected'); // 草稿与已驳回不占配额（M2 §1.1）
            }
        }
        $this->close($id, 'REJECTED', 'DONE');
        if ((int) $r->owner_partner_id > 0) {
            $this->partnerEvent('market.review.rejected', 'rv:'.$id, ['partner_subject_id' => (int) $r->owner_partner_id, 'membership_id' => $p['listing_role_id'] ?? null,
                'product_id' => (int) $r->product_id, 'review_no' => $r->review_no, 'reason_code' => $code, 'reason_group' => in_array($code, self::SECURITY_REASONS, true) ? 'SECURITY' : 'OTHER',
                'security' => in_array($code, self::SECURITY_REASONS, true)]);
        }
        $this->tellOwner($r, '「'.($p['title'] ?? '').'」审核未通过', $reason, 'rv-no:'.$id);

        return $this->shape($id);
    }

    /** 伙伴撤回：版本 WITHDRAWN；首次上架的商品回到 DRAFT */
    public function withdraw(int $productId, int $userId): array
    {
        $r = DB::table('mkl_reviews')->where('product_id', $productId)->where('open_key', 1)->first() ?? throw MarketException::stateConflict('NONE', ['IN_REVIEW'], '没有进行中的审核');
        if (! in_array($r->status, ['RUNNING', 'MANUAL'], true)) {
            throw MarketException::stateConflict((string) $r->status, ['RUNNING', 'MANUAL'], '已在签名，不能撤回');
        }
        if ($r->version_id) {
            $this->sm->versionTransition((int) $r->version_id, 'WITHDRAWN', '伙伴撤回', $userId);
        }
        $p = $this->catalog->product($productId);
        if ($p !== null && $p['status'] === 'IN_REVIEW') {
            $this->sm->transition($productId, 'DRAFT', '伙伴撤回审核', $userId);
            if (empty($p['first_listed_at'])) {
                $this->quota->release($productId, 'withdrawn');
            }
        }
        $this->log((int) $r->id, (string) $r->stage, 'withdrawn', [], $userId);
        $this->close((int) $r->id, 'WITHDRAWN', 'DONE');

        return $this->shape((int) $r->id);
    }

    /** G8：按 LSH 桶找候选，排除本伙伴自己的商品，取最大相似度 */
    public function fingerprintCheck(object $r, array $verifyData): array
    {
        $v = $this->catalog->version((int) $r->version_id);
        $inv = is_array($verifyData['inventory'] ?? null) ? $verifyData['inventory'] : (array) ($v['inventory'] ?? []); // Catalog::version 已解码成 inventory
        $fp = is_array($verifyData['fingerprint'] ?? null) && ($verifyData['fingerprint']['algo'] ?? '') === Fingerprint::ALGO ? $verifyData['fingerprint'] : Fingerprint::of($inv);
        $shingles = Fingerprint::shingles($inv);
        DB::table('mkl_fingerprints')->updateOrInsert(['version_id' => (int) $r->version_id], ['product_id' => (int) $r->product_id, 'owner_partner_id' => (int) $r->owner_partner_id,
            'algo' => $fp['algo'], 'size' => (int) $fp['size'], 'sig' => json_encode($fp['sig']), 'shingles' => json_encode($shingles, JSON_UNESCAPED_UNICODE), 'created_at' => now()]);
        DB::table('mkl_fingerprint_bands')->where('version_id', (int) $r->version_id)->delete();
        DB::table('mkl_fingerprint_bands')->insert(array_map(fn ($b) => ['band' => $b, 'product_id' => (int) $r->product_id, 'version_id' => (int) $r->version_id], $fp['bands']));
        $best = ['similarity' => 0.0, 'product_id' => null, 'version_id' => null, 'shared' => []];
        if ((int) $fp['size'] === 0) {
            return $best;
        }
        $cands = DB::table('mkl_fingerprint_bands as b')->join('mkt_products as p', 'p.id', '=', 'b.product_id')->whereIn('b.band', $fp['bands'])
            ->where('b.product_id', '<>', (int) $r->product_id)->whereIn('p.status', ['ON_SALE', 'PAUSED', 'APPROVED', 'IN_REVIEW', 'OFF_SHELF', 'LOCKED'])
            ->where(fn ($q) => (int) $r->owner_partner_id > 0 ? $q->where('p.owner_partner_id', '<>', (int) $r->owner_partner_id) : $q->where('p.owner_partner_id', '>', 0))
            ->distinct()->pluck('b.version_id')->all();
        foreach (array_slice($cands, 0, 200) as $vid) {
            $o = DB::table('mkl_fingerprints')->where('version_id', $vid)->first();
            if ($o === null) {
                continue;
            }
            $sim = Fingerprint::similarity($fp, ['algo' => $o->algo, 'size' => (int) $o->size, 'sig' => json_decode($o->sig, true)]);
            if ($sim > $best['similarity']) {
                $best = ['similarity' => $sim, 'product_id' => (int) $o->product_id, 'version_id' => (int) $vid,
                    'shared' => array_slice(array_values(array_intersect($shingles, (array) json_decode((string) $o->shingles, true))), 0, 50)];
            }
        }

        return $best;
    }

    public function latestShape(int $productId): ?array
    {
        $id = DB::table('mkl_reviews')->where('product_id', $productId)->max('id');

        return $id ? $this->shape((int) $id) : null;
    }

    public function shape(int $id, bool $withLogs = false): array
    {
        $r = $this->row($id);
        $out = ['id' => (int) $r->id, 'review_no' => $r->review_no, 'product_id' => (int) $r->product_id, 'version_id' => $r->version_id !== null ? (int) $r->version_id : null,
            'owner_partner_id' => (int) $r->owner_partner_id, 'kind' => $r->kind, 'level' => $r->level, 'diff_score' => $r->diff_score !== null ? (float) $r->diff_score : null,
            'stage' => $r->stage, 'status' => $r->status, 'similarity' => $r->similarity !== null ? (float) $r->similarity : null, 'similar_product_id' => $r->similar_product_id !== null ? (int) $r->similar_product_id : null,
            'flags' => Clock::decode($r->flags), 'reason_code' => $r->reason_code, 'reason' => $r->reason, 'locate' => Clock::decode($r->locate), 'reports' => Clock::decode($r->reports),
            'sla_due_at' => $r->sla_due_at, 'decided_at' => $r->decided_at, 'created_at' => (string) $r->created_at];
        if ($withLogs) {
            $out['logs'] = DB::table('mkl_review_logs')->where('review_id', $id)->orderBy('id')->get()->map(fn ($l) => ['stage' => $l->stage, 'event' => $l->event, 'data' => Clock::decode($l->data),
                'operator_id' => (int) $l->operator_id, 'at' => (string) $l->created_at])->all();
        }

        return $out;
    }

    private function afterVerify(object $r, bool $ok, array $d): void
    {
        $this->report($r, 'verify', $d);
        if (! $ok) {
            $code = $this->securityCode($d) ?? 'QUALITY';
            $this->reject((int) $r->id, $code, '机审未通过：'.mb_substr((string) ($d['summary'] ?? $d['message'] ?? '见机审报告'), 0, 200), (array) ($d['locate'] ?? []), 0, 'MACHINE_REVIEW');

            return;
        }
        $g8 = $this->fingerprintCheck($r, $d);
        $flags = Clock::decode($r->flags);
        if ($g8['similarity'] >= self::DUPLICATE) {
            $flags[] = 'DUPLICATE_SUSPECTED';
        } elseif ($g8['similarity'] >= self::SIMILAR) {
            $flags[] = 'SIMILAR';
        }
        if (! empty($d['warnings']) || strtolower((string) ($d['gates']['G3']['status'] ?? '')) === 'warn') {
            $flags[] = 'PII_WARN'; // G3 个人信息模式扫描只给 warn，人审确认
        }
        DB::table('mkl_reviews')->where('id', $r->id)->update(['similarity' => $g8['similarity'], 'similar_product_id' => $g8['product_id'], 'flags' => Clock::json(array_values(array_unique($flags))), 'updated_at' => now()]);
        $this->report($r, 'fingerprint', $g8);
        $this->log((int) $r->id, 'MACHINE_REVIEW', 'passed', ['similarity' => $g8['similarity'], 'similar_product_id' => $g8['product_id']]);
        $r = $this->row((int) $r->id);
        if ($r->level === 'MATERIAL') {
            // 资料变更免试装：版本状态机要求依次经过 SMOKE_INSTALL
            $this->sm->versionTransition((int) $r->version_id, 'SMOKE_INSTALL', '资料变更免试装');
            $this->sm->versionTransition((int) $r->version_id, 'MANUAL_REVIEW', '资料变更免试装');
            $this->toManual((int) $r->id);

            return;
        }
        $this->sm->versionTransition((int) $r->version_id, 'SMOKE_INSTALL', '机审通过：试装');
        $task = $this->task('smoke_install', $r, []); // 不指定沙箱：installer 用 MARKET_REVIEW_ORIGIN_COMPANY_ID 自建、用完销毁
        if ($task === null) {
            return;
        }
        DB::table('mkl_reviews')->where('id', $r->id)->update(['stage' => 'SMOKE_INSTALL', 'smoke_task_id' => $task, 'updated_at' => now()]);
        $this->catchUp('smoke.done', $task);
    }

    private function afterSmoke(object $r, bool $ok, array $d): void
    {
        $this->report($r, 'smoke', $d);
        if (! $ok) {
            $this->reject((int) $r->id, $this->securityCode($d) ?? 'QUALITY', '试装未通过：'.mb_substr((string) ($d['summary'] ?? $d['message'] ?? '见试装日志'), 0, 200), (array) ($d['locate'] ?? []), 0, 'SMOKE_INSTALL');

            return;
        }
        $this->log((int) $r->id, 'SMOKE_INSTALL', 'passed', ['g5' => $d['g5']['status'] ?? null, 'g6' => $d['g6']['status'] ?? null]);
        if (! (bool) config('market.review_g6_complete', false)) {
            // MI §3⑤：G6 冒烟目前只查对象能读回，样例数据 / 审批 / 打印 / 数据流 / AI 用例都是 not_run——一律给人审打标记，提醒看包结构预览把关；
            // MI 补齐执行口后把 market.review_g6_complete 配成 true 即去掉该标记
            $flags = Clock::decode(DB::table('mkl_reviews')->where('id', $r->id)->value('flags'));
            $flags[] = 'G6_PARTIAL';
            DB::table('mkl_reviews')->where('id', $r->id)->update(['flags' => Clock::json(array_values(array_unique($flags))), 'updated_at' => now()]);
        }
        $prev = DB::table('mkt_product_versions')->where('product_id', $r->product_id)->whereIn('review_status', ['RELEASED', 'SUPERSEDED'])->orderByDesc('version_no')->first();
        if ($prev !== null) {
            $this->sm->versionTransition((int) $r->version_id, 'UPGRADE_DRILL', '试装通过：升级演练');
            $task = $this->task('upgrade_drill', $r, ['previous_sha256' => $prev->package_sha256, 'from_version_id' => (int) $prev->id]);
            if ($task !== null) {
                DB::table('mkl_reviews')->where('id', $r->id)->update(['stage' => 'UPGRADE_DRILL', 'drill_task_id' => $task, 'updated_at' => now()]);
                $this->catchUp('drill.done', $task);
            }

            return;
        }
        $this->sm->versionTransition((int) $r->version_id, 'MANUAL_REVIEW', '试装通过：人审');
        $this->toManual((int) $r->id);
    }

    private function afterDrill(object $r, bool $ok, array $d): void
    {
        $this->report($r, 'drill', $d);
        if (! $ok) {
            $this->reject((int) $r->id, 'QUALITY', '升级演练未通过：'.mb_substr((string) ($d['summary'] ?? $d['message'] ?? '见演练日志'), 0, 200), (array) ($d['locate'] ?? []), 0, 'UPGRADE_DRILL');

            return;
        }
        $this->log((int) $r->id, 'UPGRADE_DRILL', 'passed', []);
        $this->sm->versionTransition((int) $r->version_id, 'MANUAL_REVIEW', '升级演练通过：人审');
        $this->toManual((int) $r->id);
    }

    private function afterSign(object $r, bool $ok, array $d): void
    {
        if (! $ok) {
            DB::table('mkl_reviews')->where('id', $r->id)->update(['status' => 'SIGN_FAILED', 'updated_at' => now()]);
            $this->log((int) $r->id, 'SIGNING', 'sign_failed', $d);

            return;
        }
        if ($r->status === 'RELEASED') {
            return;
        }
        // 签名改变 sha（MI §3③）：版本换成签名包的 sha，未签名 sha 留在打包记录；客户安装 / 升级 / 验签都按签名包
        $signed = strtolower((string) $d['package_sha256']);
        $unsigned = strtolower((string) ($d['unsigned_sha256'] ?? ''));
        $pin = $this->pinned($r);
        if ($this->swapped($r, $signed) || ($unsigned !== '' && $pin !== '' && $unsigned !== $pin)) {
            $this->void($r, '签名的包不是审核通过的那一个，这次审核作废，请重新提审');

            return;
        }
        DB::table('mkt_product_versions')->where('id', $r->version_id)->update(['package_sha256' => $signed, 'signed_at' => now(),
            'key_id' => isset($d['key_id']) ? mb_substr((string) $d['key_id'], 0, 64) : null, 'is_major' => $r->level === 'MAJOR', 'updated_at' => now()]);
        $bq = fn () => DB::table('mkl_builds')->where('version_id', $r->version_id)->where('package_sha256', strtolower((string) ($d['unsigned_sha256'] ?? '')));
        $bq()->update(['signed_sha256' => $signed, 'updated_at' => now()]);
        ! empty($d['content_hash']) && $bq()->whereNull('content_hash')->update(['content_hash' => mb_substr((string) $d['content_hash'], 0, 64)]);
        $this->report($r, 'sign', array_intersect_key($d, array_flip(['unsigned_sha256', 'package_sha256', 'key_id', 'content_hash', 'size', 'encrypted'])));
        $this->sm->versionTransition((int) $r->version_id, 'RELEASED', '签名完成', null, ['review_id' => (int) $r->id]);
        $p = $this->catalog->product((int) $r->product_id);
        if ($p !== null && $p['status'] === 'IN_REVIEW') {
            $this->sm->transition((int) $r->product_id, 'APPROVED', '审核通过', null, ['review_id' => (int) $r->id]);
        }
        $this->log((int) $r->id, 'SIGNING', 'released', ['key_id' => $d['key_id'] ?? null]);
        $this->close((int) $r->id, 'RELEASED', 'DONE');
        $this->tellOwner($r, '「'.($p['title'] ?? '').'」新版本审核通过', $p !== null && $p['status'] === 'APPROVED' ? '可以在「商品管理」上架了' : '新版本已发布，已购企业会收到升级提示', 'rv-ok:'.$r->id);
    }

    private function toManual(int $id): void
    {
        $r = $this->row($id);
        $hours = $r->level === 'MINOR' ? 4 : 48; // 小版本 4 工作小时；其余 2 个工作日（按自然时折算，人审队列按 SLA 排序）
        DB::table('mkl_reviews')->where('id', $id)->update(['stage' => 'MANUAL_REVIEW', 'status' => 'MANUAL', 'sla_due_at' => Clock::ts(Clock::now()->addHours($hours)), 'updated_at' => now()]);
        $this->log($id, 'MANUAL_REVIEW', 'queued', ['sla_hours' => $hours]);
        foreach ((array) config('market.platform_company_ids', []) as $cid) {
            $this->notifier->todo('market.review', (int) $cid, null, '商品待人审：'.$r->review_no, '/platform-manage/market-reviews?id='.$id, 'mkl-review:'.$id);
        }
    }

    private function task(string $type, object $r, array $payload): ?string
    {
        $v = $this->catalog->version((int) $r->version_id);
        try {
            // 审核类任务 company_id 可为 0（MI §4 MA 一节）：不占伙伴企业的写锁
            $t = $this->installer->createTask(['task_type' => $type, 'company_id' => 0, 'version_id' => (int) $r->version_id, 'package_sha256' => $v['package_sha256'] ?? null,
                'payload' => $payload + ['review_id' => (int) $r->id, 'product_id' => (int) $r->product_id], 'idempotency_key' => 'mkl:'.$type.':'.$r->id]);

            return (string) $t['task_id'];
        } catch (MarketException $e) {
            // installer 暂时不可用：审核单停在本阶段（RUNNING），平台在审核页「重跑本阶段」
            $this->log((int) $r->id, strtoupper($type), 'task_failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    /** 平台「重跑本阶段」：installer 故障导致任务没建成时用 */
    public function rerun(int $id): array
    {
        $r = $this->row($id);
        if ($r->status !== 'RUNNING') {
            throw MarketException::stateConflict((string) $r->status, ['RUNNING'], '只有进行中的单子能重跑');
        }
        if (\App\Modules\SiteItems\Support\SiteTypes::handlesProduct((int) $r->product_id)) { // Q1：官网素材重跑自动检查
            return app(\App\Modules\SiteItems\Services\SiteReview::class)->rerun($r);
        }
        [$type, $col] = match ($r->stage) {
            'MACHINE_REVIEW' => ['package_verify', 'verify_task_id'],
            'SMOKE_INSTALL' => ['smoke_install', 'smoke_task_id'],
            'UPGRADE_DRILL' => ['upgrade_drill', 'drill_task_id'],
            default => throw MarketException::stateConflict((string) $r->stage, [], '本阶段不能重跑'),
        };
        $n = (int) DB::table('mkl_review_logs')->where('review_id', $id)->where('event', 'rerun')->count() + 1;
        $v = $this->catalog->version((int) $r->version_id);
        $extra = [];
        if ($type === 'upgrade_drill') {
            $extra['previous_sha256'] = DB::table('mkt_product_versions')->where('product_id', $r->product_id)->whereIn('review_status', ['RELEASED', 'SUPERSEDED'])->orderByDesc('version_no')->value('package_sha256');
        } elseif ($type === 'package_verify') {
            $extra = array_filter(['build_id' => DB::table('mkl_builds')->where('version_id', $r->version_id)->orderByDesc('id')->value('installer_build_id')]);
        }
        $t = $this->installer->createTask(['task_type' => $type, 'company_id' => 0, 'version_id' => (int) $r->version_id, 'package_sha256' => $v['package_sha256'] ?? null,
            'payload' => $extra + ['review_id' => $id, 'product_id' => (int) $r->product_id], 'idempotency_key' => 'mkl:'.$type.':'.$id.':r'.$n]);
        DB::table('mkl_reviews')->where('id', $id)->update([$col => (string) $t['task_id'], 'updated_at' => now()]);
        $this->log($id, (string) $r->stage, 'rerun', ['task_id' => $t['task_id']]);
        $this->catchUp(['package_verify' => 'verify.done', 'smoke_install' => 'smoke.done', 'upgrade_drill' => 'drill.done'][$type], (string) $t['task_id']);

        return $this->shape($id);
    }

    private function rollbackOpen(int $id, array $p, array $version, bool $firstListing, string $why): void
    {
        DB::table('mkl_reviews')->where('id', $id)->delete();
        DB::table('mkl_review_logs')->where('review_id', $id)->delete();
        $this->sm->versionTransition((int) $version['id'], 'WITHDRAWN', '机审任务没建成：'.$why);
        $this->sm->versionTransition((int) $version['id'], 'DRAFT', '退回草稿，可重新提审');
        if ($firstListing) {
            $this->sm->transition((int) $p['id'], 'DRAFT', '机审任务没建成');
        }
    }

    private function securityCode(array $d): ?string
    {
        // MI 事件只带闸门摘要 gates{G1..G4:{status,count}}：G2 泄漏 → DATA_RESIDUE；G4 脚本 / 外链 → SCRIPT
        $gates = (array) ($d['gates'] ?? []);
        $failed = static fn (string $g) => in_array(strtolower((string) ($gates[$g]['status'] ?? '')), ['failed', 'fail', 'error', 'blocked'], true);
        if ($failed('G2')) {
            return 'DATA_RESIDUE';
        }
        if ($failed('G4')) {
            return 'SCRIPT';
        }
        foreach ((array) ($d['items'] ?? []) as $it) {
            $g = strtoupper((string) ($it['gate'] ?? $it['category'] ?? ''));
            if (in_array($g, ['G2', 'LEAK', 'DATA_RESIDUE'], true)) {
                return 'DATA_RESIDUE';
            }
            if (in_array($g, ['G4', 'SCRIPT', 'CONTENT', 'MALICIOUS_LINK'], true) && ($it['level'] ?? 'error') === 'error') {
                return 'SCRIPT';
            }
        }

        return null;
    }

    private function report(object $r, string $key, array $data): void
    {
        $rep = Clock::decode(DB::table('mkl_reviews')->where('id', $r->id)->value('reports'));
        $rep[$key] = array_diff_key($data, ['inventory' => 1, 'fingerprint' => 1]);
        DB::table('mkl_reviews')->where('id', $r->id)->update(['reports' => Clock::json($rep), 'updated_at' => now()]);
    }

    private function close(int $id, string $status, string $stage): void
    {
        DB::table('mkl_reviews')->where('id', $id)->update(['status' => $status, 'stage' => $stage, 'open_key' => null, 'decided_at' => now(), 'updated_at' => now()]);
        app(Notifier::class)->resolveTodo('mkl-review:'.$id);
    }

    private function row(int $id): object
    {
        return DB::table('mkl_reviews')->where('id', $id)->first() ?? throw MarketException::notFound('审核单不存在');
    }

    private function log(int $id, string $stage, string $event, array $data = [], int $operatorId = 0): void
    {
        DB::table('mkl_review_logs')->insert(['review_id' => $id, 'stage' => mb_substr($stage, 0, 20), 'event' => $event, 'data' => Clock::json($data ?: null), 'operator_id' => $operatorId, 'created_at' => now()]);
    }

    private function tellOwner(object $r, string $title, string $content, string $ref): void
    {
        if ((int) $r->owner_company_id > 0) {
            $this->notifier->notify('market.listing.review', [['company_id' => (int) $r->owner_company_id, 'role' => 'SUPER_ADMIN']],
                ['title' => $title, 'content' => mb_substr($content, 0, 300), 'link' => '/partner-center/works?product='.$r->product_id, 'ref' => $ref]);
        }
    }

    public function partnerEvent(string $type, string $key, array $payload): void
    {
        $this->outbox->enqueue('PARTNER_EVENT', ['event_uid' => 'mb:'.$type.':'.$key, 'type' => $type, 'payload' => $payload + ['occurred_at' => now()->toIso8601String()]], 'pe:'.$type.':'.$key);
    }
}
