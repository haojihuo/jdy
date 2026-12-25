<?php

namespace App\Release;

use InvalidArgumentException;
use Jdy2\Release\CompanyHold;
use Jdy2\Release\FrozenTime;

/**
 * 企业到期停用（契约 product/67 §8）：审批的查看、发起、办理、催办都停，限时扫描跳过；恢复以后限时扣掉停用的时长。
 * 口令和地址在 release_holds 配置里（ReleaseHoldsServiceProvider 加载共用包）；没配就当没有这回事。
 */
final class CompanyFrozen
{
    public static function why(int $companyId): ?string
    {
        $hold = self::ask($companyId)['data_hold'];

        return $hold === null ? null : CompanyHold::message($hold);
    }

    /** 控制器本来就把 InvalidArgumentException 回成 422 加原话 */
    public static function check(int $companyId): void
    {
        if (($why = self::why($companyId)) !== null) {
            throw new InvalidArgumentException($why);
        }
    }

    /** @return list<array{0: int, 1: ?int}> 停用过的几段时间 */
    public static function periods(int $companyId): array
    {
        return self::ask($companyId)['frozen'];
    }

    /** @param list<array{0: int, 1: ?int}> $periods */
    public static function seconds(array $periods, int $from, int $to): int
    {
        return $periods === [] ? 0 : FrozenTime::seconds($periods, $from, $to);
    }

    /** @return array{data_hold: ?string, frozen: list<array{0: int, 1: ?int}>} */
    private static function ask(int $companyId): array
    {
        return class_exists(FrozenTime::class) ? FrozenTime::ask($companyId) : ['data_hold' => null, 'frozen' => []];
    }
}
