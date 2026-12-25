<?php

namespace App\Domain\Generation\Approver;

use App\Domain\Composer\Mentions;
use App\Domain\Composer\NamedPeople;
use App\Models\AiGenMention;
use App\Models\AiGenSession;

/**
 * 有步骤没审批人时，用户直接打字回答「让谁批」：认得出三种补法就由程序照做，不调模型。
 *
 * 只在真有这种步骤时才看；话里还带着别的意思（加条件、加一步、抄送、问句）就不管，照旧交给 AI。
 */
final class ApproverReply
{
    public const PERSON = 'person';

    public const ADMIN = 'admin';

    public const REMOVE = 'remove';

    private const OTHER = '/[?？]|吗$|为什么|为何|怎么|超过|大于|小于|高于|低于|以上|以下|以内|如果|金额|加一[步级道个]|再加|新增|增加|添加|抄送|字段|一栏|一列|打印|报表|不[要用让能].{0,4}管理员/u';

    private const NAME = '([\x{4e00}-\x{9fa5}]{2,4}?|[A-Za-z][A-Za-z .]{1,30})';

    /**
     * @param  list<array<string, mixed>>  $gaps
     * @param  list<string>  $others  别的单子、别的步骤的名字：说的是它们就不归这里管
     * @param  bool  $onCard  上一条就是「还没有审批人」的提示：这时只打一个名字也算
     * @return array{way: string, gaps: list<array<string, mixed>>, names: list<string>, people: list<AiGenMention>, unsure: bool}|null
     */
    public static function parse(AiGenSession $session, string $text, array $gaps, array $others, bool $onCard): ?array
    {
        $said = trim($text);
        if ($gaps === [] || $said === '' || mb_strlen($said) > 60 || preg_match(self::OTHER, $said) === 1) {
            return null;
        }
        $hit = self::targets($said, $gaps, $others);
        if ($hit === null) {
            return null;
        }
        [$at, $sure] = $hit;
        $out = static fn (string $way, array $names = [], array $people = []): array => ['way' => $way, 'gaps' => $at, 'names' => $names, 'people' => $people, 'unsure' => ! $sure];
        // 单子和步骤的名字里可能就有「审批」「删除」这样的字，先拿掉再认意思
        $plain = str_replace([...array_column($gaps, 'form_name'), ...array_map(static fn (array $g): string => mb_strlen($g['node_name']) > 2 ? $g['node_name'] : "\0", $gaps)], '〇', $said);

        if (preg_match('/去掉|删掉|删了|删除|取消|移除|去除|不要|不需要|跳过/u', $plain) === 1) {
            $what = preg_match('/[这那该]|步|环节|节点|〇/u', $plain) === 1 || preg_match('/^(?:就|那就|直接)?(?:去掉|删掉|删了|删除|不要了?|跳过)[吧它了]*[。!！]?$/u', $plain) === 1;

            return $what && ! str_contains($plain, '@') ? $out(self::REMOVE) : null;
        }
        if (str_contains($said, '@')) {
            $people = Mentions::in($said, Mentions::of((int) $session->id));

            return $people !== [] && preg_match('/审|批|签|把关|负责|改|换|设|选|由|让|给|@\S+$/u', $said) === 1
                ? $out(self::PERSON, [], array_values(collect($people)->unique('user_id')->all())) : null;
        }
        if (str_contains($plain, '管理员')) {
            return preg_match('/审|批|负责|改|换|设|选|用|由|让|给|^(?:企业|公司|超级|系统)?管理员[吧来。!！]*$/u', $plain) === 1 ? $out(self::ADMIN) : null;
        }
        $names = NamedPeople::guess($plain);
        if ($names === [] && preg_match('/^(?:〇|都|全部|这一?步|的|[，,：:\s])*(?:就|那|那就)?(?:选|用|找|指定|设成|换成|改成|改为|设为|让|由|给)\s*'.self::NAME.'(?:·\S{1,30})?(?:来)?(?:审批|审核|审|批)?[吧。!！]*$/u', $plain, $m) === 1) {
            $names = NamedPeople::guess('由'.$m[1].'审批');
        }
        if ($names === [] && $onCard && preg_match('/^'.self::NAME.'(?:·\S{1,30})?[吧。!！]*$/u', $plain, $m) === 1) {
            // 光一个词：「谢谢」「加急」也长这样，查过通讯录真有这个人才算（ApproverFix::known）
            $names = NamedPeople::guess('由'.$m[1].'审批');

            return $names === [] ? null : ['bare' => true] + $out(self::PERSON, $names);
        }

        return $names === [] ? null : $out(self::PERSON, $names);
    }

    /** @return array{0: list<array<string, mixed>>, 1: bool}|null 说的是哪几步；第二个 = 说清楚了没有 */
    private static function targets(string $said, array $gaps, array $others): ?array
    {
        $named = array_values(array_filter($gaps, static fn (array $g): bool => str_contains($said, $g['form_name'])));
        $rest = str_replace(array_column($gaps, 'form_name'), '', $said);
        $steps = array_column($gaps, 'node_name');
        $bare = str_replace($steps, '', $rest);
        foreach ($others as $o) {
            $part = array_filter($steps, static fn (string $s): bool => str_contains($s, $o)) !== [];
            if (mb_strlen($o) > 2 && str_contains($part ? $bare : $rest, $o)) {
                return null;
            }
        }
        $pool = $named ?: $gaps;
        $steps = array_values(array_filter($pool, static fn (array $g): bool => mb_strlen($g['node_name']) > 2 && str_contains($rest, $g['node_name'])));
        $pool = $steps ?: $pool;
        $all = preg_match('/都|全部|所有|每/u', $rest) === 1;

        return [$pool, count($pool) === 1 || $all];
    }
}
