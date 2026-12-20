<?php

namespace App\Market\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * 企业套餐的额度与功能（只读 billing 的权益快照）。
 *  - scheduleMinutes()：装数据流时的最短定时间隔。以前一律按固定的 10 分钟收紧，基础版要求 30 分钟，
 *    开定时被 402 拒绝，整条流被记成「没装上」；
 *  - check()：安装预检。包里声明的额度 / 功能对不上套餐时在安装前就说清楚，不要装到一半再回滚。
 * billing 没配置、连不上、平台企业、总开关关着：一律当作不限（真正的拦截仍在各服务里）。
 */
class PlanLimits
{
    /** 功能键 → 客户看得懂的名字 */
    private const FEATURES = ['f_print_designer' => '打印模板', 'f_data_factory' => '数据工厂', 'f_docgen' => '单据自动生成', 'f_ai_tools' => 'AI 小工具',
        'f_message_push' => '消息推送', 'f_custom_page' => '自定义页面', 'f_survey' => '问卷', 'f_weboffice' => '在线文档'];

    /** @var array<int, array<string, mixed>|null> */
    private array $memo = [];

    public function scheduleMinutes(int $companyId): int
    {
        $floor = (int) config('installer_market.limits.df_min_schedule_minutes');

        return max($floor, $this->limit($this->entitlements($companyId), 'df_min_schedule_minutes') ?? 0);
    }

    /**
     * @param  array<string, mixed>  $requires  manifest.requires
     * @param  int|null  $systems  企业现有系统数（计费没有这个数：没人上报，快照里一直是 0）
     * @return list<array{key: string, level: string, msg: string, fix_url: ?string}>
     */
    public function check(int $companyId, array $requires, bool $newSystem, ?int $systems = null): array
    {
        $ent = $this->entitlements($companyId);
        if ($ent === null) {
            return [];
        }
        $plan = '「'.(string) ($ent['edition_name'] ?? '当前套餐').'」';
        $need = (array) ($requires['quotas'] ?? []);
        $out = [];
        if ($newSystem) {
            $max = $this->limit($ent, 'max_cube_systems');
            $used = $systems ?? (int) ($ent['meters']['max_cube_systems']['used'] ?? 0);
            if ($max !== null && $max >= 0 && $used + 1 > $max) {
                $out[] = self::item('quota:max_cube_systems', 'error', $plan.'最多建 '.$max.' 个系统，现在已有 '.$used.' 个，装不下新系统。请先升级套餐，或选「装进已有系统」');
            }
        }
        $forms = (int) ($need['max_forms_per_system'] ?? 0);
        $max = $this->limit($ent, 'max_forms_per_system');
        if ($max !== null && $max >= 0 && $forms > $max) {
            $out[] = self::item('quota:max_forms_per_system', 'error', '这个应用有 '.$forms.' 张表单，'.$plan.'每个系统最多 '.$max.' 张，装不上。请先升级套餐');
        }
        $miss = [];
        foreach ((array) ($requires['plan_features'] ?? []) as $f) {
            if (isset($ent['features'][$f]) && (int) $ent['features'][$f] !== 1) {
                $miss[] = self::FEATURES[$f] ?? (string) $f;
            }
        }
        if ($miss !== []) {
            $out[] = self::item('feature', 'warn', $plan.'不含'.implode('、', array_map(static fn ($n) => '「'.$n.'」', array_unique($miss))).'，这部分内容可能装不上或用不了。升级套餐后可在「我的应用」里点「修复」补装');
        }

        return $out;
    }

    /** @return array<string, mixed>|null 拿不到 / 不受限时为 null */
    private function entitlements(int $companyId): ?array
    {
        if (array_key_exists($companyId, $this->memo)) {
            return $this->memo[$companyId];
        }
        $c = (array) config('installer_market.billing');
        $ent = null;
        if ($companyId > 0 && ! empty($c['url']) && ! empty($c['token'])) {
            try {
                $r = Http::connectTimeout(2)->timeout(5)->acceptJson()->withHeaders(['X-Billing-Internal-Token' => (string) $c['token'], 'X-Service-Name' => 'installer-service'])
                    ->get($c['url'].'/api/v1/internal/billing/entitlements/'.$companyId);
                $d = $r->successful() ? $r->json('data') : null;
                $ent = is_array($d) && empty($d['exempt']) && ($d['enforce'] ?? true) !== false ? $d : null;
            } catch (\Throwable $e) {
                Log::warning('installer.plan_limits_unavailable', ['company_id' => $companyId, 'error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        return $this->memo[$companyId] = $ent;
    }

    private function limit(?array $ent, string $meter): ?int
    {
        $row = $ent['meters'][$meter] ?? null;
        if (! is_array($row) || ! is_numeric($row['limit'] ?? null) || ($row['enforce'] ?? true) === false) {
            return null;
        }

        return (int) $row['limit'];
    }

    private static function item(string $key, string $level, string $msg): array
    {
        return ['key' => $key, 'level' => $level, 'msg' => $msg, 'fix_url' => '/plan-center'];
    }
}
