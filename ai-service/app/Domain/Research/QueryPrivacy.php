<?php

namespace App\Domain\Research;

use App\Acl\CompanyProbe;
use App\Domain\Requirements\AttachmentTables;
use App\Domain\Requirements\TypeGuess;
use App\Models\AiGenSession;
use Throwable;

/**
 * 检索词出门前的脱敏（契约 30 · 第 3 节）：不带企业名、人名、手机号、邮箱、证件号。
 *
 * 提示词里已经要求模型别写，但那只是请求；检索词会发给外部搜索服务，所以程序必须再删一遍，删完剩不下什么就不搜。
 */
final class QueryPrivacy
{
    private const SURNAMES = '王李张刘陈杨黄赵吴周徐孙马朱胡郭何高林罗郑梁谢宋唐许韩冯邓曹彭曾肖田董袁潘于蒋蔡余杜叶程苏魏吕丁任沈姚卢姜崔钟谭陆汪范金石廖贾夏韦付方白邹孟熊秦邱江尹薛闫段雷侯龙史陶黎贺顾毛郝龚邵万钱严覃武戴莫孔向汤';

    /** @param  list<string>  $names  已知的企业名、人名 */
    public function __construct(private readonly array $names = []) {}

    public static function forSession(AiGenSession $session, string $requirement): self
    {
        $names = self::selfNames($requirement.' '.(string) $session->intent_text);

        try {
            $company = app(CompanyProbe::class)->companyName((int) $session->company_id, (int) $session->user_id);

            if ($company !== '') {
                $names[] = $company;
                // 「杭州某某科技有限公司」→ 用户口头只会说「某某科技」「某某」
                $short = (string) preg_replace('/(?:股份有限公司|有限责任公司|集团有限公司|有限公司|集团|公司)$/u', '', $company);
                $names[] = $short;
                $short = (string) preg_replace('/^(?:[\p{Han}]{2,3}(?:省|市|区|县)|北京|上海|天津|重庆|广州|深圳|杭州|苏州|南京|成都|武汉|西安|宁波|青岛|无锡|佛山|东莞)+/u', '', $short);
                $names[] = $short;
                $names[] = (string) preg_replace('/(?:信息|网络|电子|智能|生物|环保|新材料)?(?:科技|技术|实业|贸易|商贸|工业|制造|物流|建设|工程|服务|咨询|发展|控股|化工|机械|食品)+$/u', '', $short);
            }
        } catch (Throwable) {
            // 查不到企业名：下面按「有限公司」之类的字样照样会删
        }

        try {
            foreach (app(AttachmentTables::class)->forSession($session) as $t) {
                foreach ($t['sheets'] as $s) {
                    foreach ($s['columns'] as $c) {
                        if (in_array($c['type_guess'], [TypeGuess::PERSON, TypeGuess::MEMBER], true) || preg_match('/姓名|客户名称|供应商名称|公司名称|单位名称/u', $c['name']) === 1) {
                            $names = [...$names, ...array_map('strval', $c['distinct'])];
                        }
                    }
                }
            }
        } catch (Throwable) {
            // 附件读不出来不影响脱敏
        }

        return new self($names);
    }

    /** 脱敏后的检索词；剩下的太少就返回空串（不搜） */
    public function clean(string $query): string
    {
        $q = ResearchService::cleanQuery($query);

        $names = array_unique(array_filter(array_map('trim', $this->names), static fn (string $n): bool => mb_strlen($n) >= 2));
        usort($names, static fn (string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

        if ($names !== []) {
            $q = str_ireplace($names, ' ', $q);
        }

        $q = (string) preg_replace([
            '/[\w.+\-]+@[\w\-]+(?:\.[\w\-]+)+/u',
            '/\d{17}[\dXx]/u',
            '/(?:\+?86[\s\-]?)?1[3-9]\d(?:[\s\-]?\d{4}){2}/u',
            '/\d[\d\s\-]{6,}\d/u',
            '/[\p{Han}A-Za-z0-9()（）]{2,24}?(?:股份有限公司|有限责任公司|集团有限公司|有限公司|集团公司)/u',
            '/(?<!\p{Han})['.self::SURNAMES.']\p{Han}{0,2}(?:先生|女士|小姐|总经理|经理|主任|师傅|老师|总)(?!\p{Han})/u',
            '/(?:我们|我司|我公司|本公司|贵公司)(?:公司|单位|厂)?(?:是|叫|在)?(?=\s|$)/u',
            '/(?:联系人|负责人|姓名|经办人|法人|客户)\s*[:：]\s*\p{Han}{2,4}/u',
        ], ' ', $q);
        $q = \App\Support\Text::trim((string) preg_replace('/\s+/u', ' ', $q), " \t-—,，:");

        return mb_strlen((string) preg_replace('/[^\p{Han}A-Za-z]+/u', '', $q)) >= 4 ? mb_substr($q, 0, 120) : '';
    }

    /**
     * 用户自报家门：「我们是宏达化工，想做……」
     *
     * @return list<string>
     */
    private static function selfNames(string $text): array
    {
        $names = [];

        if (preg_match_all('/(?:我们(?:公司)?(?:是|叫)|我公司(?:是|叫)|我司(?:是|叫)?|公司(?:名称?|名字)?(?:是|叫做?|[:：])|企业名称?(?:是|叫做?|[:：])|我是|我叫)\s*[「『"“]?([\p{Han}A-Za-z0-9]{2,16}?)[」』"”]?(?=的|,|，|。|;|；|\s|$|公司|集团|想|要|需要)/u', $text, $m)) {
            foreach ($m[1] as $name) {
                // 「我们是一家化工厂」「我们是做外贸的」说的是行业，不是名字
                if (preg_match('/^(?:一|做|个|搞|生产|负责|专门|从事|主要|在|用|不|没|有)/u', $name) !== 1) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }
}
