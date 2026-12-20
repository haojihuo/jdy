<?php

namespace App\Page\Admin;

use App\Models\PageSetting;
use App\Support\Billing\BillingClient;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 页面助手（AI 生成页面）对哪些企业开放（平台后台 X5；方案 A4 C4、契约 23 E6）。
 *
 * 三种方式（pg_settings 的 assist_access 一行）：
 *   all   全开：所有企业都能用（花钱照样按套餐 f_page_assist、点数余额拦）。
 *   plan  按套餐 + 平台名单：套餐里开了 f_page_assist 的企业，加上名单里的企业。
 *         套餐怎么判和服务里 billing.feature 中间件同一口径：平台企业 / INTERNAL 版 / 计费总开关关着 = 不受限；
 *         快照里没登记这一项、或 billing 暂时问不到 = 放行（fail-open，D11）；不接计费（BILLING_ENABLED=false）= 放行。
 *   list  只按名单（= 原来 .env 的 PAGE_AI_COMPANIES 的意思；名单空 = 谁都不能用）。
 *
 * 回退兼容：库里没有这一行 / 表还没建 / 读库出错 / 存的值坏了 → 用 .env 的 PAGE_AI_COMPANIES（list 方式），
 * 部署前后的行为完全一样。平台「恢复为默认」= 删掉这一行。
 * 读库结果缓存 page.settings_cache_seconds 秒（缺省 15）：改完最多晚这么久对所有企业生效。
 */
final class AssistAccess
{
    public const KEY = 'assist_access';

    public const MODES = ['all', 'plan', 'list'];

    public const MAX_COMPANIES = 500;

    private const CACHE_KEY = 'pg:settings:assist_access';

    public function __construct(private readonly BillingClient $billing) {}

    /** @return array{mode: string, company_ids: list<int>} .env 的默认值 */
    public static function envDefault(): array
    {
        return ['mode' => 'list', 'company_ids' => self::cleanIds((array) config('assistant.companies'))];
    }

    /**
     * 现在生效的设置。
     *
     * @return array{mode: string, company_ids: list<int>, source: string, version: int, reason: ?string, updated_by: int, updated_at: ?string}
     */
    public function current(): array
    {
        $ttl = (int) config('page.settings_cache_seconds', 15);
        $read = fn (): array => $this->read();
        $row = $ttl > 0 ? Cache::remember(self::CACHE_KEY, $ttl, $read) : $read();

        return $row;
    }

    /** 这家企业现在能不能用页面助手（只看开放范围；模型密钥有没有配在 Assistant::disabledReason 里另判） */
    public function allows(int $companyId): bool
    {
        return $this->reasonFor($companyId) === null;
    }

    /** 不能用时回一句给人看的原因；能用回 null */
    public function reasonFor(int $companyId): ?string
    {
        if ($companyId <= 0) {
            return '这家企业还没有开通页面助手。';
        }
        $cur = $this->current();
        if ($cur['mode'] === 'all' || in_array($companyId, $cur['company_ids'], true)) {
            return null;
        }
        if ($cur['mode'] === 'plan') {
            return $this->planAllows($companyId) ? null : '当前套餐不含页面助手，请升级套餐或联系平台开通。';
        }

        return '这家企业还没有开通页面助手。';
    }

    /**
     * 存（L2：调用方已核对二次确认和原因）。$expectedVersion：页面上读到的版本（没有这一行时是 0），对不上回 null（有人先改了）。
     *
     * @param  list<int>  $companyIds
     * @return array{before: array<string, mixed>, after: array<string, mixed>}|null
     */
    public function save(string $mode, array $companyIds, string $reason, int $userId, int $expectedVersion): ?array
    {
        $before = $this->read();
        $value = ['mode' => $mode, 'company_ids' => self::cleanIds($companyIds)];
        $ok = DB::transaction(function () use ($value, $reason, $userId, $expectedVersion): bool {
            $row = PageSetting::query()->where('key', self::KEY)->lockForUpdate()->first();
            if ($row === null) {
                if ($expectedVersion !== 0) {
                    return false;
                }
                try {
                    PageSetting::query()->create(['key' => self::KEY, 'value' => $value, 'version' => 1, 'reason' => mb_substr($reason, 0, 200), 'updated_by' => $userId]);
                } catch (QueryException) {
                    return false; // 两个人同时第一次存：唯一索引拦住后一个
                }

                return true;
            }
            if ((int) $row->version !== $expectedVersion) {
                return false;
            }
            $row->value = $value;
            $row->version = (int) $row->version + 1;
            $row->reason = mb_substr($reason, 0, 200);
            $row->updated_by = $userId;
            $row->save();

            return true;
        });
        Cache::forget(self::CACHE_KEY);
        if (! $ok) {
            return null;
        }

        return ['before' => $before, 'after' => $this->read()];
    }

    /**
     * 恢复为 .env 默认（删掉库里这一行）。
     *
     * @return array{before: array<string, mixed>, after: array<string, mixed>}|null
     */
    public function reset(int $expectedVersion): ?array
    {
        $before = $this->read();
        $deleted = DB::transaction(function () use ($expectedVersion): bool {
            $row = PageSetting::query()->where('key', self::KEY)->lockForUpdate()->first();
            if ($row === null || (int) $row->version !== $expectedVersion) {
                return false;
            }
            $row->delete();

            return true;
        });
        Cache::forget(self::CACHE_KEY);

        return $deleted ? ['before' => $before, 'after' => $this->read()] : null;
    }

    /**
     * @param  array<mixed>  $ids
     * @return list<int>
     */
    public static function cleanIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $n = (int) $id;
                if ($n > 0 && $n <= 999_999_999_999_999_999) {
                    $out[$n] = $n;
                }
            }
        }
        ksort($out);

        return array_slice(array_values($out), 0, self::MAX_COMPANIES);
    }

    /** @return array{mode: string, company_ids: list<int>, source: string, version: int, reason: ?string, updated_by: int, updated_at: ?string} */
    private function read(): array
    {
        $env = self::envDefault() + ['source' => 'env', 'version' => 0, 'reason' => null, 'updated_by' => 0, 'updated_at' => null];
        try {
            $row = PageSetting::query()->where('key', self::KEY)->first();
        } catch (Throwable $e) {
            // 表还没建（先发代码后迁移）、库暂时连不上：退回 .env，不让助手整体挂掉
            Log::warning('page.assist_access.read_failed', ['error' => class_basename($e)]);

            return $env;
        }
        if ($row === null) {
            return $env;
        }
        $v = is_array($row->value) ? $row->value : [];
        $mode = (string) ($v['mode'] ?? '');
        if (! in_array($mode, self::MODES, true) || ! is_array($v['company_ids'] ?? null)) {
            Log::warning('page.assist_access.bad_value', ['version' => (int) $row->version]);

            return $env + ['invalid' => true];
        }

        return [
            'mode' => $mode,
            'company_ids' => self::cleanIds($v['company_ids']),
            'source' => 'db',
            'version' => (int) $row->version,
            'reason' => $row->reason,
            'updated_by' => (int) $row->updated_by,
            'updated_at' => $row->updated_at?->toIso8601String(),
        ];
    }

    private function planAllows(int $companyId): bool
    {
        if (! $this->billing->enabled()) {
            return true;
        }
        $snap = $this->billing->entitlements($companyId);
        if ($snap === null || BillingClient::unrestricted($snap)) {
            return true;
        }
        $on = $snap['features']['f_page_assist'] ?? null;

        return $on === null || (int) $on === 1;
    }
}
