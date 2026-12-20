<?php

namespace App\Modules\SiteItems\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Core\Services\Notifier;
use App\Modules\Listing\Services\ReviewPipeline;
use App\Modules\SiteItems\Support\SiteTypes;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 官网素材的审核分支（契约 29 J3）：复用 MB 审核单、人审、双人（提审人不能自审）、驳回原因码、配额、评分事件，
 * 只把 installer 的四段（package_verify / smoke_install / upgrade_drill / package_sign）换成：
 *   提审 → 自动检查（重读存储的包、核 sha、本地规则 + Q2 校验 + Q2 预览三套官方主题 × 电脑 / 手机）→ 人审（审核页看「官网素材」预览）→ 通过即 RELEASED（不签名）。
 * 挂点（ReviewPipeline 里只加了 if 行）：open() 进 MACHINE_REVIEW 后 → afterOpen；approve() 版本 APPROVED 后 → release；rerun() → rerun。
 * 新版本 = 新版本再审；已购客户是否升级由 site-service 决定（site-licenses 给出最新版本，不强制覆盖）。
 */
final class SiteReview
{
    public function __construct(
        private readonly SitePackages $packages,
        private readonly ProductStateMachine $sm,
        private readonly Catalog $catalog,
        private readonly Notifier $notifier,
    ) {}

    public static function handles(array|object|null $p): bool
    {
        return SiteTypes::handles($p);
    }

    /** 审核单已建、版本已进 MACHINE_REVIEW：跑自动检查 → 驳回或转人审。Q2 暂时不可用：停在本阶段，平台「重跑本阶段」 */
    public function afterOpen(int $reviewId, array $p, array $version): array
    {
        $pipeline = app(ReviewPipeline::class);
        $flags = ['SITE_ITEM'];
        $row = $this->packages->forVersion((int) $version['id']);
        if ($row === null) {
            return $pipeline->reject($reviewId, 'QUALITY', '没有找到这个版本的官网素材包，请重新上传', [], 0, 'MACHINE_REVIEW');
        }
        try {
            $bytes = $this->packages->bytes($row);
        } catch (MarketException $e) {
            return $pipeline->reject($reviewId, 'SECURITY', '素材包文件校验失败：'.$e->getMessage(), [], 0, 'MACHINE_REVIEW');
        }
        if (! hash_equals((string) $version['package_sha256'], (string) $row->sha256)) {
            return $pipeline->reject($reviewId, 'SECURITY', '版本登记的包与存储的包不一致', [], 0, 'MACHINE_REVIEW');
        }
        try {
            $res = $this->packages->runChecks((string) $row->kind, $bytes, true);
        } catch (MarketException $e) {
            if ($e->errorCode === 'SITE_KIT_UNAVAILABLE') {
                $this->log($reviewId, 'MACHINE_REVIEW', 'task_failed', ['error' => $e->getMessage()]);

                return $pipeline->shape($reviewId);
            }
            throw $e;
        }
        $report = array_diff_key($res, ['files' => 1, 'meta' => 1]);
        DB::table('mks_site_packages')->where('id', $row->id)->update(['check_status' => $res['status'], 'check_report' => Clock::json($report), 'checked_at' => now(), 'updated_at' => now()]);
        $this->report($reviewId, 'site_check', $report);
        if (! $res['ok']) {
            $codes = array_column($res['errors'], 'code');
            $security = array_intersect($codes, ['file_type', 'symlink', 'bad_path', 'tag_script', 'event_attr', 'protocol', 'raw_output', 'tag_forbidden', 'css_forbidden', 'css_url', 'css_escape', 'external_ref', 'behavior', 'zip_bomb']) !== [];
            $first = $res['errors'][0] ?? ['message' => '见检查报告', 'path' => ''];

            return $pipeline->reject($reviewId, $security ? 'SCRIPT' : 'QUALITY', '自动检查未通过：'.mb_substr((string) $first['message'], 0, 180),
                ['items' => array_slice($res['errors'], 0, 20)], 0, 'MACHINE_REVIEW');
        }
        if ($res['status'] === 'STUB') {
            $flags[] = 'KIT_STUB'; // Q2 校验没上线：人审要更仔细看模板与样式
        }
        if (($res['preview']['source'] ?? 'stub') !== 'remote') {
            $flags[] = 'PREVIEW_UNAVAILABLE';
        }
        if ($res['warnings'] !== []) {
            $flags[] = 'SITE_WARN';
        }
        // G8 的简化版：同一个包（sha）已经在别的伙伴商品上过审 → 疑似重复上架
        $dup = DB::table('mks_site_packages as s')->join('mkt_products as p', 'p.id', '=', 's.product_id')->where('s.sha256', $row->sha256)->where('s.product_id', '<>', (int) $p['id'])
            ->where('p.owner_partner_id', '<>', (int) $p['owner_partner_id'])->value('s.product_id');
        $upd = ['updated_at' => now()];
        if ($dup) {
            $flags[] = 'DUPLICATE_SUSPECTED';
            $upd += ['similarity' => 1, 'similar_product_id' => (int) $dup];
        }
        $old = Clock::decode(DB::table('mkl_reviews')->where('id', $reviewId)->value('flags'));
        DB::table('mkl_reviews')->where('id', $reviewId)->update($upd + ['flags' => Clock::json(array_values(array_unique(array_merge($old, $flags))))]);
        $this->log($reviewId, 'MACHINE_REVIEW', 'passed', ['site_check' => $res['status'], 'warnings' => count($res['warnings'])]);
        // 版本状态机要求依次经过 SMOKE_INSTALL：官网素材没有试装，审核页的「官网素材预览」代替
        $this->sm->versionTransition((int) $version['id'], 'SMOKE_INSTALL', '官网素材免试装');
        $this->sm->versionTransition((int) $version['id'], 'MANUAL_REVIEW', '官网素材自动检查通过：人审');
        $this->toManual($reviewId);

        return $pipeline->shape($reviewId);
    }

    /** 人审通过（版本已 APPROVED）：不签名，直接 RELEASED；首次上架的商品 IN_REVIEW → APPROVED */
    public function release(object $r, int $reviewerId): array
    {
        $this->sm->versionTransition((int) $r->version_id, 'RELEASED', '官网素材人审通过', $reviewerId ?: null, ['review_id' => (int) $r->id]);
        DB::table('mkt_product_versions')->where('id', $r->version_id)->update(['is_major' => $r->level === 'MAJOR', 'updated_at' => now()]);
        $p = $this->catalog->product((int) $r->product_id);
        if ($p !== null && $p['status'] === 'IN_REVIEW') {
            $this->sm->transition((int) $r->product_id, 'APPROVED', '审核通过', $reviewerId ?: null, ['review_id' => (int) $r->id]);
        }
        $this->log((int) $r->id, 'MANUAL_REVIEW', 'released', ['site_item' => true], $reviewerId);
        DB::table('mkl_reviews')->where('id', $r->id)->update(['status' => 'RELEASED', 'stage' => 'DONE', 'open_key' => null, 'decided_at' => now(), 'updated_at' => now()]);
        $this->notifier->resolveTodo('mkl-review:'.$r->id);
        if ((int) $r->owner_company_id > 0) {
            $fresh = $this->catalog->product((int) $r->product_id);
            $this->notifier->notify('market.listing.review', [['company_id' => (int) $r->owner_company_id, 'role' => 'SUPER_ADMIN']], [
                'title' => '「'.($p['title'] ?? '').'」审核通过', 'content' => ($fresh['status'] ?? '') === 'APPROVED' ? '可以在「商品管理」上架了' : '新版本已发布，已购企业可以在官网后台选择升级',
                'link' => '/partner-center/market-works?product='.$r->product_id, 'ref' => 'rv-ok:'.$r->id]);
        }

        return app(ReviewPipeline::class)->shape((int) $r->id);
    }

    /** 平台「重跑本阶段」：只有自动检查阶段（Q2 当时不可用）能重跑 */
    public function rerun(object $r): array
    {
        if ($r->stage !== 'MACHINE_REVIEW' || $r->status !== 'RUNNING') {
            throw MarketException::stateConflict((string) $r->stage, ['MACHINE_REVIEW'], '本阶段不能重跑');
        }
        $p = $this->catalog->product((int) $r->product_id) ?? throw MarketException::productNotFound();
        $v = $this->catalog->version((int) $r->version_id) ?? throw MarketException::notFound('版本不存在');
        $this->log((int) $r->id, 'MACHINE_REVIEW', 'rerun', ['site_item' => true]);

        return $this->afterOpen((int) $r->id, $p, $v);
    }

    /** 同 ReviewPipeline::toManual（那边是 private）：人审 SLA、平台待办（ref 相同，close / release 时一并消掉） */
    private function toManual(int $id): void
    {
        $r = DB::table('mkl_reviews')->where('id', $id)->first();
        $hours = $r->level === 'MINOR' ? 4 : 48;
        DB::table('mkl_reviews')->where('id', $id)->update(['stage' => 'MANUAL_REVIEW', 'status' => 'MANUAL', 'sla_due_at' => Clock::ts(Clock::now()->addHours($hours)), 'updated_at' => now()]);
        $this->log($id, 'MANUAL_REVIEW', 'queued', ['sla_hours' => $hours]);
        foreach ((array) config('market.platform_company_ids', []) as $cid) {
            $this->notifier->todo('market.review', (int) $cid, null, '官网素材待人审：'.$r->review_no, '/platform-manage/market-reviews?id='.$id, 'mkl-review:'.$id);
        }
    }

    private function report(int $id, string $key, array $data): void
    {
        $rep = Clock::decode(DB::table('mkl_reviews')->where('id', $id)->value('reports'));
        $rep[$key] = $data;
        DB::table('mkl_reviews')->where('id', $id)->update(['reports' => Clock::json($rep), 'updated_at' => now()]);
    }

    private function log(int $id, string $stage, string $event, array $data = [], int $operatorId = 0): void
    {
        DB::table('mkl_review_logs')->insert(['review_id' => $id, 'stage' => mb_substr($stage, 0, 20), 'event' => $event, 'data' => Clock::json($data ?: null), 'operator_id' => $operatorId, 'created_at' => now()]);
    }
}
