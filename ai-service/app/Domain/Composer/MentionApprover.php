<?php

namespace App\Domain\Composer;

use App\Domain\Generation\Modify\PatchRejectedException;
use App\Models\AiGenMention;

/**
 * 审批人 / 抄送人是「指定的人」时，人从哪来。
 *
 * 只认两种来源：用户在这个会话里艾特过的（按编号 M1、M2 取），和这一步原来就有的人。
 * 模型写的人名、数字编号一律不认：编出来的人会让单子转到没有人的地方。
 */
final class MentionApprover
{
    /**
     * @param  array<string, mixed>  $approver  修改指令里的 approver / cc
     * @param  array<string, mixed>  $current  这一步现在的配置
     * @return list<array<string, mixed>>
     */
    public static function members(array $approver, array $current): array
    {
        $tokens = self::tokens($approver);
        if ($tokens === []) {
            $keep = ($current['mode'] ?? '') === 'member' && is_array($current['members'] ?? null) ? array_values($current['members']) : [];
            if ($keep !== [] && ! self::namesAnyone($approver)) {
                return $keep; // 只是改会签 / 或签，人不变
            }

            throw self::reject('没有说清是哪位同事。');
        }
        $known = Mentions::of(Mentions::currentSession())->keyBy('token');
        $out = [];
        foreach ($tokens as $token) {
            /** @var AiGenMention|null $m */
            $m = $known->get($token);
            if ($m === null) {
                throw self::reject('没有编号是 '.PeopleDirectory::clean($token, 12).' 的同事。');
            }
            $out[$m->user_id] = $m->memberRef();
        }

        return array_values($out);
    }

    /** 「指定的人」给人看的说法 */
    public static function describe(array $approver): string
    {
        $names = [];
        foreach (is_array($approver['members'] ?? null) ? $approver['members'] : [] as $m) {
            $names[] = is_array($m) ? PeopleDirectory::clean((string) ($m['name'] ?? '')) : '';
        }
        $names = array_values(array_filter($names));
        if ($names === []) {
            return '指定的人';
        }

        return implode('、', array_slice($names, 0, 5)).(count($names) > 5 ? ' 等 '.count($names).' 人' : '');
    }

    /** @return list<string> */
    private static function tokens(array $approver): array
    {
        $raw = [];
        foreach (['mention', 'mentions'] as $k) {
            foreach ((array) ($approver[$k] ?? []) as $v) {
                $raw[] = is_scalar($v) ? strtoupper(trim((string) $v, " @\t\n")) : '';
            }
        }

        return array_values(array_unique(array_filter($raw)));
    }

    private static function namesAnyone(array $approver): bool
    {
        return ($approver['members'] ?? []) !== [] || trim((string) ($approver['name'] ?? '')) !== '';
    }

    private static function reject(string $why): PatchRejectedException
    {
        return PatchRejectedException::of(
            '指定审批人 / 抄送人时'.$why,
            '只能写用户艾特过的人：{"mode":"member","mention":"M1"}，编号来自【艾特的人】。没有就在回复里请用户在输入框打 @ 选人，不要自己编。',
        );
    }
}
