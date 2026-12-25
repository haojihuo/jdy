<?php

namespace App\Billing\Commission;

use App\Billing\Support\BillingException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 推广佣金分成规则（契约 product/20 §1 第 3 条）：收入类型 × 合作等级 → 比例（万分比），带版本。
 *
 * 修改走双审（BL P2-1 修复）：一位平台管理员提交变更单（commission_rule_changes，PENDING，旧版本照常生效）→ 另一位复核通过才生成新版本
 * （effective_from = 复核时刻），旧版本 RETIRED 留档；拒绝要写原因。每条比例不超过 billing.commission.max_rate_bp，同一类型等级越高比例不得更低。
 * 计提时按「付款时刻」取当时生效的版本，
 * 比例、等级、版本号一起快照进明细，事后改规则不影响已计提的部分。
 * 查找顺序：(类型, 等级) → (类型, *) → 等级接口 tierAt 返回的比例（首购 / 续费 / 应用）→ 没有就不计提（no_rule）。
 */
class CommissionRules
{
    /** 除发起人外要几位复核人通过（approveChange 一位通过就生效）；改复核流程时一起改 */
    public const REQUIRED_APPROVALS = 1;

    public const TYPES = [
        'FIRST_PURCHASE' => '平台首次订阅',
        'RENEWAL' => '续费',
        'UPGRADE' => '套餐升级（只算新增支付）',
        'AI_POINTS' => 'AI 点数充值',
        'RESOURCE_PACK' => '资源扩容包',
        'OFFICIAL_APP' => '官方专业收费应用',
        'THIRD_PARTY_APP' => '第三方应用（平台佣金部分）',
        // 官网 Q4（product/29 J6）：平台官方收费主题 / 区块。规则表没单独写这一类时同 OFFICIAL_APP（rate() 里别名）
        'OFFICIAL_SITE_THEME' => '官方收费官网主题 / 区块',
    ];

    /** 不在规则表里编辑的收入类型（比例不来自规则表）：只用于展示名 */
    public const EXTRA_LABELS = ['DISTRIBUTION' => '商品分销佣金（卖家设置比例）'];

    public static function label(string $type): string
    {
        return self::TYPES[$type] ?? self::EXTRA_LABELS[$type] ?? $type;
    }

    /** 等级编码（N1 的 PartnerTier::tierAt 返回的 code；顺序 = 由低到高） */
    public const TIERS = ['BASIC' => '基础合作伙伴', 'GROWTH' => '成长合作伙伴', 'CORE' => '核心合作伙伴', 'STRATEGIC' => '战略合作伙伴'];

    /** 种子 v1（契约 §1 第 3 条） @return array<string, array<string, int>> */
    public static function defaults(): array
    {
        $first = ['BASIC' => 1500, 'GROWTH' => 2500, 'CORE' => 3500, 'STRATEGIC' => 4000];
        $renew = ['BASIC' => 1000, 'GROWTH' => 1500, 'CORE' => 2000, 'STRATEGIC' => 2500];

        return [
            'FIRST_PURCHASE' => $first,
            'RENEWAL' => $renew,
            'UPGRADE' => $first,
            'AI_POINTS' => ['*' => 500],
            'RESOURCE_PACK' => ['*' => 1000],
            'OFFICIAL_APP' => ['BASIC' => 1000, 'GROWTH' => 1500, 'CORE' => 2000, 'STRATEGIC' => 2500],
            'THIRD_PARTY_APP' => $renew,
        ];
    }

    /** 迁移调用：没有任何版本时写 v1（重跑不覆盖平台改过的版本） */
    public static function seed(): void
    {
        if (! Schema::hasTable('commission_rule_sets') || DB::table('commission_rule_sets')->exists()) {
            return;
        }
        $now = now();
        $id = DB::table('commission_rule_sets')->insertGetId([
            'version' => 1, 'status' => 'ACTIVE', 'note' => '初始规则（契约 product/20 §1 第 3 条）', 'created_by' => 0,
            'effective_from' => Carbon::create(2020, 1, 1, 0, 0, 0), 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach (self::defaults() as $type => $rates) {
            foreach ($rates as $tier => $bp) {
                DB::table('commission_rules')->insert([
                    'rule_set_id' => $id, 'version' => 1, 'revenue_type' => $type, 'tier_code' => $tier, 'rate_bp' => $bp,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
            }
        }
    }

    /** 付款时刻生效的版本（没有就取最新 ACTIVE） */
    public function setAt(Carbon $at): ?object
    {
        return DB::table('commission_rule_sets')->where('effective_from', '<=', $at)->orderByDesc('effective_from')->orderByDesc('version')->first()
            ?? DB::table('commission_rule_sets')->where('status', 'ACTIVE')->orderByDesc('version')->first();
    }

    /**
     * @param  array<string, mixed>  $tier  tierAt 的结果 {code, first_rate_bp, renew_rate_bp, app_rate_bp}
     * @return array{rate_bp:int, version:int, matched:string}|null
     */
    public function rate(string $type, array $tier, Carbon $at): ?array
    {
        $set = $this->setAt($at);
        $code = strtoupper((string) ($tier['code'] ?? ''));
        if ($set !== null) {
            $rows = DB::table('commission_rules')->where('rule_set_id', $set->id)->where('revenue_type', $type)->whereIn('tier_code', [$code, '*'])->get()->keyBy('tier_code');
            $row = $rows[$code] ?? $rows['*'] ?? null;
            if ($row !== null) {
                return ['rate_bp' => (int) $row->rate_bp, 'version' => (int) $set->version, 'matched' => (string) $row->tier_code];
            }
        }
        if ($type === 'OFFICIAL_SITE_THEME') {
            // 官网 Q4：规则表没单独配官方主题 / 区块 → 比例同官方应用（J6）
            return $this->rate('OFFICIAL_APP', $tier, $at);
        }
        // 规则表没有这个等级：退回等级接口给的比例
        $key = match ($type) {
            'FIRST_PURCHASE', 'UPGRADE' => 'first_rate_bp',
            'RENEWAL', 'THIRD_PARTY_APP' => 'renew_rate_bp',
            'OFFICIAL_APP' => 'app_rate_bp',
            default => null,
        };
        if ($key !== null && isset($tier[$key]) && (int) $tier[$key] > 0) {
            return ['rate_bp' => min(self::maxRateBp(), (int) $tier[$key]), 'version' => (int) ($set->version ?? 0), 'matched' => 'tier'];
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function present(?object $set = null): array
    {
        $set ??= DB::table('commission_rule_sets')->where('status', 'ACTIVE')->orderByDesc('version')->first();
        if ($set === null) {
            return ['version' => 0, 'rules' => [], 'types' => self::TYPES, 'tiers' => self::TIERS];
        }
        $rules = [];
        foreach (DB::table('commission_rules')->where('rule_set_id', $set->id)->orderBy('id')->get() as $r) {
            $rules[] = ['revenue_type' => $r->revenue_type, 'tier_code' => $r->tier_code, 'rate_bp' => (int) $r->rate_bp];
        }

        return [
            'version' => (int) $set->version, 'status' => $set->status, 'note' => $set->note, 'created_by' => (int) $set->created_by,
            'effective_from' => Carbon::parse($set->effective_from)->toIso8601String(),
            'created_at' => $set->created_at ? Carbon::parse($set->created_at)->toIso8601String() : null,
            'rules' => $rules, 'types' => self::TYPES, 'tiers' => self::TIERS,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function versions(): array
    {
        return DB::table('commission_rule_sets')->orderByDesc('version')->limit(100)->get()
            ->map(fn ($s) => ['version' => (int) $s->version, 'status' => $s->status, 'note' => $s->note, 'created_by' => (int) $s->created_by,
                'effective_from' => Carbon::parse($s->effective_from)->toIso8601String()])->all();
    }

    /** 每条规则的比例上限（万分比，config billing.commission.max_rate_bp，默认 5000 = 50%） */
    public static function maxRateBp(): int
    {
        return max(1, min(10000, (int) config('billing.commission.max_rate_bp', 5000)));
    }

    /**
     * 校验并规整一组规则：类型 / 等级编码合法、比例 0–上限的整数、不重复；同一收入类型等级越高比例不得更低
     * （BASIC ≤ GROWTH ≤ CORE ≤ STRATEGIC；某等级没单独写就按该类型的 * 算）。不合格抛 422。
     *
     * @param  list<array<string, mixed>>  $rules
     * @return array<string, array{revenue_type:string, tier_code:string, rate_bp:int}>
     */
    public function validate(array $rules): array
    {
        $max = self::maxRateBp();
        $clean = [];
        foreach ($rules as $r) {
            $type = strtoupper((string) ($r['revenue_type'] ?? ''));
            $tier = strtoupper(trim((string) ($r['tier_code'] ?? '')));
            $bp = $r['rate_bp'] ?? null;
            if (! isset(self::TYPES[$type])) {
                throw BillingException::invalid('INVALID_RULES', '收入类型不对：'.$type);
            }
            if ($tier === '' || ($tier !== '*' && ! preg_match('/^[A-Z][A-Z0-9_]{0,23}$/', $tier))) {
                throw BillingException::invalid('INVALID_RULES', '等级编码不对：'.$tier);
            }
            if (! is_numeric($bp) || (int) $bp < 0 || (int) $bp > 10000 || (int) $bp != $bp) {
                throw BillingException::invalid('INVALID_RULES', '比例要是 0–10000 的整数（万分比）', ['revenue_type' => $type, 'tier_code' => $tier]);
            }
            if ((int) $bp > $max) {
                throw BillingException::invalid('RATE_ABOVE_CAP', '比例不能超过上限 '.rtrim(rtrim(number_format($max / 100, 2, '.', ''), '0'), '.').'%',
                    ['revenue_type' => $type, 'tier_code' => $tier, 'rate_bp' => (int) $bp, 'max_rate_bp' => $max]);
            }
            $k = $type.'|'.$tier;
            if (isset($clean[$k])) {
                throw BillingException::invalid('INVALID_RULES', '同一收入类型和等级重复了', ['revenue_type' => $type, 'tier_code' => $tier]);
            }
            $clean[$k] = ['revenue_type' => $type, 'tier_code' => $tier, 'rate_bp' => (int) $bp];
        }
        if ($clean === []) {
            throw BillingException::invalid('INVALID_RULES', '规则不能为空');
        }
        foreach (array_keys(self::TYPES) as $type) {
            $prev = null;
            foreach (array_keys(self::TIERS) as $tier) {
                $bp = $clean[$type.'|'.$tier]['rate_bp'] ?? $clean[$type.'|*']['rate_bp'] ?? null;
                if ($bp === null) {
                    continue;
                }
                if ($prev !== null && $bp < $prev[1]) {
                    throw BillingException::invalid('RATE_NOT_MONOTONIC', self::TYPES[$type].'：'.self::TIERS[$tier].'的比例不能低于'.self::TIERS[$prev[0]],
                        ['revenue_type' => $type, 'tier_code' => $tier, 'rate_bp' => $bp, 'lower_tier' => $prev[0], 'lower_rate_bp' => $prev[1]]);
                }
                $prev = [$tier, $bp];
            }
        }

        return $clean;
    }

    /**
     * 提交规则修改（双审第一步）：只记一张待复核的变更单，当前版本照常生效；另一位平台管理员复核通过才生成新版本。
     * 同一时间只能有一张待复核的变更单。$rules: [{revenue_type, tier_code, rate_bp}]
     *
     * @param  list<array<string, mixed>>  $rules
     * @return array<string, mixed>
     */
    public function submit(array $rules, int $operator, ?string $note, ?int $baseVersion = null): array
    {
        if ($operator <= 0) {
            throw BillingException::conflict('DUAL_REVIEW_REQUIRED', '发起人不能为空');
        }
        $clean = $this->validate($rules);
        $change = DB::transaction(function () use ($clean, $operator, $note, $baseVersion) {
            $cur = DB::table('commission_rule_sets')->orderByDesc('version')->lockForUpdate()->first();
            $curVersion = (int) ($cur->version ?? 0);
            if ($baseVersion !== null && $cur !== null && $curVersion !== $baseVersion) {
                throw BillingException::conflict('STALE_VERSION', '规则已被别人改过，请刷新后再改', ['current_version' => $curVersion]);
            }
            $pending = DB::table('commission_rule_changes')->where('status', 'PENDING')->lockForUpdate()->first();
            if ($pending !== null) {
                throw BillingException::conflict('CHANGE_PENDING', '已有一份规则修改在等待复核，请先复核或拒绝', ['change_id' => (int) $pending->id]);
            }
            $id = DB::table('commission_rule_changes')->insertGetId([
                'base_version' => $curVersion, 'rules' => json_encode(array_values($clean), JSON_UNESCAPED_UNICODE),
                'note' => $note !== null ? mb_substr($note, 0, 255) : null, 'status' => 'PENDING', 'requested_by' => $operator,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            return DB::table('commission_rule_changes')->where('id', $id)->first();
        });

        return $this->presentChange($change, $operator);
    }

    /**
     * 复核通过（双审第二步）：复核人 ≠ 发起人；生成新版本（effective_from = 复核时刻，created_by = 发起人），旧版本 RETIRED。
     *
     * @return array<string, mixed>
     */
    public function approveChange(int $id, int $reviewer, ?string $note = null): array
    {
        if ($reviewer <= 0) {
            throw BillingException::conflict('DUAL_REVIEW_REQUIRED', '复核人不能为空');
        }
        $change = DB::transaction(function () use ($id, $reviewer, $note) {
            $cur = DB::table('commission_rule_sets')->orderByDesc('version')->lockForUpdate()->first();
            $c = $this->lockPending($id);
            if ((int) $c->requested_by === $reviewer || (class_exists(\Jdy2\OpsClient\SameStaff::class) && \Jdy2\OpsClient\SameStaff::same((int) $c->requested_by, $reviewer))) { // Y1：按员工判
                throw new BillingException('TWO_PERSON_REQUIRED', '不能复核自己提交的规则修改，请另一位平台管理员复核', 403);
            }
            if ((int) ($cur->version ?? 0) !== (int) $c->base_version) {
                throw BillingException::conflict('STALE_VERSION', '提交后规则已有新版本，这份修改已过时，请拒绝后重新提交', ['current_version' => (int) ($cur->version ?? 0)]);
            }
            // 复核时按当前上限 / 单调规则再校验一次（上限可能已调低）
            $clean = $this->validate(json_decode((string) $c->rules, true) ?: []);
            $version = (int) ($cur->version ?? 0) + 1;
            $now = now();
            DB::table('commission_rule_sets')->where('status', 'ACTIVE')->update(['status' => 'RETIRED', 'updated_at' => $now]);
            $setId = DB::table('commission_rule_sets')->insertGetId([
                'version' => $version, 'status' => 'ACTIVE', 'note' => $c->note, 'created_by' => (int) $c->requested_by,
                'effective_from' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
            foreach ($clean as $r) {
                DB::table('commission_rules')->insert($r + ['rule_set_id' => $setId, 'version' => $version, 'created_at' => $now, 'updated_at' => $now]);
            }
            DB::table('commission_rule_changes')->where('id', $c->id)->update([
                'status' => 'APPROVED', 'reviewed_by' => $reviewer, 'reviewed_at' => $now,
                'review_note' => $note !== null ? mb_substr($note, 0, 255) : null, 'result_version' => $version, 'updated_at' => $now,
            ]);

            return DB::table('commission_rule_changes')->where('id', $c->id)->first();
        });

        return $this->presentChange($change, $reviewer);
    }

    /**
     * 拒绝（必须写原因）：变更单作废，不生成版本。发起人自己拒绝 = 撤回。
     *
     * @return array<string, mixed>
     */
    public function rejectChange(int $id, int $operator, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw BillingException::invalid('REASON_REQUIRED', '请填写拒绝原因');
        }
        $change = DB::transaction(function () use ($id, $operator, $reason) {
            $c = $this->lockPending($id);
            DB::table('commission_rule_changes')->where('id', $c->id)->update([
                'status' => 'REJECTED', 'reviewed_by' => $operator, 'reviewed_at' => now(), 'review_note' => mb_substr($reason, 0, 255), 'updated_at' => now(),
            ]);

            return DB::table('commission_rule_changes')->where('id', $c->id)->first();
        });

        return $this->presentChange($change, $operator);
    }

    private function lockPending(int $id): object
    {
        $c = DB::table('commission_rule_changes')->where('id', $id)->lockForUpdate()->first() ?? throw BillingException::notFound('规则修改单不存在');
        if ($c->status !== 'PENDING') {
            throw BillingException::conflict('CHANGE_NOT_PENDING', '这份规则修改已处理', ['status' => $c->status]);
        }

        return $c;
    }

    public function pendingChange(): ?object
    {
        return DB::table('commission_rule_changes')->where('status', 'PENDING')->orderByDesc('id')->first();
    }

    /** @return list<array<string, mixed>> */
    public function changes(int $viewer, int $limit = 50): array
    {
        return DB::table('commission_rule_changes')->orderByDesc('id')->limit($limit)->get()->map(fn ($c) => $this->presentChange($c, $viewer))->all();
    }

    /**
     * 变更单展示：含相对提交时基准版本的逐项差异（diff）。requested_by_me 给前端判断「不能复核自己的」。
     *
     * @return array<string, mixed>
     */
    public function presentChange(object $c, int $viewer = 0): array
    {
        $rules = json_decode((string) $c->rules, true) ?: [];
        $base = [];
        $baseSet = DB::table('commission_rule_sets')->where('version', (int) $c->base_version)->first();
        if ($baseSet !== null) {
            foreach (DB::table('commission_rules')->where('rule_set_id', $baseSet->id)->get() as $r) {
                $base[$r->revenue_type.'|'.$r->tier_code] = (int) $r->rate_bp;
            }
        }
        $diff = [];
        $seen = [];
        foreach ($rules as $r) {
            $k = $r['revenue_type'].'|'.$r['tier_code'];
            $seen[$k] = true;
            $from = $base[$k] ?? null;
            if ($from !== (int) $r['rate_bp']) {
                $diff[] = ['revenue_type' => $r['revenue_type'], 'tier_code' => $r['tier_code'], 'from_bp' => $from, 'to_bp' => (int) $r['rate_bp']];
            }
        }
        foreach ($base as $k => $bp) {
            if (! isset($seen[$k])) {
                [$t, $tier] = explode('|', $k, 2);
                $diff[] = ['revenue_type' => $t, 'tier_code' => $tier, 'from_bp' => $bp, 'to_bp' => null];
            }
        }
        $iso = fn ($v) => $v ? Carbon::parse($v)->toIso8601String() : null;

        return [
            'id' => (int) $c->id, 'status' => $c->status, 'base_version' => (int) $c->base_version, 'note' => $c->note,
            'rules' => $rules, 'diff' => $diff,
            'requested_by' => (int) $c->requested_by, 'requested_by_me' => $viewer > 0 && (int) $c->requested_by === $viewer,
            'reviewed_by' => $c->reviewed_by !== null ? (int) $c->reviewed_by : null, 'reviewed_at' => $iso($c->reviewed_at),
            'review_note' => $c->status === 'APPROVED' ? $c->review_note : null,
            'reject_reason' => $c->status === 'REJECTED' ? $c->review_note : null,
            'result_version' => $c->result_version !== null ? (int) $c->result_version : null,
            'created_at' => $iso($c->created_at),
        ];
    }
}
