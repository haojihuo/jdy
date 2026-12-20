<?php

namespace App\Billing\Invoice;

/**
 * 自动开票服务商（汇付 / 诺诺 / 百望）的接口抽象。H5 本次只做占位：三家都「未接入」，ready() 一律 false；
 * 平台在配置里选了自动开票但服务商没接入时，申请自动回落人工开票，并在审核台写明原因。
 *
 * 以后接入某一家：实现 AutoIssueProvider（issue / red / query），在 PROVIDERS 里登记类名，ready() 判断密钥是否配好即可，
 * InvoiceService 里「审核通过后」这一处会自动改走自动开票。真实密钥需要用户提供，这里不放任何密钥。
 */
final class AutoIssuers
{
    /** @var array<string, class-string<AutoIssueProvider>> */
    private const PROVIDERS = [];

    public static function ready(string $code): bool
    {
        $cls = self::PROVIDERS[$code] ?? null;

        return $cls !== null && app($cls)->ready();
    }

    public static function get(string $code): ?AutoIssueProvider
    {
        $cls = self::PROVIDERS[$code] ?? null;

        return $cls !== null ? app($cls) : null;
    }

    /**
     * 按配置决定这张申请实际怎么开：返回 [实际方式, 说明]。
     *
     * @param  array<string, mixed>  $settings
     * @return array{0: string, 1: ?string}
     */
    public static function decide(array $settings): array
    {
        if (($settings['issue_mode'] ?? 'manual') !== 'auto') {
            return ['MANUAL', null];
        }
        $code = (string) ($settings['auto_provider'] ?? '');
        if ($code === '') {
            return ['MANUAL', '平台选了自动开票，但没选服务商，已转人工开票'];
        }
        $label = InvoiceSettings::PROVIDERS[$code] ?? $code;
        if (! self::ready($code)) {
            return ['MANUAL', '平台选了自动开票（'.$label.'），但还没接入，已转人工开票'];
        }

        return ['AUTO:'.$code, null];
    }
}
