<?php

namespace App\Modules\Joint\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\ProductStateMachine;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Sequence;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 联合组合协议（M2 §3.2，契约 §7.4）。
 *   牵头方（组合商品的主人）起草：每个组合子项一行，子项主人即该方；份额合计 10000；各方 2～4 个；每方份额折算 ≥ 自报最低到手。
 *   提交 → 牵头方自动同意，其他方逐个同意（记 IP / 用户 / 时间）；任一方拒绝 → REJECTED（牵头方改后重提）；全部同意 → ACTIVE：
 *     组合子项 partner_confirm_status = CONFIRMED、alloc_mode = FIXED、alloc_fixed_cents = 份额折算（尾差归最后一项）。
 *   ACTIVE 时任一方退出（或伙伴退出 / 清退事件）→ PAUSED 14 天，组合商品在售的转 PAUSED；牵头方替换后重新征得同意 → ACTIVE 并恢复在售；
 *   期满未恢复 → TERMINATED，商品下架。平台可强制终止。
 *   readyForReview($bundleProductId)：给 MB 提审前判断（JOINT / 跨伙伴 SOLUTION 组合必须有 ACTIVE 协议）。
 */
final class JointAgreements
{
    public function __construct(private readonly Catalog $catalog, private readonly ProductStateMachine $sm, private readonly Sequence $seq, private readonly Notifier $notifier) {}

    /** 需要协议吗：JOINT 一定要；SOLUTION 只在子项有别的伙伴时要 */
    public function required(int $bundleProductId): bool
    {
        $p = $this->catalog->product($bundleProductId);
        if ($p === null || $p['product_type'] !== 'BUNDLE' || ! in_array($p['bundle_kind'], ['JOINT', 'SOLUTION'], true)) {
            return false;
        }
        if ($p['bundle_kind'] === 'JOINT') {
            return true;
        }
        $owners = DB::table('mkt_bundle_items as i')->join('mkt_products as c', 'c.id', '=', 'i.child_product_id')->where('i.bundle_product_id', $bundleProductId)->distinct()->pluck('c.owner_partner_id')->all();

        return count(array_unique(array_merge($owners, [(int) $p['owner_partner_id']]))) > 1;
    }

    public function readyForReview(int $bundleProductId): bool
    {
        return ! $this->required($bundleProductId) || DB::table('mkj_agreements')->where('bundle_product_id', $bundleProductId)->where('status', 'ACTIVE')->exists();
    }

    public function current(int $bundleProductId): ?object
    {
        return DB::table('mkj_agreements')->where('bundle_product_id', $bundleProductId)->whereNotIn('status', ['TERMINATED'])->orderByDesc('id')->first();
    }

    /** 起草 / 修改（DRAFT / REJECTED / PAUSED 可改；PAUSED 改完要重新同意） */
    public function save(array $seller, int $userId, int $bundleProductId, array $in): object
    {
        $p = $this->catalog->product($bundleProductId) ?? throw MarketException::productNotFound();
        if ((int) $p['owner_partner_id'] !== (int) $seller['subject_id']) {
            throw MarketException::productNotFound();
        }
        if (! $this->required($bundleProductId)) {
            throw MarketException::validation(['bundle_product_id' => ['只有联合组合、跨伙伴的软服一体需要联合协议']]);
        }
        $ag = $this->current($bundleProductId);
        if ($ag !== null && ! in_array($ag->status, ['DRAFT', 'REJECTED', 'PAUSED'], true)) {
            throw MarketException::stateConflict((string) $ag->status, ['DRAFT', 'REJECTED', 'PAUSED'], '协议征求同意中或已生效，不能修改');
        }
        $items = collect($this->catalog->bundleItems($bundleProductId))->keyBy('child_product_id');
        $rows = [];
        $subjects = [];
        foreach ((array) $in['parties'] as $i => $x) {
            $it = $items->get((int) $x['child_product_id']) ?? throw MarketException::validation(["parties.$i.child_product_id" => ['不是这个组合的子项']]);
            $child = $this->catalog->product((int) $it['child_product_id']) ?? throw MarketException::productNotFound();
            $sid = (int) $child['owner_partner_id'];
            if ($sid <= 0) {
                throw MarketException::validation(["parties.$i.child_product_id" => ['平台自营子项不能进联合协议']]);
            }
            $subjects[$sid] = true;
            $rows[(int) $it['child_product_id']] = ['bundle_item_id' => (int) $it['id'], 'child_product_id' => (int) $it['child_product_id'], 'partner_subject_id' => $sid,
                'company_id' => (int) $child['owner_company_id'], 'share_bp' => (int) $x['share_bp'], 'min_net_cents' => (int) ($x['min_net_cents'] ?? 0),
                'after_sale_duty' => isset($x['after_sale_duty']) ? mb_substr((string) $x['after_sale_duty'], 0, 2000) : null];
        }
        if (count($rows) !== $items->count()) {
            throw MarketException::validation(['parties' => ['每个组合子项都要写进协议（共 '.$items->count().' 项）']]);
        }
        $n = count($subjects);
        if ($n < (int) config('market_ms2.joint.min_parties', 2) || $n > (int) config('market_ms2.joint.max_parties', 4)) {
            throw MarketException::validation(['parties' => ['联合组合要有 2～4 个伙伴（现在 '.$n.' 个）']]);
        }
        if (! isset($subjects[(int) $seller['subject_id']])) {
            throw MarketException::validation(['parties' => ['牵头方自己也要提供至少一个子项']]);
        }
        if (array_sum(array_column($rows, 'share_bp')) !== 10000) {
            throw MarketException::validation(['parties' => ['各方份额合计要等于 100%']]);
        }
        $price = $this->price($bundleProductId);
        $this->allocate($rows, $price);
        foreach ($rows as $r) {
            if ($r['alloc_cents'] < $r['min_net_cents']) {
                throw MarketException::pricing('JOINT_MIN_NET', '子项 #'.$r['child_product_id'].' 按份额只分到 ¥'.number_format($r['alloc_cents'] / 100, 2).'，低于该方的最低到手', 'parties');
            }
        }

        return DB::transaction(function () use ($ag, $p, $seller, $userId, $rows, $price, $in) {
            if ($ag === null) {
                $id = DB::table('mkj_agreements')->insertGetId(['agreement_no' => $this->seq->next('JA'), 'bundle_product_id' => (int) $p['id'], 'kind' => (string) $p['bundle_kind'],
                    'lead_partner_id' => (int) $seller['subject_id'], 'lead_company_id' => (int) $p['owner_company_id'], 'status' => 'DRAFT', 'price_cents' => $price,
                    'terms' => isset($in['terms']) ? mb_substr((string) $in['terms'], 0, 5000) : null, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $id = (int) $ag->id;
                DB::table('mkj_agreements')->where('id', $id)->update(['price_cents' => $price, 'terms' => isset($in['terms']) ? mb_substr((string) $in['terms'], 0, 5000) : $ag->terms,
                    'status' => $ag->status === 'REJECTED' ? 'DRAFT' : $ag->status, 'revision' => DB::raw('revision + 1'), 'cas' => DB::raw('cas + 1'), 'updated_at' => now()]);
                DB::table('mkj_parties')->where('agreement_id', $id)->whereNotIn('child_product_id', array_keys($rows))->delete();
            }
            foreach ($rows as $cid => $r) {
                DB::table('mkj_parties')->updateOrInsert(['agreement_id' => $id, 'child_product_id' => $cid], $r + ['consent' => 'PENDING', 'consent_revision' => null,
                    'consent_user_id' => null, 'consent_ip' => null, 'consent_at' => null, 'created_at' => now(), 'updated_at' => now()]);
            }
            $this->log($id, 'save', (int) $seller['subject_id'], $userId, null, null);

            return DB::table('mkj_agreements')->where('id', $id)->first();
        });
    }

    /** 提交征求同意：牵头方自己的子项自动同意；其他方逐个通知；组合子项改成待确认 */
    public function submit(object $ag, array $seller, int $userId, ?string $ip): object
    {
        $this->assertLead($ag, $seller);
        if (! in_array($ag->status, ['DRAFT', 'PAUSED'], true)) {
            throw MarketException::stateConflict((string) $ag->status, ['DRAFT', 'PAUSED'], '只有草稿或暂停中（已替换退出方）的协议能提交');
        }
        if (DB::table('mkj_parties')->where('agreement_id', $ag->id)->where('consent', 'EXITED')->exists()) {
            throw MarketException::validation(['parties' => ['还有已退出的一方，请先替换']]);
        }
        DB::transaction(function () use ($ag, $seller, $userId, $ip) {
            $this->cas($ag, ['status' => 'PENDING_CONSENT']);
            DB::table('mkj_parties')->where('agreement_id', $ag->id)->update(['consent' => 'PENDING', 'consent_revision' => null, 'consent_at' => null, 'updated_at' => now()]);
            DB::table('mkt_bundle_items')->where('bundle_product_id', $ag->bundle_product_id)->update(['partner_confirm_status' => 'PENDING', 'updated_at' => now()]);
            $this->log((int) $ag->id, 'submit', (int) $seller['subject_id'], $userId, $ip, null);
        });
        $this->consent($this->find((int) $ag->id), (int) $seller['subject_id'], $userId, $ip, 'agree', null);
        foreach (DB::table('mkj_parties')->where('agreement_id', $ag->id)->where('consent', 'PENDING')->get()->unique('partner_subject_id') as $x) {
            $this->notifier->notify('market.joint.consent', [['company_id' => (int) $x->company_id, 'role' => 'SUPER_ADMIN']], ['title' => '联合组合协议待您同意',
                'content' => '协议 '.$ag->agreement_no.'：请确认份额、最低到手与售后责任', 'link' => '/partner-center/market-joint?no='.$ag->agreement_no, 'ref' => 'jc:'.$ag->agreement_no.':'.$x->partner_subject_id]);
        }

        return $this->find((int) $ag->id);
    }

    /** 一方同意 / 拒绝（这一方的全部子项一起）；全部同意 → 生效 */
    public function consent(object $ag, int $subjectId, int $userId, ?string $ip, string $act, ?string $note): object
    {
        if ($ag->status !== 'PENDING_CONSENT') {
            throw MarketException::stateConflict((string) $ag->status, ['PENDING_CONSENT'], '协议不在征求同意阶段');
        }
        $mine = DB::table('mkj_parties')->where('agreement_id', $ag->id)->where('partner_subject_id', $subjectId)->get();
        if ($mine->isEmpty()) {
            throw MarketException::notFound('联合协议不存在');
        }
        DB::transaction(function () use ($ag, $subjectId, $userId, $ip, $act, $note) {
            DB::table('mkj_parties')->where('agreement_id', $ag->id)->where('partner_subject_id', $subjectId)->update(['consent' => $act === 'agree' ? 'AGREED' : 'DECLINED',
                'consent_revision' => (int) $ag->revision, 'consent_user_id' => $userId, 'consent_ip' => $ip ? mb_substr($ip, 0, 64) : null, 'consent_at' => Clock::ts(),
                'note' => $note ? mb_substr($note, 0, 500) : null, 'updated_at' => now()]);
            $this->log((int) $ag->id, $act, $subjectId, $userId, $ip, $note);
            if ($act !== 'agree') {
                $this->cas($ag, ['status' => 'REJECTED']);
            }
        });
        if ($act !== 'agree') {
            $this->notifyLead($ag, '联合组合协议被拒绝', '协议 '.$ag->agreement_no.' 有一方拒绝：'.($note ?? ''));

            return $this->find((int) $ag->id);
        }
        if (! DB::table('mkj_parties')->where('agreement_id', $ag->id)->where('consent', '<>', 'AGREED')->exists()) {
            $this->activate($this->find((int) $ag->id));
        }

        return $this->find((int) $ag->id);
    }

    private function activate(object $ag): void
    {
        $resume = $ag->paused_at !== null;
        DB::transaction(function () use ($ag) {
            $this->cas($ag, ['status' => 'ACTIVE', 'active_at' => Clock::ts(), 'paused_at' => null, 'pause_until' => null]);
            foreach (DB::table('mkj_parties')->where('agreement_id', $ag->id)->get() as $x) {
                DB::table('mkt_bundle_items')->where('id', $x->bundle_item_id)->update(['partner_confirm_status' => 'CONFIRMED', 'alloc_mode' => 'FIXED',
                    'alloc_fixed_cents' => (int) $x->alloc_cents, 'alloc_floor_cents' => (int) $x->min_net_cents, 'updated_at' => now()]);
            }
            $this->log((int) $ag->id, 'active', null, null, null, null);
        });
        $p = $this->catalog->product((int) $ag->bundle_product_id);
        $tail = '，可以提交审核';
        if ($resume) {
            $tail = '，组合已恢复在售';
            if ($p !== null && $p['status'] === 'PAUSED') {
                try { // 平台限制销售时组合上不去：保持暂停，协议照常生效（契约 61 §1.3）
                    $this->sm->transition((int) $ag->bundle_product_id, 'ON_SALE', '联合协议已重新生效 '.$ag->agreement_no);
                } catch (MarketException $e) {
                    $tail = '，但组合暂时不能恢复在售：'.$e->getMessage();
                }
            } elseif ($p === null || $p['status'] !== 'ON_SALE') {
                $tail = '，组合现在不在售，需要您自己重新上架';
            }
        }
        $this->notifyLead($ag, '联合组合协议已生效', '协议 '.$ag->agreement_no.' 各方均已同意'.$tail);
    }

    /** 一方退出（伙伴自己 / 伙伴退出事件）：ACTIVE → PAUSED 14 天，组合在售的暂停 */
    public function exitParty(object $ag, int $subjectId, ?int $userId, ?string $ip, string $reason): object
    {
        if (! in_array($ag->status, ['ACTIVE', 'PENDING_CONSENT', 'PAUSED'], true)) {
            throw MarketException::stateConflict((string) $ag->status, ['ACTIVE', 'PENDING_CONSENT', 'PAUSED'], '协议已结束');
        }
        if ((int) $ag->lead_partner_id === $subjectId) {
            return $this->terminate($ag, '牵头方退出：'.$reason, $userId);
        }
        $until = Clock::now()->addDays((int) config('market_ms2.joint.pause_days', 14))->format('Y-m-d H:i:s');
        DB::transaction(function () use ($ag, $subjectId, $userId, $ip, $reason, $until) {
            $items = DB::table('mkj_parties')->where('agreement_id', $ag->id)->where('partner_subject_id', $subjectId);
            if (! (clone $items)->exists()) {
                throw MarketException::notFound('联合协议不存在');
            }
            $ids = (clone $items)->pluck('bundle_item_id')->all();
            $items->update(['consent' => 'EXITED', 'note' => mb_substr($reason, 0, 500), 'updated_at' => now()]);
            DB::table('mkt_bundle_items')->whereIn('id', $ids)->update(['partner_confirm_status' => 'EXITED', 'updated_at' => now()]);
            $this->cas($ag, ['status' => 'PAUSED', 'paused_at' => $ag->paused_at ?? Clock::ts(), 'pause_until' => $ag->pause_until ?? $until]);
            $this->log((int) $ag->id, 'exit', $subjectId, $userId, $ip, $reason);
        });
        $p = $this->catalog->product((int) $ag->bundle_product_id);
        if ($p !== null && $p['status'] === 'ON_SALE') {
            $this->sm->transition((int) $ag->bundle_product_id, 'PAUSED', '联合组合有一方退出，暂停 '.config('market_ms2.joint.pause_days', 14).' 天');
        }
        $this->notifyLead($ag, '联合组合有一方退出', '协议 '.$ag->agreement_no.' 已暂停，请在 '.substr($until, 0, 10).' 前替换退出方并重新征得同意，否则组合将下架');

        return $this->find((int) $ag->id);
    }

    /** 终止（牵头方 / 平台 / 暂停期满）：组合在售或暂停的下架 */
    public function terminate(object $ag, string $reason, ?int $userId): object
    {
        if ($ag->status === 'TERMINATED') {
            return $ag;
        }
        DB::transaction(function () use ($ag, $reason, $userId) {
            $this->cas($ag, ['status' => 'TERMINATED', 'end_reason' => mb_substr($reason, 0, 500)]);
            DB::table('mkt_bundle_items')->where('bundle_product_id', $ag->bundle_product_id)->update(['partner_confirm_status' => 'PENDING', 'updated_at' => now()]);
            $this->log((int) $ag->id, 'terminate', null, $userId, null, $reason);
        });
        $p = $this->catalog->product((int) $ag->bundle_product_id);
        if ($p !== null && in_array($p['status'], ['ON_SALE', 'PAUSED'], true)) {
            $this->sm->transition((int) $ag->bundle_product_id, 'OFF_SHELF', '联合协议终止：'.$reason, $userId);
        }
        $this->notifyLead($ag, '联合组合协议已终止', '协议 '.$ag->agreement_no.'：'.$reason);

        return $this->find((int) $ag->id);
    }

    /** 伙伴退出 / 清退：它参与的协议逐个退出 */
    public function onMembership(string $type, array $p): void
    {
        $sid = (int) ($p['subject_id'] ?? $p['partner_id'] ?? 0);
        if ($sid <= 0 || ! in_array(substr($type, strrpos($type, '.') + 1), ['exited', 'cleared'], true)) {
            return;
        }
        $ids = DB::table('mkj_parties')->where('partner_subject_id', $sid)->where('consent', '<>', 'EXITED')->distinct()->pluck('agreement_id')->all();
        foreach (DB::table('mkj_agreements')->whereIn('id', $ids)->whereIn('status', ['ACTIVE', 'PENDING_CONSENT', 'PAUSED'])->get() as $ag) {
            $this->exitParty($ag, $sid, null, null, '伙伴已退出合作');
        }
    }

    public function sweep(): array
    {
        $n = 0;
        foreach (DB::table('mkj_agreements')->where('status', 'PAUSED')->where('pause_until', '<=', Clock::ts())->limit(100)->get() as $ag) {
            try {
                $this->terminate($ag, '退出方 '.config('market_ms2.joint.pause_days', 14).' 天内未替换', null);
                $n++;
            } catch (MarketException $e) {
                report($e);
            }
        }

        return ['expired' => $n];
    }

    // ---------- 工具 ----------
    public function find(int $id): object
    {
        return DB::table('mkj_agreements')->where('id', $id)->first() ?? throw MarketException::notFound('联合协议不存在');
    }

    public function byNo(string $no): object
    {
        return DB::table('mkj_agreements')->where('agreement_no', $no)->first() ?? throw MarketException::notFound('联合协议不存在');
    }

    public function isParty(object $ag, int $subjectId): bool
    {
        return (int) $ag->lead_partner_id === $subjectId || DB::table('mkj_parties')->where('agreement_id', $ag->id)->where('partner_subject_id', $subjectId)->exists();
    }

    public function shape(object $ag, bool $full = true): array
    {
        $a = (array) $ag;
        // MKI 集成：列表也带组合标题 / 商品状态 / 各方（前端要算同意进度、判断能否提审），只加字段不改原字段
        $prod = DB::table('mkt_products')->where('id', $ag->bundle_product_id)->first(['title', 'status']);
        $a['title'] = $prod->title ?? null;
        $a['product_status'] = $prod->status ?? null;
        if (! $full) {
            $a['parties'] = DB::table('mkj_parties')->where('agreement_id', $ag->id)->orderBy('id')
                ->get(['id', 'child_product_id', 'partner_subject_id', 'share_bp', 'min_net_cents', 'consent', 'consent_at'])->all();
        }
        if ($full) {
            $a['parties'] = DB::table('mkj_parties as x')->leftJoin('mkt_products as p', 'p.id', '=', 'x.child_product_id')->where('x.agreement_id', $ag->id)
                ->orderBy('x.id')->get(['x.*', 'p.title as child_title'])->all();
            $a['logs'] = DB::table('mkj_logs')->where('agreement_id', $ag->id)->orderBy('id')->get()->all();
        }

        return $a;
    }

    private function price(int $bundleProductId): int
    {
        foreach ($this->catalog->skus($bundleProductId) as $s) {
            return (int) $s['list_price_cents'];
        }
        throw MarketException::validation(['bundle_product_id' => ['组合还没有定价（SKU）']]);
    }

    /** 份额折算到分，尾差归最后一项 */
    private function allocate(array &$rows, int $price): void
    {
        $left = $price;
        $keys = array_keys($rows);
        $last = end($keys);
        foreach ($rows as $k => &$r) {
            $r['alloc_cents'] = $k === $last ? $left : intdiv($price * $r['share_bp'], 10000);
            $left -= $r['alloc_cents'];
        }
    }

    private function assertLead(object $ag, array $seller): void
    {
        if ((int) $ag->lead_partner_id !== (int) $seller['subject_id']) {
            throw MarketException::staffForbidden('只有牵头方能做这个操作');
        }
    }

    private function cas(object $ag, array $upd): void
    {
        $cur = DB::table('mkj_agreements')->where('id', $ag->id)->value('cas');
        if (DB::table('mkj_agreements')->where('id', $ag->id)->where('cas', $cur)->update($upd + ['cas' => DB::raw('cas + 1'), 'updated_at' => now()]) !== 1) {
            throw MarketException::stateConflict((string) $ag->status, [], '协议刚刚被别的操作更新，请刷新后重试');
        }
    }

    private function log(int $id, string $action, ?int $sid, ?int $uid, ?string $ip, ?string $note): void
    {
        DB::table('mkj_logs')->insert(['agreement_id' => $id, 'action' => $action, 'partner_subject_id' => $sid, 'user_id' => $uid, 'ip' => $ip ? mb_substr($ip, 0, 64) : null,
            'note' => $note !== null ? mb_substr($note, 0, 1000) : null, 'created_at' => now()]);
    }

    private function notifyLead(object $ag, string $title, string $content): void
    {
        $this->notifier->notify('market.joint.update', [['company_id' => (int) $ag->lead_company_id, 'role' => 'SUPER_ADMIN']], ['title' => $title, 'content' => $content,
            'link' => '/partner-center/market-joint?no='.$ag->agreement_no, 'ref' => 'ju:'.$ag->agreement_no.':'.md5($title.$content)]);
    }
}
