<?php

namespace App\Http\Controllers;

use App\Domain\PrintTemplate\Exceptions\PrintTemplateNotFoundException;
use App\Domain\PrintTemplate\PrintTemplateService;
use App\Jdy2\CustomerStats\StatsApi;
use App\Jdy2\CustomerStats\TenantProbe;
use App\Services\Tenant\AppObjectNames;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * jdy2 overlay 新增文件（W3 客户统计，C0 §3.5）：打印模板只读统计。批量与清单只读 MySQL 索引行（不碰 Mongo 正文）。
 * 两套表名都认：按系统分表 system_<app>_print_templates（线上现状）与旧单表 print_templates；软删除不计。
 */
class Jdy2CustomerStatsController extends Controller
{
    private const LEGACY = 'print_templates';

    private const INVENTORY_LIMIT = 1000;

    public function __construct(private readonly TenantProbe $probe) {}

    public function batch(Request $request): JsonResponse
    {
        $ids = StatsApi::companyIds($request);
        if ($ids instanceof JsonResponse) {
            return $ids;
        }
        try {
            $this->probe->load($ids);
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '租户库信息暂时取不到', 503);
        }
        $out = [];
        $errors = [];
        foreach ($ids as $cid) {
            try {
                $out[$cid] = $this->summary($cid);
            } catch (Throwable $e) {
                report($e);
                $out[$cid] = array_map(fn () => null, $this->blank());
                $errors[$cid] = 'TENANT_DB_ERROR';
            }
        }

        return StatsApi::batch('print', $out, $errors);
    }

    /** @return array<string, mixed> */
    private function blank(): array
    {
        return [
            'tenant_db' => false,
            'templates' => 0,             // 未删除模板数（各系统合计）
            // 以下为 C0 之外的补充键
            'templates_deleted' => 0,     // 软删除
            'template_systems' => 0,      // 有模板的系统数
            'template_columns' => 0,      // 有模板的栏目数（system+column 去重）
            'last_updated_at' => null,
            'table_layout' => 'none',     // per_app（按系统分表）/ legacy（旧单表）/ mixed / none
        ];
    }

    /** @return array<string, mixed> */
    private function summary(int $cid): array
    {
        $out = $this->blank();
        $out['tenant_db'] = $this->probe->exists($cid);
        if (! $out['tenant_db']) {
            return $out;
        }
        $tables = $this->tables($cid);
        $out['table_layout'] = $this->layout($tables);
        $systems = [];
        $last = null;
        foreach ($tables as $t) {
            $out['templates'] += $this->probe->count($cid, $t, fn ($q) => $q->whereNull('deleted_at'));
            $out['templates_deleted'] += $this->probe->count($cid, $t, fn ($q) => $q->whereNotNull('deleted_at'));
            foreach ($this->probe->table($cid, $t)->whereNull('deleted_at')->select(['system_id', 'column_id'])->distinct()->get() as $r) {
                $systems[(int) $r->system_id] = true;
                $out['template_columns']++;
            }
            $max = $this->probe->table($cid, $t)->whereNull('deleted_at')->max('updated_at');
            if ($max !== null && ($last === null || (string) $max > (string) $last)) {
                $last = $max;
            }
        }
        $out['template_systems'] = count($systems);
        $out['last_updated_at'] = StatsApi::iso($last);

        return $out;
    }

    public function inventory(int $cid): JsonResponse
    {
        $limit = max(1, (int) (config('jdy2_customer_stats.inventory_limit') ?: self::INVENTORY_LIMIT));
        try {
            $summary = $this->summary($cid);
            $list = [];
            $truncated = false;
            foreach ($summary['tenant_db'] ? $this->tables($cid) : [] as $t) {
                $rows = $this->probe->table($cid, $t)->whereNull('deleted_at')
                    ->select(['id', 'system_id', 'column_id', 'name', 'is_default', 'created_by', 'created_at', 'updated_at'])
                    ->orderBy('system_id')->orderBy('column_id')->orderBy('id')->limit($limit + 1)->get();
                foreach ($rows as $r) {
                    if (count($list) >= $limit) {
                        $truncated = true;
                        break 2;
                    }
                    $list[] = [
                        'id' => (int) $r->id,
                        'name' => (string) $r->name,
                        'system_id' => (int) $r->system_id,
                        'column_id' => (int) $r->column_id,
                        'updated_at' => StatsApi::iso($r->updated_at),
                        'is_default' => (bool) $r->is_default,
                        'created_by' => $r->created_by !== null ? (int) $r->created_by : null,
                        'created_at' => StatsApi::iso($r->created_at),
                        'storage' => $t === self::LEGACY ? 'legacy' : 'per_app',
                    ];
                }
            }
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '租户库信息暂时取不到', 503);
        }

        return StatsApi::ok('print', ['company_id' => $cid, 'summary' => $summary, 'templates' => $list, 'truncated' => $truncated]);
    }

    /**
     * 只读模板版式：先在索引表里定位（表不在就 404，绝不让 show() 去懒建表），再走上游 PrintTemplateService::show 读 Mongo 正文。
     * 模板里只有版式与字段绑定，没有业务记录；仍按键名把疑似密钥打码。
     */
    public function template(Request $request, int $cid, int $id, PrintTemplateService $templates, AppObjectNames $names): JsonResponse
    {
        $want = $request->query('system_id');
        if ($want !== null && (! ctype_digit((string) $want) || (int) $want <= 0)) {
            return StatsApi::error('VALIDATION_FAILED', 'system_id 只能是正整数', 422);
        }
        try {
            $hits = [];
            foreach ($this->probe->exists($cid) ? $this->tables($cid) : [] as $t) {
                $q = $this->probe->table($cid, $t)->where('id', $id)->whereNull('deleted_at');
                if ($want !== null) {
                    $q->where('system_id', (int) $want);
                }
                foreach ($q->get(['system_id']) as $r) {
                    $hits[(int) $r->system_id] = $t;
                }
            }
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '租户库信息暂时取不到', 503);
        }
        if ($hits === []) {
            return StatsApi::error('NOT_FOUND', '模板不存在', 404);
        }
        if (count($hits) > 1) {
            return StatsApi::error('AMBIGUOUS_ID', '多个系统里有同号模板，请带 system_id', 409);
        }
        $systemId = (int) array_key_first($hits);
        // show() 按当前开关拼表名，且会懒建表：命中的表必须正是它要读的那张，否则（开关与实际存量不一致）不调用，按不存在处理
        if ($names->printTemplates($systemId) !== $hits[$systemId]) {
            return StatsApi::error('NOT_FOUND', '模板不存在', 404);
        }
        try {
            $doc = $templates->show($cid, $id, $systemId);
        } catch (PrintTemplateNotFoundException) {
            return StatsApi::error('NOT_FOUND', '模板不存在', 404);
        } catch (Throwable $e) {
            report($e);

            return StatsApi::error('STATS_UNAVAILABLE', '模板正文暂时取不到', 503);
        }
        $tpl = is_array($doc['template'] ?? null) ? $doc['template'] : [];

        return StatsApi::definition('print', $cid, 'print_template', $id, isset($tpl['name']) ? (string) $tpl['name'] : null, $tpl['updated_at'] ?? null,
            StatsApi::maskSecrets(is_array($doc['data'] ?? null) ? $doc['data'] : []), [
                'system_id' => $systemId,
                'column_id' => isset($tpl['column_id']) ? (int) $tpl['column_id'] : null,
                'is_default' => (bool) ($tpl['is_default'] ?? false),
            ]);
    }

    /** @return list<string> 该企业的模板表（按系统分表 + 旧单表，存在才算） */
    private function tables(int $cid): array
    {
        $prefix = preg_quote((string) config('tenant.app_table_prefix', 'system_'), '/');
        $tables = $this->probe->tablesMatching($cid, '/^'.$prefix.'\d+_print_templates$/');
        if ($this->probe->hasTable($cid, self::LEGACY)) {
            $tables[] = self::LEGACY;
        }

        return $tables;
    }

    /** @param list<string> $tables */
    private function layout(array $tables): string
    {
        $legacy = in_array(self::LEGACY, $tables, true);
        $perApp = count($tables) > ($legacy ? 1 : 0);

        return match (true) {
            $legacy && $perApp => 'mixed',
            $legacy => 'legacy',
            $perApp => 'per_app',
            default => 'none',
        };
    }
}
