<?php

namespace App\Modules\Discovery\Services;

use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Outbox;
use App\Modules\Discovery\Support\Text;
use App\Support\AuditLogger;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 评价（M1 §5.7）：
 *   谁能评   本企业有该商品的非试用授权，且软件安装 ≥ 7 天（组合按授权起算 7 天）；服务要工单已验收；免费商品同样可评；主人企业不能评自己
 *   评几次   每企业每商品每个大版本 1 条主评 + 1 次追评
 *   机审     联系方式 / 敏感词命中 → PENDING 待人审（不直接拒，避免误伤）；其余直接 PUBLISHED
 *   计分     同企业 180 天内只算一份（counted=false 的照常展示，但不进星级与伙伴评分）；伙伴评分的关联企业判定在 partner（P4）
 *   主人     每条可回复 1 次；不能删、不能折叠差评；可举报恶意评价，平台判定成立才隐藏（留痕）
 *   事件     counted 且已发布的评价发 market.rating.submitted → partner（Outbox，幂等键 = review id）
 */
final class Reviews
{
    public const INSTALL_DAYS = 7;

    public const COUNT_WINDOW_DAYS = 180;

    public const REPORT_REASONS = ['ABUSE', 'FAKE', 'COMPETITOR', 'IRRELEVANT', 'PRIVACY', 'OTHER'];

    public function __construct(private readonly Outbox $outbox, private readonly Ranker $ranker, private readonly Notifier $notifier) {}

    /** @return array{ok: bool, reason: ?string, major_version: string, used_days: ?int, existing_id: ?int} */
    public function eligibility(int $companyId, array $p): array
    {
        $major = $this->majorVersion($p);
        $existing = DB::table('mks_reviews')->where('product_id', $p['id'])->where('company_id', $companyId)->where('major_version', $major)->value('id');
        $out = ['ok' => false, 'reason' => null, 'major_version' => $major, 'used_days' => null, 'existing_id' => $existing !== null ? (int) $existing : null];
        if ((int) $p['owner_company_id'] === $companyId) {
            return ['reason' => 'OWNER_CANNOT_REVIEW'] + $out;
        }
        if ($existing !== null) {
            return ['reason' => 'ALREADY_REVIEWED'] + $out;
        }
        $lic = DB::table('lic_licenses')->where('company_id', $companyId)->where('product_id', $p['id'])->where('type', '<>', 'TRIAL')
            ->whereNotIn('state', ['REFUNDED', 'REVOKED'])->orderBy('starts_at')->first();
        if ($lic === null) {
            return ['reason' => 'NOT_PURCHASED'] + $out;
        }
        $now = Clock::now();
        if ($p['product_type'] === 'SERVICE') {
            $accepted = Schema::hasTable('mkv_work_orders') && DB::table('mkv_work_orders')->where('company_id', $companyId)->where('product_id', $p['id'])->whereNotNull('accepted_at')->exists();

            return $accepted ? ['ok' => true] + $out : ['reason' => 'SERVICE_NOT_ACCEPTED'] + $out;
        }
        $since = DB::table('lic_installations')->where('company_id', $companyId)->where('product_id', $p['id'])->whereNotNull('installed_at')->min('installed_at');
        if ($since === null && in_array($p['product_type'], ['BUNDLE', 'AI_TOOL'], true)) {
            // 组合（子项各自安装）与 AI 小工具（开通即用）按授权起算
            $since = $lic->starts_at ?? $lic->created_at;
        }
        if ($since === null) {
            return ['reason' => 'NOT_INSTALLED'] + $out;
        }
        $days = (int) floor($now->diffInDays(Clock::parse((string) $since) ?? $now, true));
        $out['used_days'] = $days;

        return $days >= self::INSTALL_DAYS ? ['ok' => true, 'license_id' => (int) $lic->id] + $out : ['reason' => 'USED_LESS_THAN_7_DAYS'] + $out;
    }

    public function create(array $p, int $companyId, int $userId, array $in): array
    {
        $e = $this->eligibility($companyId, $p);
        if (! $e['ok']) {
            throw new MarketException('REVIEW_NOT_ALLOWED', self::reasonText((string) $e['reason']), $e['reason'] === 'ALREADY_REVIEWED' ? 409 : 403, ['reason' => $e['reason']]);
        }
        $hits = Text::moderate($in['content'] ?? null);
        // 同企业 180 天只算一份：此前 180 天内已有计分评价（上一个大版本）→ 这条不计分
        $recent = DB::table('mks_reviews')->where('product_id', $p['id'])->where('company_id', $companyId)->where('counted', true)
            ->where('created_at', '>=', Clock::now()->subDays(self::COUNT_WINDOW_DAYS))->exists();
        $badges = array_filter(['used_days' => $e['used_days'], 'industry' => isset($in['industry']) ? mb_substr((string) $in['industry'], 0, 32) : null], static fn ($v) => $v !== null);
        try {
            $id = (int) DB::table('mks_reviews')->insertGetId([
                'product_id' => $p['id'], 'owner_partner_id' => (int) $p['owner_partner_id'], 'company_id' => $companyId, 'user_id' => $userId, 'license_id' => $e['license_id'] ?? null,
                'major_version' => $e['major_version'], 'stars' => (int) $in['stars'], 'dims' => Clock::json(array_intersect_key((array) ($in['dims'] ?? []), array_flip(['ease', 'match', 'response']))),
                'content' => $in['content'] ?? null, 'images' => Clock::json(array_slice((array) ($in['images'] ?? []), 0, 9)), 'badges' => Clock::json($badges),
                'status' => $hits === [] ? 'PUBLISHED' : 'PENDING', 'moderation' => $hits === [] ? null : implode(',', $hits), 'counted' => ! $recent,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException) {
            throw new MarketException('REVIEW_NOT_ALLOWED', '本企业已评价过这个版本', 409, ['reason' => 'ALREADY_REVIEWED']);
        }
        $hits === [] ? $this->published($id) : $this->platformTodo('market.feedback', '有评价待人审', '/platform-manage/market-feedback?review='.$id, 'mks:review:'.$id);

        return $this->shape($id, $companyId);
    }

    /** 追评：每条主评一次 */
    public function append(int $id, int $companyId, string $content): array
    {
        $rv = $this->mine($id, $companyId);
        if ($rv->append_content !== null) {
            throw MarketException::stateConflict('APPENDED', [], '已经追评过了');
        }
        $hits = Text::moderate($content);
        DB::table('mks_reviews')->where('id', $id)->update(['append_content' => $content, 'appended_at' => now(), 'updated_at' => now()]
            + ($hits !== [] && $rv->status === 'PUBLISHED' ? ['status' => 'PENDING', 'moderation' => implode(',', $hits)] : []));
        $hits !== [] && $this->ranker->refreshRating((int) $rv->product_id);

        return $this->shape($id, $companyId);
    }

    /** 主人回复（伙伴主人或平台自营由平台回复）：一次，不可改 */
    public function reply(int $id, int $ownerPartnerId, int $userId, string $content): array
    {
        $rv = DB::table('mks_reviews')->where('id', $id)->first();
        if ($rv === null || (int) $rv->owner_partner_id !== $ownerPartnerId || ! in_array($rv->status, ['PUBLISHED', 'PENDING'], true)) {
            throw MarketException::notFound('评价不存在');
        }
        if (Text::moderate($content) !== []) {
            throw MarketException::validation(['content' => ['回复里不能留联系方式或敏感内容']]);
        }
        $n = DB::table('mks_reviews')->where('id', $id)->whereNull('reply')->update(['reply' => $content, 'replied_by' => $userId, 'replied_at' => now(), 'updated_at' => now()]);
        if ($n === 0) {
            throw MarketException::stateConflict('REPLIED', [], '每条评价只能回复一次');
        }

        return $this->shape($id);
    }

    /** 有用：每人一次（幂等） */
    public function helpful(int $id, int $companyId, int $userId): array
    {
        $rv = DB::table('mks_reviews')->where('id', $id)->where('status', 'PUBLISHED')->first() ?? throw MarketException::notFound('评价不存在');
        $n = DB::table('mks_review_helpful')->insertOrIgnore(['review_id' => $id, 'company_id' => $companyId, 'user_id' => $userId, 'created_at' => now()]);
        $n > 0 && DB::table('mks_reviews')->where('id', $id)->increment('helpful_count');

        return ['id' => $id, 'helpful_count' => (int) $rv->helpful_count + $n, 'added' => $n > 0];
    }

    /** 主人举报恶意评价（同一企业同一评价一次） */
    public function report(int $id, int $ownerPartnerId, int $companyId, string $reason, ?string $detail): array
    {
        $rv = DB::table('mks_reviews')->where('id', $id)->first();
        if ($rv === null || (int) $rv->owner_partner_id !== $ownerPartnerId) {
            throw MarketException::notFound('评价不存在');
        }
        try {
            $rid = (int) DB::table('mks_review_reports')->insertGetId(['review_id' => $id, 'reporter_partner_id' => $ownerPartnerId, 'reporter_company_id' => $companyId,
                'reason' => $reason, 'detail' => $detail, 'status' => 'PENDING', 'created_at' => now(), 'updated_at' => now()]);
        } catch (QueryException) {
            throw MarketException::duplicate('已经举报过这条评价，等平台处理');
        }
        $this->platformTodo('market.feedback', '评价举报待处理', '/platform-manage/market-feedback?report='.$rid, 'mks:report:'.$rid);

        return ['id' => $rid, 'review_id' => $id, 'status' => 'PENDING'];
    }

    /** 平台：处理举报。成立 → 隐藏评价（留痕，可恢复）并重算星级 */
    public function decideReport(int $reportId, bool $uphold, int $operatorId, ?string $note): array
    {
        $rp = DB::table('mks_review_reports')->where('id', $reportId)->first() ?? throw MarketException::notFound('举报不存在');
        $n = DB::table('mks_review_reports')->where('id', $reportId)->where('status', 'PENDING')
            ->update(['status' => $uphold ? 'UPHELD' : 'DISMISSED', 'decided_by' => $operatorId, 'decision_note' => $note, 'decided_at' => now(), 'updated_at' => now()]);
        if ($n === 0) {
            throw MarketException::stateConflict($rp->status, ['PENDING'], '举报已处理');
        }
        $uphold && $this->moderate((int) $rp->review_id, 'hide', $operatorId, '举报成立：'.($note ?? $rp->reason));
        $this->notifier->resolveTodo('mks:report:'.$reportId);

        return ['id' => $reportId, 'status' => $uphold ? 'UPHELD' : 'DISMISSED'];
    }

    /**
     * 平台审核动作：approve（PENDING → PUBLISHED）/ reject（PENDING → REJECTED）/ hide（PUBLISHED → HIDDEN）/ restore（HIDDEN → PUBLISHED）。
     * 非法流转 409 STATE_CONFLICT。
     */
    public function moderate(int $id, string $action, int $operatorId, ?string $reason = null): array
    {
        $map = ['approve' => ['PENDING', 'PUBLISHED'], 'reject' => ['PENDING', 'REJECTED'], 'hide' => ['PUBLISHED', 'HIDDEN'], 'restore' => ['HIDDEN', 'PUBLISHED']];
        [$from, $to] = $map[$action] ?? throw MarketException::validation(['action' => ['只能是 approve / reject / hide / restore']]);
        $rv = DB::table('mks_reviews')->where('id', $id)->first() ?? throw MarketException::notFound('评价不存在');
        $n = DB::table('mks_reviews')->where('id', $id)->where('status', $from)->update(['status' => $to, 'updated_at' => now()]
            + ($to === 'HIDDEN' ? ['hidden_reason' => mb_substr((string) $reason, 0, 255), 'hidden_by' => $operatorId] : [])
            + ($to === 'PUBLISHED' ? ['hidden_reason' => null, 'hidden_by' => null] : []));
        if ($n === 0) {
            throw MarketException::stateConflict((string) $rv->status, [$from], '当前状态不能'.$action);
        }
        app(AuditLogger::class)->log(null, 'mks_review.'.$action, 'mks_review', $id, ['status' => $from], ['status' => $to], $operatorId, 0, $reason);
        $to === 'PUBLISHED' ? $this->published($id) : $this->ranker->refreshRating((int) $rv->product_id);
        in_array($action, ['approve', 'reject'], true) && $this->notifier->resolveTodo('mks:review:'.$id);

        return $this->shape($id);
    }

    /** 商品评价列表：默认按「有用」；星级汇总不足 3 条不显示 */
    public function list(int $productId, string $sort, int $page, int $size, int $viewerCompanyId = 0): array
    {
        $q = DB::table('mks_reviews')->where('product_id', $productId)->where('status', 'PUBLISHED');
        $total = (clone $q)->count();
        $sort === 'newest' ? $q->orderByDesc('id') : $q->orderByDesc('helpful_count')->orderByDesc('id');
        $items = $q->forPage($page, $size)->pluck('id')->map(fn ($id) => $this->shape((int) $id, $viewerCompanyId))->all();

        return ['summary' => $this->summary($productId), 'total' => $total, 'page' => $page, 'size' => $size, 'items' => $items];
    }

    public function summary(int $productId): array
    {
        $rows = DB::table('mks_reviews')->where('product_id', $productId)->where('status', 'PUBLISHED')->where('counted', true)->groupBy('stars')->selectRaw('stars, count(*) as c')->pluck('c', 'stars');
        $n = (int) $rows->sum();
        $avg = $n > 0 ? round($rows->map(fn ($c, $s) => $c * $s)->sum() / $n, 1) : null;
        $show = $n >= DiscoverySettings::MIN_RATINGS_SHOWN;

        return ['count' => $n, 'average' => $show ? $avg : null, 'distribution' => $show ? array_map(fn ($s) => (int) ($rows[$s] ?? 0), [5 => 5, 4 => 4, 3 => 3, 2 => 2, 1 => 1]) : null];
    }

    public function shape(int $id, int $viewerCompanyId = 0): array
    {
        $r = DB::table('mks_reviews')->where('id', $id)->first() ?? throw MarketException::notFound('评价不存在');

        return ['id' => (int) $r->id, 'product_id' => (int) $r->product_id, 'stars' => (int) $r->stars, 'dims' => Clock::decode($r->dims), 'content' => $r->content,
            'images' => Clock::decode($r->images), 'badges' => Clock::decode($r->badges), 'major_version' => $r->major_version, 'status' => $r->status, 'counted' => (bool) $r->counted,
            'helpful_count' => (int) $r->helpful_count, 'append_content' => $r->append_content, 'appended_at' => $r->appended_at, 'reply' => $r->reply, 'replied_at' => $r->replied_at,
            'mine' => $viewerCompanyId > 0 && (int) $r->company_id === $viewerCompanyId, 'created_at' => (string) $r->created_at];
    }

    /** 发布后：刷新星级；伙伴商品且计分 → 评分事件 */
    private function published(int $id): void
    {
        $r = DB::table('mks_reviews')->where('id', $id)->first();
        $this->ranker->refreshRating((int) $r->product_id);
        if ((int) $r->owner_partner_id > 0 && (bool) $r->counted) {
            $this->outbox->enqueue('PARTNER_EVENT', ['event_uid' => 'mb:market.rating.submitted:'.$id, 'type' => 'market.rating.submitted', 'payload' => [
                'subject_id' => (int) $r->owner_partner_id, 'product_id' => (int) $r->product_id, 'review_id' => $id, 'stars' => (int) $r->stars,
                'buyer_company_id' => (int) $r->company_id, 'occurred_at' => now()->toIso8601String()]], 'pe:market.rating.submitted:'.$id);
        }
    }

    /** 平台待办：发给所有平台企业（MARKET_PLATFORM_COMPANY_IDS） */
    public function platformTodo(string $kind, string $title, string $link, string $ref): void
    {
        foreach ((array) config('market.platform_company_ids', []) as $cid) {
            $this->notifier->todo($kind, (int) $cid, null, $title, $link, $ref);
        }
    }

    private function mine(int $id, int $companyId): object
    {
        $r = DB::table('mks_reviews')->where('id', $id)->first();
        if ($r === null || (int) $r->company_id !== $companyId) {
            throw MarketException::notFound('评价不存在');
        }

        return $r;
    }

    private function majorVersion(array $p): string
    {
        $v = ! empty($p['current_version_id']) ? (string) DB::table('mkt_product_versions')->where('id', $p['current_version_id'])->value('version') : '';
        $m = (int) explode('.', ltrim($v, 'vV'))[0];

        return (string) max(1, $m);
    }

    private static function reasonText(string $r): string
    {
        return match ($r) {
            'OWNER_CANNOT_REVIEW' => '不能评价自己企业的商品',
            'ALREADY_REVIEWED' => '本企业已评价过这个版本，可以追评',
            'NOT_PURCHASED' => '购买（含免费领取）后才能评价，试用不能评价',
            'SERVICE_NOT_ACCEPTED' => '服务验收后才能评价',
            'NOT_INSTALLED' => '安装后使用满 7 天才能评价',
            'USED_LESS_THAN_7_DAYS' => '使用满 7 天后才能评价',
            default => '当前不能评价',
        };
    }
}
