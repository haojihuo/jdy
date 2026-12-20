<?php

namespace App\Billing\Invoice;

use App\Billing\Support\BillingException;
use Illuminate\Support\Facades\DB;

/**
 * 平台开票配置（H5，用户 12-20：「开票这一块，做成配置项吧」）。
 * 一行 JSON（invoice_settings），平台超管在「平台管理 → 财务审核 → 开票 → 开票配置」改；带版本号防止两人同时改互相覆盖；
 * 每次保存记一条审计（audit_logs action=invoice.settings.save，前后值都在）。
 * 没保存过时一律用 DEFAULTS（按 product/06 方案建议值）。
 */
class InvoiceSettings
{
    public const CATEGORIES = [
        'plan' => '套餐',
        'pack' => '点数包 / 资源包',
        'market' => '应用市场订单',
        'other' => '其他',
        'recharge' => '充值（仅「按充值开票」时用）',
    ];

    public const TYPES = ['digital_normal' => '数电普票', 'digital_special' => '数电专票'];

    public const PROVIDERS = ['huifu' => '汇付', 'nuonuo' => '诺诺', 'baiwang' => '百望'];

    public const DEFAULTS = [
        'enabled' => true,
        'issue_mode' => 'manual',          // manual 人工开票 / auto 自动开票
        'auto_provider' => '',             // huifu / nuonuo / baiwang；空 = 未选
        'seller' => [                      // 开票主体（销售方）：平台公司。空时企业端不能提交申请
            'name' => '',
            'tax_no' => '',
            'taxpayer_type' => '',         // general 一般纳税人 / small 小规模纳税人
            'address_phone' => '',
            'bank_account' => '',          // 开户行及账号
        ],
        'types' => ['digital_normal' => true, 'digital_special' => true],
        'special_requires_cert' => true,   // 专票要求企业已认证
        'uncertified_normal_allowed' => true, // 未认证企业可以开普票
        'tax_map' => [
            'plan' => ['item_name' => '*信息技术服务*软件服务费', 'rate_bp' => 600],
            'pack' => ['item_name' => '*信息技术服务*软件服务费', 'rate_bp' => 600],
            'market' => ['item_name' => '*信息技术服务*软件服务费', 'rate_bp' => 600],
            'other' => ['item_name' => '*信息技术服务*软件服务费', 'rate_bp' => 600],
            'recharge' => ['item_name' => '*预付卡销售*预付卡充值', 'rate_bp' => 0],
        ],
        'allow_recharge' => false,         // 充值可开票（= 改为「按充值开」，消费不再开）
        'allow_gift' => false,             // 赠送金部分可开票（只在按消费开时有意义）
        'min_amount_cents' => 0,           // 单张最低金额；0 = 不限
        'apply_within_days' => 365,        // 订单 / 充值后多少天内可申请
        'need_review' => true,             // 申请要平台审核
        'reviewer_user_ids' => [],         // 除平台超管外，还能审核 / 开票的平台账号（用户编号）
    ];

    /** @return array<string, mixed> */
    public function get(): array
    {
        $row = DB::table('invoice_settings')->orderBy('id')->first();
        $saved = $row !== null ? (json_decode((string) $row->values, true) ?: []) : [];

        return self::merge(self::DEFAULTS, is_array($saved) ? $saved : []);
    }

    /** @return array{values: array<string, mixed>, version: int, updated_at: ?string, updated_by_name: ?string, saved: bool} */
    public function present(): array
    {
        $row = DB::table('invoice_settings')->orderBy('id')->first();

        return [
            'values' => $this->get(),
            'defaults' => self::DEFAULTS,
            'version' => (int) ($row->version ?? 0),
            'updated_at' => ($row->updated_at ?? null) !== null ? \Illuminate\Support\Carbon::parse($row->updated_at)->toIso8601String() : null,
            'updated_by_name' => $row->updated_by_name ?? null,
            'saved' => $row !== null,
            'categories' => self::CATEGORIES,
            'types' => self::TYPES,
            'providers' => array_map(fn (string $code, string $label) => ['code' => $code, 'label' => $label, 'ready' => AutoIssuers::ready($code)], array_keys(self::PROVIDERS), self::PROVIDERS),
        ];
    }

    /**
     * @param  array<string, mixed>  $in
     * @return array{0: array<string, mixed>, 1: array<string, mixed>} [前值, 新值]
     */
    public function save(int $version, array $in, int $actor, string $actorName): array
    {
        return DB::transaction(function () use ($version, $in, $actor, $actorName): array {
            $row = DB::table('invoice_settings')->orderBy('id')->lockForUpdate()->first();
            $current = (int) ($row->version ?? 0);
            if ($version !== $current) {
                throw BillingException::conflict('VERSION_CONFLICT', '配置已被别人改过，请刷新页面后再改', ['version' => $current]);
            }
            $before = $this->get();
            $after = $this->validated(self::merge($before, $in));
            $data = ['values' => json_encode($after, JSON_UNESCAPED_UNICODE), 'version' => $current + 1, 'updated_by' => $actor, 'updated_by_name' => mb_substr($actorName, 0, 64), 'updated_at' => now()];
            if ($row === null) {
                DB::table('invoice_settings')->insert($data + ['created_at' => now()]);
            } else {
                DB::table('invoice_settings')->where('id', $row->id)->update($data);
            }

            return [$before, $after];
        });
    }

    /** 开票主体是否填好（名称 + 税号必填） */
    public static function sellerReady(array $s): bool
    {
        return trim((string) ($s['seller']['name'] ?? '')) !== '' && trim((string) ($s['seller']['tax_no'] ?? '')) !== '';
    }

    /** 按商品类别取税目、税率 @return array{item_name: string, rate_bp: int} */
    public static function taxFor(array $s, string $category): array
    {
        $m = $s['tax_map'][$category] ?? $s['tax_map']['other'] ?? self::DEFAULTS['tax_map']['other'];

        return ['item_name' => (string) $m['item_name'], 'rate_bp' => (int) $m['rate_bp']];
    }

    /** 当前口径：充值可开票 → 按充值开；否则按消费开 */
    public static function basis(array $s): string
    {
        return ! empty($s['allow_recharge']) ? 'RECHARGE' : 'CONSUME';
    }

    /**
     * @param  array<string, mixed>  $s
     * @return array<string, mixed>
     */
    private function validated(array $s): array
    {
        $bad = fn (string $field, string $msg) => BillingException::invalid('INVOICE_SETTINGS_INVALID', $msg, ['field' => $field]);
        $out = self::DEFAULTS;
        $out['enabled'] = (bool) $s['enabled'];
        $mode = (string) $s['issue_mode'];
        if (! in_array($mode, ['manual', 'auto'], true)) {
            throw $bad('issue_mode', '开票方式只能是人工开票或自动开票');
        }
        $out['issue_mode'] = $mode;
        $provider = (string) ($s['auto_provider'] ?? '');
        if ($provider !== '' && ! isset(self::PROVIDERS[$provider])) {
            throw $bad('auto_provider', '自动开票服务商只能选汇付、诺诺或百望');
        }
        $out['auto_provider'] = $provider;

        $seller = (array) ($s['seller'] ?? []);
        foreach (['name' => 128, 'tax_no' => 20, 'taxpayer_type' => 16, 'address_phone' => 200, 'bank_account' => 200] as $k => $max) {
            $v = trim((string) ($seller[$k] ?? ''));
            if (mb_strlen($v) > $max) {
                throw $bad('seller.'.$k, '开票主体的「'.$k.'」太长了');
            }
            $out['seller'][$k] = $v;
        }
        $tax = strtoupper($out['seller']['tax_no']);
        if ($tax !== '' && preg_match('/^[0-9A-Z]{15}$|^[0-9A-Z]{18}$|^[0-9A-Z]{20}$/', $tax) !== 1) {
            throw $bad('seller.tax_no', '开票主体的纳税人识别号应为 15、18 或 20 位数字和大写字母');
        }
        $out['seller']['tax_no'] = $tax;
        if (! in_array($out['seller']['taxpayer_type'], ['', 'general', 'small'], true)) {
            throw $bad('seller.taxpayer_type', '纳税人类型只能是一般纳税人或小规模纳税人');
        }

        $types = (array) ($s['types'] ?? []);
        $out['types'] = ['digital_normal' => (bool) ($types['digital_normal'] ?? false), 'digital_special' => (bool) ($types['digital_special'] ?? false)];
        if (! in_array(true, $out['types'], true)) {
            throw $bad('types', '至少要允许一种发票类型');
        }
        $out['special_requires_cert'] = (bool) $s['special_requires_cert'];
        $out['uncertified_normal_allowed'] = (bool) $s['uncertified_normal_allowed'];

        foreach (array_keys(self::CATEGORIES) as $cat) {
            $m = (array) ($s['tax_map'][$cat] ?? []);
            $name = trim((string) ($m['item_name'] ?? ''));
            $rate = $m['rate_bp'] ?? null;
            if ($name === '' || mb_strlen($name) > 100) {
                throw $bad('tax_map.'.$cat.'.item_name', '「'.self::CATEGORIES[$cat].'」的税目名不能为空，也不能超过 100 个字');
            }
            if (! is_numeric($rate) || (int) $rate < 0 || (int) $rate > 1700 || (int) $rate != $rate) {
                throw $bad('tax_map.'.$cat.'.rate_bp', '「'.self::CATEGORIES[$cat].'」的税率要在 0% 到 17% 之间');
            }
            $out['tax_map'][$cat] = ['item_name' => $name, 'rate_bp' => (int) $rate];
        }
        $out['allow_recharge'] = (bool) $s['allow_recharge'];
        $out['allow_gift'] = (bool) $s['allow_gift'];
        $min = $s['min_amount_cents'];
        if (! is_numeric($min) || (int) $min < 0 || (int) $min > 100_000_000_00) {
            throw $bad('min_amount_cents', '单张最低金额不对');
        }
        $out['min_amount_cents'] = (int) $min;
        $days = $s['apply_within_days'];
        if (! is_numeric($days) || (int) $days < 1 || (int) $days > 3650) {
            throw $bad('apply_within_days', '申请时限要在 1 到 3650 天之间');
        }
        $out['apply_within_days'] = (int) $days;
        $out['need_review'] = (bool) $s['need_review'];
        $ids = [];
        foreach ((array) ($s['reviewer_user_ids'] ?? []) as $u) {
            if (! is_numeric($u) || (int) $u <= 0) {
                throw $bad('reviewer_user_ids', '开票审核人要填用户编号（正整数）');
            }
            $ids[] = (int) $u;
        }
        $out['reviewer_user_ids'] = array_values(array_unique(array_slice($ids, 0, 50)));

        return $out;
    }

    /**
     * 深合并：$over 里有的键覆盖 $base（列表类直接替换）。
     *
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $over
     * @return array<string, mixed>
     */
    private static function merge(array $base, array $over): array
    {
        foreach ($over as $k => $v) {
            if (! array_key_exists($k, $base)) {
                continue; // 未知键忽略
            }
            if (is_array($v) && is_array($base[$k]) && ! array_is_list($base[$k]) && $base[$k] !== []) {
                $base[$k] = self::merge($base[$k], $v);
            } else {
                $base[$k] = $v;
            }
        }

        return $base;
    }
}
