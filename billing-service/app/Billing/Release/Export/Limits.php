<?php

namespace App\Billing\Release\Export;

/**
 * 放进了包里、但和系统里不完全一样的（契约 67 §18.12）。写在「先看这里.txt」里「不包含」名单的下面。
 * 包里有哪一类才写哪一条；以后补上一样，就从这里去掉一样。
 */
final class Limits
{
    /** 各步的数里哪一个大于 0 就写这一条 */
    private const WHEN = [
        'sites' => '官网：留言、搜索和「加载更多」要联网才能用；引用别的网站的图片，也要联网才看得到。',
        'articles' => '公众号文章：放在微信或别的网站上的图片，要联网才看得到；对方删掉以后就看不到了，重要的请现在另存。',
        'hardsystems' => 'AI 写程序做的系统：上传给它的资料，平台只存了文字，没有原来的文件，原件请自己留好。程序里没有第三方组件，也没有密码、密钥这类设置，要技术人员重新安装、重新设置才能运行。',
        'plans' => '地图：「看图」里图形旁边写的是表单名和单据编号，不是区域名称；要看名称，拿编号到「表单数据」里查。',
    ];

    /** @param array<string, int> $n 各步的数 */
    public static function text(array $n): string
    {
        $on = array_filter(self::WHEN, static fn (string $k): bool => ($n[$k] ?? 0) > 0, ARRAY_FILTER_USE_KEY);

        return $on === [] ? '' : "★ 下面这些放进来了，但和系统里的不完全一样\r\n".implode('', array_map(static fn (string $s): string => '  '.$s."\r\n", $on))."\r\n";
    }
}
