<?php

namespace App\Pm\Research;

/**
 * 来源分级（方案 §3.1b 去伪条）：official（标准 / 法规官方全文）> gov（政府 / 监管）> vendor（厂商官网 / 帮助中心）> media > forum > unknown。
 * 低级来源只能当提问线索，不能直接写进计划书；ReportWriter 据此过滤。
 */
final class SourceGrader
{
    public const ORDER = ['official' => 5, 'gov' => 4, 'vendor' => 3, 'media' => 2, 'forum' => 1, 'unknown' => 0];

    /** @var array<string, list<string>> */
    private const RULES = [
        'official' => ['openstd.samr.gov.cn', 'std.samr.gov.cn', 'www.sac.gov.cn', 'sac.gov.cn', 'c.gb688.cn', 'gb688.cn', 'www.iso.org', 'iso.org', 'www.ttbz.org.cn', 'www.csres.com', 'csres.com', 'hbba.sacinfo.org.cn', 'dbba.sacinfo.org.cn', 'www.nssi.org.cn', 'npc.gov.cn', 'flk.npc.gov.cn', 'www.gov.cn'],
        'gov' => ['.gov.cn', 'mem.gov.cn', 'mohurd.gov.cn', 'miit.gov.cn', 'nhc.gov.cn', 'chinasafety.gov.cn', '.edu.cn', '.org.cn'],
        'vendor' => ['yonyou.com', 'kingdee.com', 'digiwin.com', 'sap.com', 'oracle.com', 'jiandaoyun.com', 'aliwork.com', 'dingtalk.com', 'yida.alibaba-inc.com', 'mingdao.com', 'help.', 'docs.', 'support.', 'service.', 'developer.', 'inspur.com', 'weaver.com.cn', 'seeyon.com', 'qq.com/doc', 'feishu.cn', 'tencent.com', 'huawei.com', 'baidu.com/ai', 'aliyun.com'],
        'media' => ['zhihu.com', 'csdn.net', 'cnblogs.com', 'jianshu.com', 'sohu.com', 'sina.com.cn', '163.com', 'baijiahao.baidu.com', 'toutiao.com', 'infoq.cn', '36kr.com', 'ifeng.com', 'thepaper.cn', 'xinhuanet.com', 'people.com.cn', 'baike.baidu.com', 'wikipedia.org', 'mbalib.com', 'doc88.com', 'docin.com', 'book118.com', 'renrendoc.com', 'wenku.baidu.com'],
        'forum' => ['tieba.baidu.com', 'douban.com', 'weibo.com', 'bilibili.com', 'v2ex.com', 'reddit.com', 'bbs.', 'forum.', 'club.', 'ask.', 'wenda.'],
    ];

    public static function grade(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $full = strtolower($url);
        if ($host === '') {
            return 'unknown';
        }
        foreach (self::RULES as $grade => $patterns) {
            foreach ($patterns as $p) {
                if (str_starts_with($p, '.')) {
                    if (str_ends_with($host, $p)) {
                        return $grade;
                    }
                } elseif (str_ends_with($p, '.')) {
                    if (str_starts_with($host, $p)) {
                        return $grade;
                    }
                } elseif ($host === $p || str_ends_with($host, '.'.$p) || ($grade === 'vendor' && str_contains($full, $p) && str_contains($p, '/'))) {
                    return $grade;
                }
            }
        }
        // 厂商官网的经验规则：路径里带 product / solution / feature / help 的，多半是厂商页
        if (preg_match('#/(product|products|solution|solutions|features?|help|docs?|manual|guide)s?(/|$)#i', $full)) {
            return 'vendor';
        }

        return 'unknown';
    }

    public static function rank(string $grade): int
    {
        return self::ORDER[$grade] ?? 0;
    }

    /** 能直接进计划书的最低等级 */
    public static function citable(string $grade): bool
    {
        return self::rank($grade) >= self::ORDER['vendor'];
    }
}
