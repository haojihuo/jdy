<?php

namespace App\Page\Access;

/**
 * 「按全部数据」的页面，没有全部数据权限的人带着筛选来要总条数时的防反推规则（XJ，RT4-3 复测后重做）。
 *
 * 不带筛选时给全部数据的条数，就是设计人发布的数。带了筛选就只给查看人自己能看到的条数（页面上会说明），不再给全部数据的条数。
 *
 * 为什么不像看板那样「够 5 条就给」：页面参数是查看人随手填的文字，没有固定的选项，页面服务也数不了「每个取值各几条」。
 * 只凭几个总数，怎么设门槛都挡不住加加减减：比如部门 A 10 条、B 5 条、C 1 条，
 * 分别查 A、B 都够 5 条、拿掉后剩下的也够 5 条，可是「不筛的总数 − A − B」就是 C 那 1 条。
 * 要做到看板那样，得先有按格子数条数的接口，见交接单 XJ-看板.md。
 */
final class TotalGuard
{
    public const MIN = 5;

    /**
     * @param  list<array{op: string, fields: list<array<string, string>>, value: string}>  $filters
     * @param  callable(list<array<string, mixed>>): int  $count  按这些筛选数全部数据有几条
     * @return int|null  可以给的条数；null = 不能给
     */
    public static function total(array $filters, callable $count): ?int
    {
        return $filters === [] ? $count([]) : null;
    }
}
