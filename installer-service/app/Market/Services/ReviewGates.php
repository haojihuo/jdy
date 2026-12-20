<?php

namespace App\Market\Services;

use App\Tenant\TenantConnections;
use Illuminate\Support\Facades\DB;
use Jdy2\TenantKit\Inventory\Fingerprint;
use Jdy2\TenantKit\Inventory\InventoryBuilder;
use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\Report;
use Jdy2\TenantKit\Security\ContentScanner;
use Jdy2\TenantKit\Security\LeakScanner;
use Jdy2\TenantKit\Security\MarketLinter;
use Jdy2\TenantKit\Security\PiiScanner;

/**
 * 机审闸门 G1–G4（M3 §8.3）+ 版本 lint + G8 指纹（只算，不比对：比对在 market / MB）。package_export 与 package_verify 共用。
 * 结果 {passed, gates: {G1|G2|G3|G4: {status: pass|warn|fail, items}}, version_lint, fingerprint}。
 * G3（个人信息）只出 warn 进人审；G4 的 warning 也只进人审；G1 / G2 / G4 有 error 即不通过。
 */
class ReviewGates
{
    /**
     * K1：打印模板的版面尺寸（列宽 / 行高数组里的数字）不是引用，> 100 时会和源企业的栏目 / 定义 id 撞号被 G2 误报
     * （线上系统 5「安全生产隐患排查台账」子表列宽 210、206）。只放行 prints/ 下 colWidths / rowHeights 数组的元素。
     */
    public const PRINT_GEOMETRY_ALLOW = '#^prints/[^\#]+\#\$\.data\.body(?:\.[^\#]+)?\.(?:colWidths|rowHeights)\.\d+$#';

    public function __construct(private readonly TenantConnections $tenants) {}

    /**
     * @param  array{numbers?: array, strings?: array, partner_floor?: bool, allow?: list<string>}  $extraNeedles  沙箱作品：客户企业名、客户企业 id、伙伴号段…
     */
    public function run(PortablePackage $pkg, ?LogicalPackage $logical, ?Report $report, int $sourceCompanyId, array $sourceSystemIds, array $extraNeedles = [], ?PortablePackage $previous = null): array
    {
        $g1 = (new MarketLinter())->lint($pkg, $logical, $report);
        $needles = ['numbers' => [], 'strings' => []];
        if ($sourceCompanyId > 0) {
            try {
                $needles = LeakScanner::needlesFromTenant($this->tenants->db($sourceCompanyId), $sourceSystemIds, $sourceCompanyId);
            } catch (\Throwable) {
                // 源企业库连不上：只用调用方给的扫描词（报告里注明）
                $g1[] = ['level' => 'warning', 'code' => 'LEAK_SOURCE_UNAVAILABLE', 'msg' => '源企业库读不到，泄漏扫描只用了附加扫描词', 'ref' => null];
            }
        }
        $needles['numbers'] = (array) ($needles['numbers'] ?? []) + (array) ($extraNeedles['numbers'] ?? []);
        $needles['strings'] = (array) ($needles['strings'] ?? []) + (array) ($extraNeedles['strings'] ?? []);
        $needles['partner_floor'] = (bool) ($extraNeedles['partner_floor'] ?? false);
        $needles['allow'] = array_values(array_merge(['#^manifest\.json\#\$\.package\.publisher#', self::PRINT_GEOMETRY_ALLOW], (array) ($extraNeedles['allow'] ?? [])));
        $g2 = (new LeakScanner())->scan($pkg, $needles);
        $g3 = (new PiiScanner())->scan($pkg);
        $g4 = (new ContentScanner((array) config('installer_market.platform_domains'), (array) config('installer_market.limits')))->scan($pkg);
        $ver = $previous !== null ? (new MarketLinter())->versionLint($previous, $pkg) : [];
        $status = static fn (array $items): string => self::has($items, 'error') ? 'fail' : (self::has($items, 'warning') || self::has($items, 'warn') ? 'warn' : 'pass');
        $gates = [
            'G1' => ['status' => $status(array_merge($g1, $ver)), 'items' => array_slice(array_merge($g1, $ver), 0, 500)],
            'G2' => ['status' => $status($g2), 'items' => array_slice($g2, 0, 500)],
            'G3' => ['status' => $g3 === [] ? 'pass' : 'warn', 'items' => array_slice($g3, 0, 500)],
            'G4' => ['status' => $status($g4), 'items' => array_slice($g4, 0, 500)],
        ];
        $inventory = $pkg->inventory !== [] ? $pkg->inventory : (new InventoryBuilder())->build($pkg);

        return ['passed' => $gates['G1']['status'] !== 'fail' && $gates['G2']['status'] !== 'fail' && $gates['G4']['status'] !== 'fail',
            'gates' => $gates, 'version_lint' => $ver, 'fingerprint' => Fingerprint::of($inventory), 'content_hash' => $pkg->contentHash()];
    }

    /** 上一版的包（同 product_code 最近一次成功的构建 / 签名包），没有返回 null */
    public function previousBuild(string $productCode, ?int $exceptTaskId = null): ?object
    {
        if ($productCode === '') {
            return null;
        }
        $q = DB::table('pkg_builds')->where('product_code', $productCode)->where('status', 'OK')->orderByDesc('id');
        if ($exceptTaskId !== null) {
            $q->where('task_id', '<>', $exceptTaskId);
        }

        return $q->first();
    }

    private static function has(array $items, string $level): bool
    {
        foreach ($items as $i) {
            if (($i['level'] ?? '') === $level) {
                return true;
            }
        }

        return false;
    }
}
