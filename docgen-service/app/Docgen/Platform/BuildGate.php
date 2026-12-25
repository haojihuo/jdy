<?php

namespace App\Docgen\Platform;

use App\Models\DgLink;
use App\Models\DgRule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 改生成规则、作废关联之前的权限核对（S06-6）：和审批流程、打印模板一个口径——
 *   1) 是企业管理员；
 *   2) 开了 DOCGEN_NEED_MAINTAIN 时，还要有「表单设计维护」权限（缺省不看，老样子）；
 *   3) 牵涉到的每一个系统都在他的搭建范围里（来源、目标、匹配用的表、回写到的上游单据，改规则时新旧两份都算）。
 * 超级管理员不受搭建范围限制（平台本来就给他全部系统；系统被删掉以后，留下的规则也只有他能停用、删除）。
 * 平台问不到时不放行，但说清楚是「暂时核对不了」，不说成没权限。
 */
class BuildGate
{
    public function __construct(private readonly CompanyClient $company) {}

    /** @param  list<int>  $systemIds  牵涉到的系统 */
    public function deny(Request $request, array $systemIds, string $what): ?JsonResponse
    {
        if ($request->attributes->get('is_admin') !== true) {
            return $this->refuse('DOCGEN_ADMIN_ONLY', "只有企业管理员可以{$what}");
        }
        if ($request->attributes->get('level') === 'super_admin') {
            return null;
        }
        $userId = (int) $request->attributes->get('user_id');
        if ((bool) config('docgen.need_maintain', false)) {
            $maintain = $this->company->canMaintainForms($userId);
            if ($maintain === null) {
                return $this->unavailable();
            }
            if (! $maintain) {
                return $this->refuse('DOCGEN_NO_MAINTAIN', "你没有表单设计的维护权限，不能{$what}。请联系超级管理员在管理员权限里开通");
            }
        }
        $systemIds = array_values(array_unique(array_filter($systemIds, static fn (int $id): bool => $id > 0)));
        if ($systemIds === []) {
            return null; // 一个系统都没填：交给后面的校验去说缺什么
        }
        $mine = $this->company->designableSystemIds($userId);
        if ($mine === null) {
            return $this->unavailable();
        }

        return array_diff($systemIds, $mine) === []
            ? null
            : $this->refuse('DOCGEN_OUT_OF_SCOPE', "这里牵涉到不在你搭建范围里的系统，不能{$what}。请联系超级管理员，或者由负责这些系统的管理员来操作");
    }

    /**
     * 一条规则牵涉到的系统。$rule 可以是库里的规则，也可以是请求里还没核对过的内容。
     *
     * @param  DgRule|array<string, mixed>  $rule
     * @return list<int>
     */
    public static function ofRule(DgRule|array $rule): array
    {
        $ids = [self::id($rule['source_system_id'] ?? 0), self::id($rule['target_system_id'] ?? 0)];
        $config = is_array($rule['config'] ?? null) ? $rule['config'] : [];
        foreach (is_array($config['lookups'] ?? null) ? $config['lookups'] : [] as $lookup) {
            $ids[] = self::id(is_array($lookup) ? ($lookup['system_id'] ?? 0) : 0);
        }
        foreach (is_array($config['writebacks'] ?? null) ? $config['writebacks'] : [] as $writeback) {
            $to = is_array($writeback) && is_array($writeback['to'] ?? null) ? $writeback['to'] : [];
            $ids[] = self::id($to['system_id'] ?? 0);
        }

        return array_values(array_unique(array_filter($ids)));
    }

    /** @return list<int> */
    public static function ofLink(DgLink $link): array
    {
        return [(int) $link->src_system_id, (int) $link->dst_system_id];
    }

    private static function id(mixed $value): int
    {
        return is_scalar($value) ? max(0, (int) $value) : 0;
    }

    private function refuse(string $code, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], 403);
    }

    private function unavailable(): JsonResponse
    {
        return response()->json(['code' => 'DOCGEN_UNAVAILABLE', 'message' => '暂时核对不了你的搭建权限，请稍后再试'], 503);
    }
}
