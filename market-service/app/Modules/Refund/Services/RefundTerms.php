<?php

namespace App\Modules\Refund\Services;

use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;

/**
 * 付款前同意的退款规则（契约 69 §6）。版本和原文放 mkt_settings（refund_terms.version / refund_terms.text），没设就用下面的默认稿。
 * 同意记录只新增：谁、什么时候、哪一版、当时的原文。原文由服务端按版本取，不收页面传来的。
 */
final class RefundTerms
{
    public const VERSION = '2026-12';

    public const TEXT = '我已知道：本应用属于数字化商品。安装成功后，不支持退款；安装失败且无法修复的，全额退回企业余额。应用出现故障，可随时报修。法律另有规定的，按法律规定处理。';

    /** @return array{version: string, text: string, required: bool} */
    public static function current(): array
    {
        $s = DB::table('mkt_settings')->whereIn('key', ['refund_terms.version', 'refund_terms.text', 'refund_terms.required'])->pluck('value', 'key');
        $own = ! empty($s['refund_terms.version']) && ! empty($s['refund_terms.text']); // 版本和原文要一起设，只设一个不算

        return ['version' => $own ? (string) $s['refund_terms.version'] : self::VERSION, 'text' => $own ? (string) $s['refund_terms.text'] : self::TEXT, 'required' => ($s['refund_terms.required'] ?? '') === 'on'];
    }

    /** 下单前检查；返回要存的那一版，没有同意（且现在不强制）返回 null */
    public static function check(?array $in, int $payCents): ?array
    {
        $cur = self::current();
        $agreed = filter_var($in['agreed'] ?? false, FILTER_VALIDATE_BOOLEAN);
        if (! $agreed) {
            if ($cur['required'] && $payCents > 0) {
                throw new MarketException('REFUND_TERMS_REQUIRED', '请先勾选同意退款规则', 422, ['terms' => $cur]);
            }

            return null;
        }
        if ((string) ($in['version'] ?? '') !== $cur['version']) {
            throw new MarketException('REFUND_TERMS_CHANGED', '退款规则刚更新了，请重新看一遍再勾选', 409, ['terms' => $cur]);
        }

        return $cur;
    }

    public static function save(string $orderNo, int $companyId, int $userId, array $terms): void
    {
        DB::table('mkt_order_consents')->insertOrIgnore(['order_no' => $orderNo, 'company_id' => $companyId, 'user_id' => $userId, 'terms_version' => $terms['version'], 'terms_text' => $terms['text'],
            'terms_sha256' => hash('sha256', $terms['text']), 'agreed_at' => Clock::ts(), 'created_at' => now()]);
    }

    public static function of(string $orderNo): ?array
    {
        $c = DB::table('mkt_order_consents')->where('order_no', $orderNo)->first();

        return $c === null ? null : ['user_id' => (int) $c->user_id, 'version' => $c->terms_version, 'text' => $c->terms_text, 'agreed_at' => $c->agreed_at];
    }
}
