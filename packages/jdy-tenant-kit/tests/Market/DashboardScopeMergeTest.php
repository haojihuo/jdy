<?php

namespace Jdy2\TenantKit\Tests\Market;

use Jdy2\TenantKit\Merge3\ThreeWayMerger;
use Jdy2\TenantKit\Portable\PortablePackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** 升级时看板的统计范围：系统自动补的不算客户改过；客户真改过的必须认出来；补出来的值不写进合并结果 */
final class DashboardScopeMergeTest extends TestCase
{
    /** @param list<int> $w 图表 */
    private static function pkg(string $v, array $w, ?string $scope): PortablePackage
    {
        $p = new PortablePackage(['package' => ['kind' => 'system', 'version' => $v]]);
        $p->put('sys', 'system', '系统', null, ['name' => '系统']);
        $p->put('col:d', 'column', '看板', 'sys', ['name' => '看板', 'node_type' => 'dashboard']);
        $p->put('page:d', 'page', '看板', 'col:d', ['kind' => 'dashboard', 'schema' => ['widgets' => $w, 'globalSettings' => ['theme' => 'light'] + ($scope === null ? [] : ['dataScope' => $scope])]]);

        return $p;
    }

    /**
     * 旧版 [图表, 范围]、新版、客户现状 → 合并后用谁的、有没有多出栏目、算不算客户改过。
     *
     * @return array<string, array{0: array, 1: array, 2: array, 3: string, 4: bool, 5: bool}>
     */
    public static function cases(): array
    {
        return [
            '客户没动过，厂商改了图表' => [[1, null], [2, null], [1, 'viewer'], '新', false, false],
            '客户没动过，厂商没改' => [[1, null], [1, null], [1, 'viewer'], '客', false, false],
            '客户只改了统计范围，厂商改了图表' => [[1, null], [2, null], [1, 'all'], '客', true, true],
            '客户只改了统计范围，厂商没改' => [[1, null], [1, null], [1, 'all'], '客', false, true],
            '客户改了图表，厂商没改' => [[1, null], [1, null], [3, 'viewer'], '客', false, true],
            '客户和厂商都改了图表' => [[1, null], [2, null], [3, 'viewer'], '客', true, true],
            '两边改成一样' => [[1, null], [2, null], [2, 'viewer'], '客', false, true],
            '规则上线前装的，没动过，厂商改了图表' => [[1, null], [2, null], [1, null], '新', false, false],
            '规则上线前装的，没动过，厂商明写按查看人' => [[1, null], [1, 'viewer'], [1, null], '新', false, false],
            '规则上线前装的，没动过，厂商明写按全部数据：不能悄悄放宽' => [[1, null], [1, 'all'], [1, null], '客', true, false],
            '旧版明写按查看人，没动过，厂商改成按全部数据：不能悄悄放宽' => [[1, 'viewer'], [2, 'all'], [1, 'viewer'], '客', true, false],
            '本来就按全部数据，厂商改了图表' => [[1, 'all'], [2, 'all'], [1, 'all'], '新', false, false],
            '规则上线前装的，客户改了图表，厂商改成一样的图表并明写按查看人' => [[1, null], [2, 'viewer'], [2, null], '客', true, true],
            '没动过，厂商只是明写按查看人' => [[1, null], [1, 'viewer'], [1, 'viewer'], '客', false, false],
            '现在按查看人，厂商明写按全部数据：不能悄悄放宽' => [[1, null], [2, 'all'], [1, 'viewer'], '客', true, false],
            '旧版明写按全部，客户改成按查看人，厂商改了图表' => [[1, 'all'], [2, 'all'], [1, 'viewer'], '客', true, true],
            '旧版明写按查看人，读回来却没有了' => [[1, 'viewer'], [2, 'viewer'], [1, null], '客', true, true],
        ];
    }

    #[DataProvider('cases')]
    public function test_cases(array $base, array $theirs, array $ours, string $wins, bool $extra, bool $modified): void
    {
        $b = self::pkg('1.0.0', [$base[0]], $base[1]);
        $t = self::pkg('1.0.1', [$theirs[0]], $theirs[1]);
        $o = self::pkg('1.0.0', [$ours[0]], $ours[1]);
        $r = (new ThreeWayMerger())->merge($b, $t, $o);
        $this->assertSame(($wins === '新' ? $t : $o)->get('page:d')['data'], $r['merged']->get('page:d')['data'], '合并结果必须是原样的一份，不能带补出来的值');
        $this->assertSame($extra, $r['merged']->has('page:d_v1_0_1'));
        $this->assertSame($extra, $r['merged']->has('col:d_v1_0_1'));
        if ($extra) {
            $this->assertSame($t->get('page:d')['data'], $r['merged']->get('page:d_v1_0_1')['data']);
            $this->assertSame('admins', $r['merged']->get('page:d_v1_0_1')['meta']['audience'], '另放的新栏目只给系统管理员看');
            $say = '「看板（1.0.1）」只给系统管理员看。'.($theirs[1] === 'all' ? '新看板能看到全部数据，' : '').'要给谁看请自己设';
            $this->assertSame(['page:d_v1_0_1' => $say], $r['notices']);
            $this->assertStringEndsWith('，'.$say, array_column($r['items'], 'msg', 'key')['page:d']);
        } else {
            $this->assertSame([], $r['notices']);
        }
        $this->assertSame($modified ? ['page:d'] : [], array_column((new ThreeWayMerger())->managed($b, $o), 'key'));
    }
}
