<?php

namespace App\Modules\Govern\Services;

use App\Support\AuditLogger;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 开关，存 mkt_settings；没有这一行 = 关。没有任何 HTTP 接口能改，只能用 market:govern-switch 改，改动写审计。
 *   govern.use_product_requests  新页面上线后打开：旧的 dual-reviews 批准 / 驳回遇到商品处理单返回 USE_PRODUCT_REQUESTS
 *   govern.delete_enabled        定时任务带了 --execute-deletes、并且这个开关开着，才真的删到期商品；关着只列清单
 *   govern.delete_only_ids       允许定时任务删的商品编号。**空 = 一个都不删**，不是「全部」
 */
final class GovernSwitch
{
    public const FLAGS = ['use_product_requests', 'delete_enabled'];

    public static function on(string $key): bool
    {
        return in_array($key, self::FLAGS, true) && self::raw($key) === '1';
    }

    /** @return list<int> */
    public static function onlyIds(): array
    {
        return array_values(array_unique(array_filter(array_map('intval', explode(',', (string) self::raw('delete_only_ids'))), static fn ($x) => $x > 0)));
    }

    public static function all(): array
    {
        return ['use_product_requests' => self::on('use_product_requests'), 'delete_enabled' => self::on('delete_enabled'), 'delete_only_ids' => self::onlyIds()];
    }

    public static function set(string $key, string $value, string $by, string $reason): void
    {
        $v = match (true) {
            in_array($key, self::FLAGS, true) && in_array($value, ['on', 'off'], true) => $value === 'on' ? '1' : '0',
            $key === 'delete_only_ids' && $value === 'none' => '',
            $key === 'delete_only_ids' && (bool) preg_match('/^[1-9]\d{0,17}(,[1-9]\d{0,17})*$/', $value) => $value,
            default => throw MarketException::validation(['value' => ['开关名或取值不对']], '开关名或取值不对'),
        };
        if (trim($by) === '' || trim($reason) === '') {
            throw MarketException::validation(['by' => ['要写明 --by 和 --reason']], '要写明 --by 和 --reason');
        }
        DB::transaction(function () use ($key, $v, $by, $reason) {
            $old = self::raw($key);
            DB::table('mkt_settings')->updateOrInsert(['key' => 'govern.'.$key], ['value' => $v, 'updated_at' => now()]);
            app(AuditLogger::class)->log(null, 'govern.switch', 'setting', 'govern.'.$key, ['value' => $old], ['value' => $v, 'by' => mb_substr($by, 0, 64)], reason: $reason);
        });
    }

    private static function raw(string $key): ?string
    {
        $v = DB::table('mkt_settings')->where('key', 'govern.'.$key)->value('value');

        return $v === null ? null : (string) $v;
    }
}
