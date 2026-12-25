<?php

namespace App\Http\Middleware;

use App\Models\Tenant\IamUser;
use App\Services\Tenant\TenantMysqlMigrationService;
use App\Support\Jdy2\Delegation\DelegateMembers;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * jdy2 overlay 新增文件（委托第二批 W3，F §5 第 17 条）：客户企业的管理员不能在组织界面改动「外部服务人员」（委托影子成员）。
 *
 * 影子成员的进出、级别、可访问系统全部由委托单决定（partner-service → 内部口 delegate-members）。
 * 以前客户管理员可以在组织页编辑或移除影子成员：移除会让委托 token 失效但委托单还显示「进行中」，编辑能改显示名 / 部门 / 级别，
 * 两边对不上。现在要动这些人只能到委托单上「结束委托」或调整指派。
 *
 * 拦的接口（全局中间件，只看路径，不依赖路由解析；不带 X-Company-Id 的请求原样放行）：
 *   PATCH / PUT / DELETE org/members/{iamUserId}        目标是影子成员 → 409 DELEGATE_SHADOW_MEMBER
 *   PUT admin-perm/groups/{id}/members                  名单里有影子成员 → 409（外部人员不能进管理员权限组）
 *   PUT system-apps/{sid}/access-members                整表替换：影子成员按委托范围自动保留 / 剔除，不报错
 *                                                       （上游前端会把现有成员整表带回；客户只是改别人时不该被打断）
 *   PUT member-menu-grants/{iamUserId}                  XB2（RB2 P2-3）：目标是影子成员 → 409（菜单准入由委托 token 决定，客户不能另加）
 *   POST org/members/import                             XB2（RB2 P2-3）：上游按手机号导入，已在册（未软删）的成员一律报「已是本企业成员」、不改；
 *                                                       能被导入改动的只有已软删的成员行（按导入行的级别 / 部门恢复）。所以：登记中的影子成员
 *                                                       若 iam_user 处于软删状态 → 整次导入 409（先到委托单处理）；导入后再核对一遍影子成员的
 *                                                       级别 / 部门 / 软删状态，有变化记 error 日志（不该发生，发生了要人工看）
 * 登记表读不到（迁移没跑、库抖动）时放行并记 warning：这里是防误操作，真正的权限闸门仍是网关与 ScopeGuard。
 */
class Jdy2DelegationShadowMemberGuard
{
    public function handle(Request $request, Closure $next): Response
    {
        $companyId = (int) $request->headers->get('X-Company-Id', 0);
        $method = strtoupper($request->method());
        if ($companyId <= 0 || in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) || ! $request->is('api/v1/*')) {
            return $next($request);
        }
        $path = substr($request->decodedPath(), strlen('api/v1/')); // 和路由匹配用同一个（解码后的）路径，否则编码过的地址能绕过
        if ($method === 'POST') {
            return $path === 'org/members/import' ? self::guardImport($request, $next, $companyId) : $next($request);
        }

        try {
            if (preg_match('#^org/members/(\d+)$#', $path, $m) === 1) {
                if (self::shadowRows($companyId, [(int) $m[1]]) !== []) {
                    return self::deny('外部服务人员由委托单管理，不能在组织里编辑或移除；如需让其离开，请到委托单上结束委托');
                }
            } elseif ($method === 'PUT' && preg_match('#^member-menu-grants/(\d+)$#', $path, $m) === 1) {
                if (self::shadowRows($companyId, [(int) $m[1]]) !== []) {
                    return self::deny('外部服务人员（委托人员）能用哪些菜单由委托单决定，不能在这里另外授权');
                }
            } elseif ($method === 'PUT' && preg_match('#^admin-perm/groups/\d+/members$#', $path) === 1) {
                $ids = self::ids($request->input('iam_user_ids'));
                if ($ids !== [] && self::shadowRows($companyId, $ids) !== []) {
                    return self::deny('外部服务人员（委托人员）不能加入管理员权限组');
                }
            } elseif ($method === 'PUT' && preg_match('#^system-apps/(\d+)/access-members$#', $path, $m) === 1
                && $request->headers->get('X-Delegate-Id') === null) {
                self::keepShadowAccess($request, $companyId, (int) $m[1]);
            }
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.shadow_guard_failed', ['path' => $path, 'error' => $e->getMessage()]);
        }

        return $next($request);
    }

    /**
     * 成员导入（XB2，RB2 P2-3）：见类注释。登记表 / 租户库读不到时放行并记 warning（同其他分支：防误操作，不是权限闸门）。
     */
    private static function guardImport(Request $request, Closure $next, int $companyId): Response
    {
        $before = null;
        try {
            $rows = self::shadowRows($companyId, null);
            if ($rows !== []) {
                app(TenantMysqlMigrationService::class)->ensureSchema($companyId);
                $before = self::iamState($companyId, array_map(static fn ($r) => (int) $r->iam_user_id, $rows));
                if (array_filter($before, static fn (array $st) => $st['deleted']) !== []) {
                    return self::deny('有外部服务人员（委托人员）的成员记录处于已移除状态，导入可能把他按导入表里的级别 / 部门恢复；请先到委托单上处理后再导入');
                }
            }
        } catch (Throwable $e) {
            Log::warning('jdy2.delegation.shadow_guard_failed', ['path' => 'org/members/import', 'error' => $e->getMessage()]);
            $before = null;
        }
        $response = $next($request);
        if ($before !== null && $before !== []) {
            try {
                $after = self::iamState($companyId, array_keys($before));
                $changed = array_keys(array_filter($before, static fn (array $st, int $id) => ($after[$id] ?? null) !== $st, ARRAY_FILTER_USE_BOTH));
                if ($changed !== []) {
                    Log::error('jdy2.delegation.shadow_import_changed', ['company_id' => $companyId, 'iam_user_ids' => $changed]);
                }
            } catch (Throwable $e) {
                Log::warning('jdy2.delegation.shadow_guard_failed', ['path' => 'org/members/import', 'stage' => 'after', 'error' => $e->getMessage()]);
            }
        }

        return $response;
    }

    /**
     * @param  list<int>  $iamIds
     * @return array<int, array{deleted: bool, level: string, dept: int}>
     */
    private static function iamState(int $companyId, array $iamIds): array
    {
        $out = [];
        foreach (IamUser::withTrashed()->where('company_id', $companyId)->whereIn('id', $iamIds)->get() as $iam) {
            $out[(int) $iam->id] = ['deleted' => $iam->trashed(), 'level' => (string) $iam->permission_level, 'dept' => (int) $iam->primary_dept_id];
        }
        ksort($out);

        return $out;
    }

    /**
     * 访问成员整表替换：委托范围里含本系统的影子成员一律补回名单（客户删不掉），范围外的影子成员一律剔除（客户加不进）。
     */
    private static function keepShadowAccess(Request $request, int $companyId, int $systemId): void
    {
        $given = $request->input('iam_user_ids');
        if (! is_array($given)) {
            return; // 交给上游校验报 422
        }
        $ids = self::ids($given);
        $entitled = [];
        $allShadow = [];
        foreach (self::shadowRows($companyId, null) as $row) {
            $iam = (int) $row->iam_user_id;
            $allShadow[$iam] = true;
            if ((string) $row->target_kind === 'production' && in_array($systemId, DelegateMembers::scopeOf($row)->systemIds(), true)) {
                $entitled[$iam] = true;
            }
        }
        if ($allShadow === []) {
            return;
        }
        $kept = array_values(array_filter($ids, static fn (int $id) => ! isset($allShadow[$id])));
        $final = array_values(array_unique(array_merge($kept, array_keys($entitled))));
        sort($final);
        $before = $ids;
        sort($before);
        if ($final !== $before) {
            Log::info('jdy2.delegation.shadow_access_kept', ['company_id' => $companyId, 'system_id' => $systemId, 'given' => count($ids), 'final' => count($final)]);
            $request->merge(['iam_user_ids' => $final]);
        }
    }

    /**
     * 这家企业里仍登记着的影子成员行（未移除；到期未清理的也算，它们仍归委托单管）。
     *
     * @param  list<int>|null  $iamIds  null = 全部
     * @return list<object>
     */
    private static function shadowRows(int $companyId, ?array $iamIds): array
    {
        if (! Schema::hasTable(DelegateMembers::TABLE)) {
            return [];
        }
        $q = DB::table(DelegateMembers::TABLE)->where('company_id', $companyId)->whereNull('removed_at');
        if ($iamIds !== null) {
            $q->whereIn('iam_user_id', $iamIds);
        }

        return $q->get(['iam_user_id', 'target_kind', 'scope_json'])->all();
    }

    /** @return list<int> */
    private static function ids(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $raw), static fn (int $v) => $v > 0)));
    }

    private static function deny(string $message): JsonResponse
    {
        return response()->json(['code' => 'DELEGATE_SHADOW_MEMBER', 'message' => $message, 'data' => null], 409);
    }
}
