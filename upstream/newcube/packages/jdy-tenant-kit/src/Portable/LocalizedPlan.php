<?php

namespace Jdy2\TenantKit\Portable;

use Jdy2\TenantKit\Package\LogicalPackage;
use Jdy2\TenantKit\Support\Ids;

/**
 * Localizer 的产物：交给 MergeApplier 的 base / target，加上合并之后要补装的东西。
 *
 *  base / target   MergeApplier::apply(base, target, base, writer, mergeOptions)；新系统 base 为空，装进已有系统 base = 该系统现状；
 *  keyMap          业务键 → 目标逻辑键（新对象是 ≥10 亿的临时 id，合并后用 installedKeys() 换成真实 id）；
 *  deferred        合并之后才能装的租户库对象（看板 / 聚合页：pageId、数据流令牌要等栏目和数据流建好；引用二维码的打印模板）；
 *  publish         发布范围对象（PostInstaller 写；装进已有系统默认灰度，只给安装人，等「全员上线」再写）；
 *  resaveForms     表单之间互相引用成环时，合并后要再存一版才能把定义引用补齐的表单业务键。
 */
final class LocalizedPlan
{
    /** @var array<string, array<string, mixed>> 业务键 → 可移植对象 */
    public array $deferred = [];

    /** @var array<string, array<string, mixed>> */
    public array $publish = [];

    /** @var list<string> */
    public array $resaveForms = [];

    /** @var array<string, int> 表单业务键 → 安装时的 fieldCodeSeq */
    public array $codeSeq = [];

    /**
     * @param  array<string, string>  $keyMap
     * @param  array<string, mixed>  $mergeOptions
     */
    public function __construct(
        public readonly LogicalPackage $base,
        public readonly LogicalPackage $target,
        public array $keyMap,
        public readonly string $sysKey,
        public readonly bool $newSystem,
        public array $mergeOptions = [],
        public readonly bool $gray = false,
    ) {}

    /**
     * 合并后：业务键 → 真实逻辑键（临时 id 按 MergeApplier 的 id_map 换掉）。
     *
     * @param  array<string, int>  $idMap  MergeApplier 结果里的 id_map
     * @return array<string, string>
     */
    public function installedKeys(array $idMap): array
    {
        $out = [];
        $sys = $this->realLogical($this->sysKey, $idMap);
        $sysId = $sys !== null ? Ids::of($sys) : 0;
        foreach ($this->keyMap as $biz => $logical) {
            if (str_starts_with($logical, 'print:')) {
                if (isset($idMap[$logical])) {
                    $out[$biz] = 'print:'.$sysId.'/'.$idMap[$logical];
                }

                continue;
            }
            $real = $this->realLogical($logical, $idMap);
            if ($real !== null) {
                $out[$biz] = $real;
            }
        }

        return $out;
    }

    private function realLogical(string $logical, array $idMap): ?string
    {
        if (isset($idMap[$logical])) {
            return (string) strstr($logical, ':', true).':'.$idMap[$logical];
        }
        [$type, $rest] = array_pad(explode(':', $logical, 2), 2, '');
        if (in_array($type, ['form', 'flow', 'page', 'publish'], true)) {
            $col = 'col:'.$rest;

            return isset($idMap[$col]) ? $type.':'.$idMap[$col] : (Ids::isNew($rest) ? null : $logical);
        }

        return Ids::isNew(Ids::of($logical)) ? null : $logical;
    }
}
