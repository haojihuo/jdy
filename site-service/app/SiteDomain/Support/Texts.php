<?php

namespace App\SiteDomain\Support;

use App\SiteDomain\Models\SiteDomain;

/** 给人看的话。不写「备案已核实」：系统不能核实备案。 */
final class Texts
{
    public const REASON = [
        'switch_off' => '自有域名功能还没有开放', 'platform_off' => '平台暂时关闭了自有域名功能', 'not_configured' => '平台还没有配置好 CDN，请稍后再来',
        'feature_not_in_plan' => '当前套餐不含企业官网', 'quota_zero' => '当前套餐不含自有域名',
    ];

    /** code => [给客户的话, action] */
    private const ERROR = [
        'TXT_NOT_FOUND' => ['还没有查到 TXT 验证记录，请检查主机记录和记录值；刚添加的解析可能要等几分钟', 'fix_dns'],
        'CNAME_NOT_FOUND' => ['域名还没有解析到指定地址，请检查 CNAME 记录；刚修改的解析可能要等几分钟', 'fix_dns'],
        'CNAME_TIMEOUT' => ['等待 CNAME 解析超过 30 天，已停止等待。加好解析后点「立即检测」继续', 'fix_dns'],
        'DNS_SPREADING' => ['解析已经加对了，但有的地方还是旧记录，要等旧记录过期（一般十几分钟，最长一两天）。系统会自动继续，不用再操作', 'wait_platform'],
        'WHITELIST_WAITING' => ['CDN 机房正在审核这个域名，通过后系统会自动继续，不用再操作', 'wait_platform'],
        'WHITELIST_REJECTED' => ['CDN 机房没有通过这个域名，请联系平台处理', 'contact'],
        'DNS_UNAVAILABLE' => ['域名查询服务暂时没有响应，系统会自动再查', 'retry'],
        'DOMAIN_TAKEN' => ['这个域名已被其他企业验证绑定', 'contact'],
        'DOMAIN_NOT_ALLOWED' => ['这是平台自己的域名，现在不允许绑定，请联系平台', 'contact'],
        'ICP_REJECTED' => ['平台没有通过备案号确认，请按说明处理后联系平台', 'contact'],
        'CERT_FAILED' => ['证书没有签发成功，请确认域名解析正确后再试', 'retry'],
        'CERT_TIMEOUT' => ['证书签发超时，请确认域名解析正确后再试', 'retry'],
        'CERT_LIMIT' => ['这个域名近期申请证书次数过多，请 7 天后再试', 'retry'],
        'CDN_DOMAIN_CONFLICT' => ['这个域名已在 CDN 上被占用（可能以前在别处接入过），请先在原处解绑再试', 'retry'],
        'CDN_KEY_INVALID' => ['平台的 CDN 配置需要处理，已自动等待', 'wait_platform'],
        'CDN_BILLING_INVALID' => ['平台的 CDN 配置需要处理，已自动等待', 'wait_platform'],
        'CDN_NO_CREDENTIALS' => ['平台的 CDN 配置需要处理，已自动等待', 'wait_platform'],
        'CDN_FORBIDDEN' => ['平台的 CDN 配置需要处理，已自动等待', 'wait_platform'],
        'CDN_REJECTED' => ['CDN 没有接受这个域名，请联系平台处理', 'contact'],
    ];

    public static function status(SiteDomain $d): string
    {
        $t = match ($d->status) {
            'pending_txt' => '等待你添加 TXT 验证记录',
            'verified' => match ($d->icp_review) {
                'pending' => '域名归属已验证，等待平台确认备案号',
                'rejected' => '备案号没有通过平台确认',
                default => '域名归属已验证，正在准备接入',
            },
            'cdn_creating' => '正在接入 CDN',
            'pending_cname' => '等待你添加 CNAME 解析',
            'cert_issuing' => '正在签发 HTTPS 证书',
            'active' => '已生效',
            'failed' => '没有成功，请看原因',
            'suspended' => match ($d->suspended_by) {
                'plan' => '套餐不含企业官网，已暂停',
                'company' => '企业已停用，已暂停',
                default => '已被平台停用',
            },
            'removing' => '正在解绑',
            default => '已解绑',
        };

        return $d->simulated() ? $t.'（模拟）' : $t;
    }

    /** @return array{0: string, 1: string} */
    public static function error(string $code): array
    {
        return self::ERROR[$code] ?? ['接入时遇到问题，系统会自动重试；长时间没有好请联系平台', 'wait_platform'];
    }
}
