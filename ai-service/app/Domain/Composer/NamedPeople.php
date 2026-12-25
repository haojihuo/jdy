<?php

namespace App\Domain\Composer;

/**
 * 没用 @、只写了名字的审批人 / 抄送人：「让张三审批」「抄送李四」。
 *
 * 认出来的名字要和通讯录一字不差才算（「让财务审批」「让主管批」查无此人，照旧交给 AI）。
 * 认到了也不替用户定是谁，只把候选列出来让他选。
 */
final class NamedPeople
{
    /** 一条消息最多查几个名字，别让一句话打出一串请求 */
    private const MAX_LOOKUPS = 4;

    private const ACT = '(?:来|去|负责)?(?:最后|最终|统一)?(?:审批|审核|复审|终审|批准|批一下|批|审|复核|签字|签批|把关)';

    /** @return list<string> */
    public static function guess(string $text): array
    {
        // 名字里不会有「让 / 由 / 给」这类字；「申请单让王伟审批」的「请」不是「请谁」
        $name = '((?:(?![让由给找请经])[\x{4e00}-\x{9fa5}]){2,4}?|[A-Za-z][A-Za-z .]{1,30}?)';
        $names = [];
        foreach ([
            '/(?:让|由|给|找|(?<!申)请|交给|转给|(?<![已曾])经)\s*'.$name.'\s*'.self::ACT.'/u',
            '/(?:审批人|审核人|复核人|抄送人)\s*(?:改成|改为|换成|设成|设为|定为|是|为|：|:)\s*'.$name.'(?=$|[\s，,。；;、！!和跟与及吧])/u',
            '/抄送(?:一份)?(?:给|到)?\s*'.$name.'(?=$|[\s，,。；;、！!和跟与及吧])/u',
        ] as $re) {
            preg_match_all($re, $text, $m);
            foreach ($m[1] as $n) {
                $n = trim($n);
                // 职务、部门、代词不是人名，不必去查
                if (preg_match('/主管|经理|领导|老板|部门|负责人|财务|人事|行政|总监|组长|班长|店长|厂长|上级|对方|大家|他们|自己|本人|发起人|提交人|申请人|管理员|专员|会计|出纳|我们/u', $n) !== 1) {
                    $names[$n] = true;
                }
            }
        }

        return array_slice(array_map('strval', array_keys($names)), 0, self::MAX_LOOKUPS);
    }

    /**
     * @return list<array{name: string, candidates: list<array<string, mixed>>}>
     */
    public static function ambiguous(PeopleDirectory $people, int $companyId, int $viewerId, string $text): array
    {
        $out = [];
        foreach (self::guess($text) as $name) {
            try {
                $hits = $people->named($companyId, $viewerId, $name);
            } catch (DirectoryUnavailable) {
                return []; // 通讯录问不到：不拦用户说话，AI 也不会编出一个人来（见 MentionApprover）
            }
            if ($hits !== []) {
                $out[] = ['name' => $name, 'candidates' => $hits];
            }
        }

        return $out;
    }
}
