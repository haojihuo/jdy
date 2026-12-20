<?php

namespace App\Modules\Discovery\Services;

use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 运营坑位与专题（M1 §7「首页与坑位」「专题」）：
 *   坑位 placement = BANNER（≤ 5 个同时展示）/ RECOMMEND / TOPIC；排期 starts_at~ends_at；定向 {industries, editions, new_company_days}；
 *   付费推广位 is_promoted 必须在前台标「推广」（paid_promotion 开关关着时不能建推广坑位）。
 *   专题 DRAFT → ONLINE → OFFLINE（OFFLINE 可再上线）；条目 [{kind: product|partner|text, id?, text?}]。
 * 定向用的行业 / 版本 / 企业年龄由前端带（只影响展示，不涉及权限，不当作可信数据）。
 */
final class Curation
{
    public const PLACEMENTS = ['BANNER', 'RECOMMEND', 'TOPIC'];

    public const BANNER_MAX = 5;

    private const TOPIC_FLOW = ['DRAFT' => ['ONLINE'], 'ONLINE' => ['OFFLINE'], 'OFFLINE' => ['ONLINE']];

    public function saveSlot(array $in, int $operatorId, ?int $id = null): array
    {
        if (! empty($in['is_promoted']) && ! app(\App\Modules\Core\Services\Features::class)->on('paid_promotion')) {
            throw MarketException::featureDisabled('paid_promotion');
        }
        $this->window($in);
        if (! empty($in['product_id']) && ! DB::table('mkt_products')->where('id', (int) $in['product_id'])->exists()) {
            throw MarketException::validation(['product_id' => ['商品不存在']]);
        }
        if (! empty($in['topic_id']) && ! DB::table('mks_topics')->where('id', (int) $in['topic_id'])->exists()) {
            throw MarketException::validation(['topic_id' => ['专题不存在']]);
        }
        $row = array_intersect_key($in, array_flip(['placement', 'title', 'image', 'link', 'product_id', 'topic_id', 'sort', 'is_promoted', 'status', 'starts_at', 'ends_at']));
        isset($in['targeting']) && $row['targeting'] = Clock::json($this->targeting((array) $in['targeting']));
        $row = $this->times($row);
        if ($id === null) {
            $id = (int) DB::table('mks_slots')->insertGetId($row + ['created_by' => $operatorId, 'created_at' => now(), 'updated_at' => now()]);
        } elseif (DB::table('mks_slots')->where('id', $id)->update($row + ['updated_at' => now()]) === 0 && ! DB::table('mks_slots')->where('id', $id)->exists()) {
            throw MarketException::notFound('坑位不存在');
        }

        return $this->slot($id);
    }

    public function deleteSlot(int $id): void
    {
        // 软删：留痕，只是不再展示
        DB::table('mks_slots')->where('id', $id)->update(['status' => 'DISABLED', 'updated_at' => now()]) || throw MarketException::notFound('坑位不存在');
    }

    public function slot(int $id): array
    {
        $s = DB::table('mks_slots')->where('id', $id)->first() ?? throw MarketException::notFound('坑位不存在');

        return ['id' => (int) $s->id, 'placement' => $s->placement, 'title' => $s->title, 'image' => $s->image, 'link' => $s->link, 'product_id' => $s->product_id !== null ? (int) $s->product_id : null,
            'topic_id' => $s->topic_id !== null ? (int) $s->topic_id : null, 'sort' => (int) $s->sort, 'targeting' => Clock::decode($s->targeting), 'is_promoted' => (bool) $s->is_promoted,
            'status' => $s->status, 'starts_at' => $s->starts_at, 'ends_at' => $s->ends_at];
    }

    /** 前台：当前生效且命中定向的坑位 */
    public function activeSlots(string $placement, array $viewer, int $limit): array
    {
        $now = Clock::ts();
        $rows = DB::table('mks_slots')->where('placement', $placement)->where('status', 'ACTIVE')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->orderBy('sort')->orderByDesc('id')->limit(100)->get();
        $out = [];
        foreach ($rows as $s) {
            if (! $this->hits(Clock::decode($s->targeting), $viewer)) {
                continue;
            }
            if ($s->product_id !== null && ! DB::table('mkt_products')->where('id', $s->product_id)->where('status', 'ON_SALE')->exists()) {
                continue; // 商品下架了，坑位自动不出
            }
            $out[] = $this->slot((int) $s->id);
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    public function saveTopic(array $in, int $operatorId, ?int $id = null): array
    {
        $this->window($in);
        $row = array_intersect_key($in, array_flip(['code', 'title', 'subtitle', 'cover', 'body', 'sort', 'starts_at', 'ends_at']));
        if (isset($in['items'])) {
            $items = [];
            foreach (array_slice((array) $in['items'], 0, 100) as $it) {
                $kind = (string) ($it['kind'] ?? '');
                if (! in_array($kind, ['product', 'partner', 'text'], true)) {
                    throw MarketException::validation(['items' => ['条目类型只能是 product / partner / text']]);
                }
                $items[] = array_filter(['kind' => $kind, 'id' => isset($it['id']) ? (int) $it['id'] : null, 'text' => isset($it['text']) ? mb_substr((string) $it['text'], 0, 500) : null], static fn ($v) => $v !== null);
            }
            $row['items'] = Clock::json($items);
        }
        isset($in['targeting']) && $row['targeting'] = Clock::json($this->targeting((array) $in['targeting']));
        $row = $this->times($row);
        if ($id === null) {
            if (DB::table('mks_topics')->where('code', $row['code'] ?? '')->exists()) {
                throw MarketException::duplicate('专题编码已存在');
            }
            $id = (int) DB::table('mks_topics')->insertGetId($row + ['items' => '[]', 'status' => 'DRAFT', 'created_by' => $operatorId, 'created_at' => now(), 'updated_at' => now()]);
        } else {
            DB::table('mks_topics')->where('id', $id)->exists() || throw MarketException::notFound('专题不存在');
            DB::table('mks_topics')->where('id', $id)->update($row + ['updated_at' => now()]);
        }

        return $this->topic($id, true);
    }

    public function topicStatus(int $id, string $to): array
    {
        $t = DB::table('mks_topics')->where('id', $id)->first() ?? throw MarketException::notFound('专题不存在');
        $allowed = self::TOPIC_FLOW[$t->status] ?? [];
        if (! in_array($to, $allowed, true) || DB::table('mks_topics')->where('id', $id)->where('status', $t->status)->update(['status' => $to, 'updated_at' => now()]) === 0) {
            throw MarketException::stateConflict((string) $t->status, $allowed);
        }

        return $this->topic($id, true);
    }

    /** @param bool $admin 平台看全部；前台只看 ONLINE 且在排期内 */
    public function topic(int|string $idOrCode, bool $admin = false): array
    {
        $t = DB::table('mks_topics')->where(is_int($idOrCode) ? 'id' : 'code', $idOrCode)->first();
        $now = Clock::ts();
        if ($t === null || (! $admin && ($t->status !== 'ONLINE' || ($t->starts_at !== null && $t->starts_at > $now) || ($t->ends_at !== null && $t->ends_at <= $now)))) {
            throw MarketException::notFound('专题不存在');
        }

        return ['id' => (int) $t->id, 'code' => $t->code, 'title' => $t->title, 'subtitle' => $t->subtitle, 'cover' => $t->cover, 'body' => $t->body, 'items' => Clock::decode($t->items),
            'status' => $t->status, 'sort' => (int) $t->sort, 'targeting' => Clock::decode($t->targeting), 'starts_at' => $t->starts_at, 'ends_at' => $t->ends_at];
    }

    public function activeTopics(array $viewer, int $limit): array
    {
        $now = Clock::ts();
        $out = [];
        foreach (DB::table('mks_topics')->where('status', 'ONLINE')->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))->orderBy('sort')->orderByDesc('id')->limit(50)->get() as $t) {
            if ($this->hits(Clock::decode($t->targeting), $viewer)) {
                $out[] = ['id' => (int) $t->id, 'code' => $t->code, 'title' => $t->title, 'subtitle' => $t->subtitle, 'cover' => $t->cover];
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    private function hits(array $tg, array $viewer): bool
    {
        if (! empty($tg['industries']) && ! in_array((string) ($viewer['industry'] ?? ''), (array) $tg['industries'], true)) {
            return false;
        }
        if (! empty($tg['editions']) && ! in_array((string) ($viewer['edition'] ?? ''), (array) $tg['editions'], true)) {
            return false;
        }
        if (! empty($tg['new_company_days']) && (! isset($viewer['company_age_days']) || (int) $viewer['company_age_days'] > (int) $tg['new_company_days'])) {
            return false;
        }

        return true;
    }

    private function targeting(array $t): array
    {
        return array_filter(['industries' => array_values(array_map('strval', (array) ($t['industries'] ?? []))), 'editions' => array_values(array_map('strval', (array) ($t['editions'] ?? []))),
            'new_company_days' => isset($t['new_company_days']) ? max(0, (int) $t['new_company_days']) : null], static fn ($v) => $v !== null && $v !== []);
    }

    /** 时间统一存 Y-m-d H:i:s（与 Clock::ts() 字符串比较） */
    private function times(array $row): array
    {
        foreach (['starts_at', 'ends_at'] as $k) {
            if (array_key_exists($k, $row)) {
                $row[$k] = $row[$k] ? Clock::ts(Clock::parse((string) $row[$k])) : null;
            }
        }

        return $row;
    }

    private function window(array $in): void
    {
        if (! empty($in['starts_at']) && ! empty($in['ends_at']) && strtotime((string) $in['starts_at']) >= strtotime((string) $in['ends_at'])) {
            throw MarketException::validation(['ends_at' => ['结束时间要晚于开始时间']]);
        }
    }
}
