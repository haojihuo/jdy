<?php

namespace Tests\Unit;

use App\Domain\Dashboards\DashboardDataScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 统计范围规则的对照用例，和公用包（应用市场试装、升级比较）共用同一个文件：packages/jdy-tenant-kit/tests/Contract/dashboard-data-scope.json。
 * 改了 onSave 这里会红：别只改用例文件，公用包的 Portable/DashboardDefaults 也要一起改，否则试装会误判不通过、升级会误多出一个看板栏目。
 */
class Jdy2DashboardDataScopeContractTest extends TestCase
{
    /** @return array<string, array{0: array<string, mixed>}> */
    public static function cases(): array
    {
        $rel = 'tests/Contract/dashboard-data-scope.json';
        $try = [(string) getenv('JDY2_TENANT_KIT')];
        for ($d = __DIR__; $d !== dirname($d); $d = dirname($d)) {
            $try[] = $d.'/packages/jdy-tenant-kit';
        }
        foreach ($try as $t) {
            if ($t !== '' && is_file($t.'/'.$rel)) {
                $out = [];
                foreach (json_decode((string) file_get_contents($t.'/'.$rel), true, 64, JSON_THROW_ON_ERROR)['cases'] as $c) {
                    $out[$c['name']] = [$c];
                }

                return $out;
            }
        }
        throw new \RuntimeException('找不到对照用例 '.$rel.'，请把环境变量 JDY2_TENANT_KIT 设成 jdy-tenant-kit 所在目录');
    }

    #[DataProvider('cases')]
    public function test_on_save_matches_the_shared_cases(array $c): void
    {
        if (! empty($c['rejected'])) {
            $this->expectException(\InvalidArgumentException::class);
        }
        $got = DashboardDataScope::onSave($c['schema'], $c['previous'] ?? null);
        $this->assertSame(self::sorted($c['expect']), self::sorted($got));
    }

    private static function sorted(array $a): array
    {
        if (! array_is_list($a)) {
            ksort($a);
        }

        return array_map(static fn ($v) => is_array($v) ? self::sorted($v) : $v, $a);
    }
}
