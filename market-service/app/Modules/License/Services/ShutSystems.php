<?php

namespace App\Modules\License\Services;

use App\Support\Clock;
use App\Support\MarketException;

/**
 * 系统关闭与删除（契约 product/60 §4）：装出来的系统被企业关了、删了怎么办。名单由网关带在请求头 X-Jdy2-Shut-Systems 里（4=closed,6=gone）。
 * 安装记录的状态不改：系统还可能由平台找回，改成「已卸载」会让找回来的系统脱离授权。只是已删除的不再占「一份授权装几个」的名额。
 */
final class ShutSystems
{
    /** @return array<int, string> 系统号 => closed | gone */
    public static function fromRequest(): array
    {
        $out = [];
        foreach (explode(',', (string) request()->headers->get('X-Jdy2-Shut-Systems', '')) as $pair) {
            if (preg_match('/^(\d{1,18})=(closed|gone)$/', $pair, $m) === 1) {
                $out[(int) $m[1]] = $m[2];
            }
        }

        return $out;
    }

    /**
     * 还占名额的安装实例有几个；其中有关着的，直接说「先恢复」，不让人误以为没装过。
     *
     * @param  iterable<object>  $installations
     */
    public static function countLive(iterable $installations): int
    {
        $shut = self::fromRequest();
        $n = 0;
        foreach ($installations as $i) {
            $state = self::stateOf($i, $shut);
            if ($state === 'closed') {
                throw MarketException::stateConflict('SYSTEM_CLOSED', [], '这个应用已经安装过，但系统已关闭。请到系统设置里筛选「已关闭」，点「恢复」后使用');
            }
            $n += $state === 'gone' ? 0 : 1;
        }

        return $n;
    }

    /** 装进已有系统：那个系统得在用 */
    public static function assertTarget(int $systemId): void
    {
        self::refuse(self::fromRequest()[$systemId] ?? null, '要装进的系统');
    }

    /** 升级、回退、修复、改绑定：系统得在用。卸载不拦 */
    public static function assertOperable(object $installation, string $op): void
    {
        if ($op !== 'uninstall') {
            self::refuse(self::stateOf($installation, self::fromRequest()), '这个应用的系统');
        }
    }

    private static function refuse(?string $state, string $what): void
    {
        if ($state !== null) {
            throw MarketException::stateConflict($state === 'gone' ? 'SYSTEM_DELETED' : 'SYSTEM_CLOSED', [], $what.($state === 'gone' ? '已删除' : '已关闭，请先恢复'));
        }
    }

    /** 装了几个系统的，全删了才算删，有一个关着就算关着 @param array<int, string> $shut */
    private static function stateOf(object $installation, array $shut): ?string
    {
        $states = array_map(static fn ($id): ?string => $shut[(int) $id] ?? null, Clock::decode($installation->system_ids));

        return in_array('closed', $states, true) ? 'closed' : ($states !== [] && array_unique($states) === ['gone'] ? 'gone' : null);
    }
}
