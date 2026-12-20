<?php

namespace App\Http\Controllers\Admin;

use App\Billing\AuditLogger;
use App\Billing\Partner\TypedWalletService;
use App\Billing\Support\Api;
use App\Billing\Support\BillingException;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * 平台端：全局钱包类型（product/13 H3；P1 §4.2 的 25 项属性）。
 * 保存时校验「禁止的组合」；编码不能改；没有删除（用过的只能停用）；有余额的类型不能停用。
 */
class WalletTypesAdminController extends Controller
{
    public function __construct(
        private readonly TypedWalletService $typed,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * 平台配置页（J 包，Api.PartnerCore.WalletType）用平铺字段和少数不同的名字；billing 内部按 rules 存。
     * 这里双向翻译：读时 rules 平铺到顶层（同时保留 rules），写时顶层字段收进 rules。
     */
    private const ALIASES = [
        'penalizable' => 'penaltyable',
        'withdraw_targets' => 'withdraw_to',
        'min_recharge_cents' => 'recharge_min_cents',
        'max_recharge_cents' => 'recharge_max_cents',
        'penalty_appeal_days' => 'appeal_days',
    ];

    /** 不是规则的顶层字段 */
    private const CORE = ['id', 'code', 'name', 'description', 'nature', 'rules', 'status', 'enabled', 'sort', 'version', 'in_use',
        'accounts', 'total_available_cents', 'total_gift_cents', 'total_frozen_cents', 'updated_at', 'created_at'];

    /** @return array<string, mixed> */
    private function present(object $t): array
    {
        $sum = DB::table('typed_wallets')->where('wallet_code', $t->code)
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(available_cents),0) as a, COALESCE(SUM(gift_cents),0) as g, COALESCE(SUM(frozen_cents),0) as f')->first();
        $rules = (array) $t->rules;
        $flat = $rules;
        foreach (self::ALIASES as $outside => $inside) {
            if (array_key_exists($inside, $rules)) {
                $flat[$outside] = $rules[$inside];
            }
        }
        $inUse = (int) ($sum->n ?? 0) > 0;

        return $flat + [
            'id' => (int) $t->id,
            'code' => $t->code,
            'name' => $t->name,
            'description' => $t->description,
            'nature' => $t->nature,
            'rules' => $rules,
            'status' => (int) $t->status === 1 ? 'ACTIVE' : 'DISABLED',
            'enabled' => (int) $t->status === 1,
            'in_use' => $inUse,
            'version' => (int) $t->version,
            'sort' => (int) $t->sort,
            'accounts' => (int) ($sum->n ?? 0),
            'total_available_cents' => (int) ($sum->a ?? 0),
            'total_gift_cents' => (int) ($sum->g ?? 0),
            'total_frozen_cents' => (int) ($sum->f ?? 0),
            'updated_at' => $t->updated_at ? Carbon::parse($t->updated_at)->toIso8601String() : null,
        ];
    }

    /** 请求里的规则：rules 对象 + 顶层平铺字段（别名翻成内部名） @return array<string, mixed> */
    private function incomingRules(Request $request): array
    {
        $rules = (array) $request->input('rules', []);
        foreach ($request->except(self::CORE) as $k => $v) {
            $rules[self::ALIASES[$k] ?? $k] = $v;
        }

        return $rules;
    }

    /** status 认 1/0、ACTIVE/DISABLED，也认 enabled */
    private static function statusOf(array $in, int $default): int
    {
        if (isset($in['enabled'])) {
            return (int) (bool) $in['enabled'];
        }
        if (! isset($in['status'])) {
            return $default;
        }

        return in_array(strtoupper((string) $in['status']), ['1', 'ACTIVE', 'ENABLED'], true) ? 1 : 0;
    }

    public function index(): JsonResponse
    {
        return Api::ok(['items' => array_values(array_map(fn ($t) => $this->present($t), $this->typed->types()))]);
    }

    private function rules(): array
    {
        return [
            'name' => 'sometimes|string|max:64',
            'description' => 'sometimes|nullable|string|max:500',
            'nature' => 'sometimes|in:PREPAID,DEPOSIT',
            'rules' => 'sometimes|array',
            'status' => 'sometimes|in:0,1,ACTIVE,DISABLED',
            'enabled' => 'sometimes|boolean',
            'sort' => 'sometimes|integer',
        ];
    }

    public function store(Request $request): JsonResponse
    {
        $in = $request->validate(['code' => ['required', 'string', 'max:32', 'regex:/^[A-Z][A-Z0-9_]{1,31}$/'], 'name' => 'required|string|max:64', 'nature' => 'required|in:PREPAID,DEPOSIT'] + $this->rules());
        if ($this->typed->type($in['code']) !== null) {
            throw BillingException::conflict('DUPLICATE', '钱包类型编码已存在', ['code' => $in['code']]);
        }
        $rules = $this->incomingRules($request);
        TypedWalletService::validateRules($in['nature'], $rules);
        DB::table('wallet_types')->insert([
            'code' => $in['code'], 'name' => $in['name'], 'description' => $in['description'] ?? null, 'nature' => $in['nature'],
            'rules' => json_encode($rules, JSON_UNESCAPED_UNICODE), 'status' => self::statusOf($in, 1),
            'version' => 1, 'sort' => (int) ($in['sort'] ?? 100), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $t = $this->typed->type($in['code']);
        $this->audit->log($request, 'admin.wallet_type.create', 'wallet_type', $t->code, null, $this->present($t));

        return Api::ok($this->present($t));
    }

    public function update(Request $request, ?string $code = null): JsonResponse
    {
        $in = $request->validate(['code' => 'sometimes|string|max:32'] + $this->rules());
        $code = strtoupper((string) ($code ?? ($in['code'] ?? '')));
        // 路由参数也可以是数字 id（J 包按 id 调）
        if (ctype_digit($code)) {
            $code = (string) (DB::table('wallet_types')->where('id', (int) $code)->value('code') ?? '');
        }
        $t = $code !== '' ? $this->typed->type($code) : null;
        if ($t === null) {
            throw BillingException::notFound('钱包类型不存在');
        }
        $before = $this->present($t);
        $nature = $in['nature'] ?? $t->nature;
        // rules 按键合并：只传要改的项
        $rules = array_merge((array) $t->rules, $this->incomingRules($request));
        TypedWalletService::validateRules($nature, $rules);
        $status = self::statusOf($in, (int) $t->status);
        if ($status === 0 && (int) $t->status === 1) {
            $money = (int) DB::table('typed_wallets')->where('wallet_code', $t->code)->sum(DB::raw('available_cents + gift_cents + frozen_cents'));
            if ($money > 0) {
                throw BillingException::conflict('WALLET_RULE_VIOLATION', '还有企业在这个钱包里有余额，不能停用', ['total_cents' => $money]);
            }
        }
        if ($nature !== $t->nature && DB::table('typed_wallets')->where('wallet_code', $t->code)->exists()) {
            throw BillingException::conflict('WALLET_RULE_VIOLATION', '已经开过户的钱包类型不能改会计性质');
        }
        DB::table('wallet_types')->where('id', $t->id)->update([
            'name' => $in['name'] ?? $t->name,
            'description' => array_key_exists('description', $in) ? $in['description'] : $t->description,
            'nature' => $nature,
            'rules' => json_encode($rules, JSON_UNESCAPED_UNICODE),
            'status' => $status,
            'sort' => (int) ($in['sort'] ?? $t->sort),
            'version' => (int) $t->version + 1,
            'updated_at' => now(),
        ]);
        $after = $this->present($this->typed->type($t->code));
        $this->audit->log($request, 'admin.wallet_type.update', 'wallet_type', $t->code, $before, $after);

        return Api::ok($after);
    }
}
