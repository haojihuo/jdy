<?php

namespace App\Docgen\Platform;

use App\Models\DgRule;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * 看记录里的内容、点重试之前：牵涉到的每一张表，他是不是都有设计权限（和「触发记录」问的是同一个接口）。
 * 是企业管理员还不够——管理员也有自己的搭建范围，记录里带着别的表的内容。
 *   ALL   每张都有：照常
 *   SOME  只有一部分：看得到有这条记录，内容隐去，不能重试
 *   NONE  一张都没有：按「不存在」回
 *   DOWN  问不到：一律不给，请他稍后再试
 */
class TableGate
{
    public const ALL = 'all';

    public const SOME = 'some';

    public const NONE = 'none';

    public const DOWN = 'down';

    /** 隐去内容以后，原因那一格写的话 */
    public const HIDDEN = '牵涉到你没有设计权限的表单，内容不显示';

    /** @var array<string, bool> */
    private array $known = [];

    public function __construct(private readonly CompanyClient $company) {}

    /** @param  list<array{0: int, 1: int}>  $tables  [系统号, 栏目号] */
    public function see(Request $request, array $tables): string
    {
        if ($request->attributes->get('is_admin') !== true) {
            return self::NONE;
        }
        if ($request->attributes->get('level') === 'super_admin') {
            return self::ALL;
        }
        $userId = (int) $request->attributes->get('user_id');
        $yes = $no = 0;
        try {
            foreach ($tables as [$system, $column]) {
                $key = $request->attributes->get('company_id').':'.$userId.':'.$system.':'.$column;
                $can = $this->known[$key] ??= $system > 0 && $column > 0
                    && $this->company->strictly(fn (): bool => $this->company->canDesign($userId, $system, $column));
                $can ? $yes++ : $no++;
            }
        } catch (PlatformUnavailable|ConnectionException) {
            return self::DOWN;
        }

        return match (true) {
            $yes === 0 => self::NONE,
            $no === 0 => self::ALL,
            default => self::SOME,
        };
    }

    /**
     * 一条规则牵涉到的表：来源、目标、回写到的上游单据。$rule 也可以是任务里存的规则快照；规则查不到了传 null。
     *
     * @param  DgRule|array<string, mixed>|null  $rule
     * @return list<array{0: int, 1: int}>
     */
    public static function ofRule(DgRule|array|null $rule): array
    {
        if ($rule === null) {
            return [];
        }
        $out = [[(int) ($rule['source_system_id'] ?? 0), (int) ($rule['source_column_id'] ?? 0)], [(int) ($rule['target_system_id'] ?? 0), (int) ($rule['target_column_id'] ?? 0)]];
        $config = is_array($rule['config'] ?? null) ? $rule['config'] : [];
        foreach (is_array($config['writebacks'] ?? null) ? $config['writebacks'] : [] as $w) {
            $to = is_array($w) && is_array($w['to'] ?? null) ? $w['to'] : [];
            if (($to['kind'] ?? '') === 'ancestor') {
                $out[] = [(int) ($to['system_id'] ?? 0), (int) ($to['column_id'] ?? 0)];
            }
        }

        return $out;
    }

    public static function unavailable(): JsonResponse
    {
        return response()->json(['code' => 'DOCGEN_UNAVAILABLE', 'message' => '暂时核对不了你的设计权限，请稍后再试'], 503);
    }
}
