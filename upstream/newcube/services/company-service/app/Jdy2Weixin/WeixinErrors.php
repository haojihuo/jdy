<?php

namespace App\Jdy2Weixin;

/**
 * jdy2 overlay 新增文件（契约 product/31 第 2、6 节）：微信的错误码 → 人话（哪里不对 / 去哪改、改完点哪个按钮）。
 *
 * 连不上微信也回 422 而不是 5xx：正式站前面的 CDN 会把 5xx 的正文换成它自己的错误页，用户就看不到说明了。
 */
final class WeixinErrors
{
    /** 正在做哪件事：同一个错误码（比如没有权限）在不同步骤要说不同的话，改完点的按钮也不同 */
    public const CREDENTIALS = 'credentials';

    public const MENU = 'menu';

    public const RESTORE = 'restore';

    public const TEST = 'test';

    private const BUTTON = [
        self::CREDENTIALS => '点「重新检查」',
        self::MENU => '点「发布菜单」',
        self::RESTORE => '点「恢复旧菜单」',
        self::TEST => '回到电脑点「换一张二维码」，用微信再扫一次',
    ];

    private const BASIC = '微信公众平台，在左侧找到「设置与开发」，进入「基本配置」或「开发接口管理」（找不到时可在微信后台搜索）';

    public static function make(int $code, string $raw, string $during): BindException
    {
        $again = self::BUTTON[$during];

        return match (true) {
            $code === 40164 || $code === 61004 => self::ip($raw, $again),
            $code === 40013 || $code === 41002 => self::e('APPID_INVALID', '开发者ID(AppID)不对，微信不认识它。',
                '打开'.self::BASIC.'，重新复制「开发者ID(AppID)」，粘贴到第 2 步，再点「重新检查」。'),
            in_array($code, [40125, 40001, 41004, 40014, 42001], true) => self::e('APPSECRET_INVALID', '开发者密码(AppSecret)不对，或者已经在微信后台重置过。',
                '打开'.self::BASIC.'，点「重置」拿到新的「开发者密码(AppSecret)」，粘贴到第 2 步，再点「重新检查」。'),
            $code === 40243 => self::e('APPSECRET_FROZEN', '这个开发者密码(AppSecret)在微信后台被冻结了。',
                '打开'.self::BASIC.'，把「开发者密码(AppSecret)」解冻，再'.$again.'。'),
            in_array($code, [89501, 89503, 89506, 89507], true) => self::e('ADMIN_CONFIRM_REQUIRED', '微信要求公众号管理员先确认这次操作。',
                '请公众号管理员打开微信，在「公众平台安全助手」的消息里点确认，再'.$again.'。'),
            in_array($code, [50002, 50004, 50007, 48004, 10004], true) => self::e('ACCOUNT_RESTRICTED', '这个公众号被微信限制使用了。',
                '打开微信公众平台，看右上角的「通知中心」，按微信的说明处理好之后，再'.$again.'。'),
            in_array($code, [45009, 45011, 10009], true) => self::e('QUOTA_EXCEEDED', '这个公众号今天向微信请求的次数用完了，或者点得太快。',
                '先等几分钟，再'.$again.'。还是不行就明天再来，已经完成的步骤都会保留。', ['retryable' => true]),
            $code === -1 => self::e('WEIXIN_BUSY', '微信那边现在有点忙。', '等一分钟，再'.$again.'。已经完成的步骤都会保留。', ['retryable' => true]),
            $code === 10003 => self::domain($again),
            $code === 10005 || ($code === 48001 && $during === self::TEST) => self::e('NO_OAUTH_PERMISSION', '这个公众号没有「网页授权」权限，用不了微信自动登录。',
                '只有已认证的服务号才有这个权限。去微信公众平台完成认证后再来；或者不用自动登录，把「手机端入口」的二维码发给员工，用手机号和密码登录。'),
            $code === 48001 => self::e('NO_MENU_PERMISSION', '这个公众号没有「自定义菜单」权限，系统没法替你设置菜单。',
                '去微信公众平台完成公众号认证后，再'.$again.'；也可以选「不动菜单，我自己加链接」继续下一步。'),
            in_array($code, [40029, 40163, 42003, 41008], true) => self::e('CODE_EXPIRED', '这次扫码已经用过或者过期了。',
                '回到电脑点「换一张二维码」，用微信再扫一次。'),
            in_array($code, [40007, 40054, 40055, 40165, 40166, 40167, 85005, 45064, 40033, 40016, 40017, 40018, 40019, 40023, 40024, 40025, 40026, 40027], true) => self::e('MENU_REJECTED', '微信不接受这份菜单里的内容。',
                $during === self::RESTORE
                    ? '旧菜单里有微信不让系统自动恢复的内容。请打开微信公众平台，在「自定义菜单」里手动设置。'
                    : '打开微信公众平台，确认「自定义菜单」没有被停用，再'.$again.'。'),
            default => self::e('WEIXIN_ERROR', '微信没有通过这次操作（编号 '.$code.'）。',
                '等一分钟，再'.$again.'。还是不行就联系客服，把这个编号告诉客服。', ['retryable' => true]),
        };
    }

    /** 连不上微信、微信返回的不是正常内容 */
    public static function unreachable(string $during): BindException
    {
        return self::e('WEIXIN_UNREACHABLE', '现在连不上微信。', '不是你填错了。等一分钟，再'.self::BUTTON[$during].'。已经完成的步骤都会保留。', ['retryable' => true]);
    }

    /**
     * IP 不在白名单。微信的原文形如「invalid ip 1.2.3.4 ipv6 ::ffff:1.2.3.4, not in whitelist rid: …」，
     * 以微信看到的为准（机房换了出口时，配置里的 IP 会是旧的），取出来给用户复制。
     */
    public static function ipFrom(string $raw): ?string
    {
        if (preg_match('/\b(\d{1,3}(?:\.\d{1,3}){3})\b/', $raw, $m) === 1 && filter_var($m[1], FILTER_VALIDATE_IP) !== false) {
            return $m[1];
        }
        if (preg_match('/ipv?6?\s+([0-9a-f:]{3,39})/i', $raw, $m) === 1 && filter_var($m[1], FILTER_VALIDATE_IP) !== false) {
            return $m[1];
        }

        return null;
    }

    private static function ip(string $raw, string $again): BindException
    {
        $ip = self::ipFrom($raw) ?? (config('jdy2_weixin.egress_ips', [])[0] ?? null);

        return self::e('IP_NOT_ALLOWED', '我们服务器的地址'.($ip !== null ? ' '.$ip : '').' 还不在公众号的「IP 白名单」里。',
            '复制这个地址，打开'.self::BASIC.'，找到「IP 白名单」，粘贴进去并保存。等一分钟，再'.$again.'。', ['ip' => $ip, 'retryable' => true]);
    }

    private static function domain(string $again): BindException
    {
        $host = (string) parse_url((string) config('weixin.domain_verify_base_url', ''), PHP_URL_HOST);

        return self::e('DOMAIN_NOT_SET', '公众号后台的「网页授权域名」还没有填，或者填得不对。',
            '打开微信公众平台，在左侧找到「设置与开发」，进入「公众号设置」的「功能设置」，把「网页授权域名」填成 '.$host.' 并点「保存」，再'.$again.'。');
    }

    /** @param array<string, mixed> $extra */
    private static function e(string $code, string $message, string $action, array $extra = []): BindException
    {
        return new BindException($code, $message, $action, 422, $extra);
    }
}
