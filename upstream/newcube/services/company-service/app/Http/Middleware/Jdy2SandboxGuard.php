<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Support\Jdy2\Sandbox\SandboxCompanies;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * jdy2 overlay 新增文件（合作伙伴 G 包）：沙箱企业的全局守卫（P5 §3.2）。
 *
 * 一、沙箱里的组织是客户组织的**只读镜像**（克隆时按原 id 复制，让审批指定成员、发布范围在沙箱和生产是同一组 id），
 *    所以沙箱企业的组织 / 管理员权限 / 成员菜单授权 / 公众号 / 企业认证写接口一律 403 SANDBOX_ORG_READONLY。
 *    伙伴员工的影子成员由 F 包内部口 /internal/jdy2/delegate-members 加，不走这些接口，不受影响。
 * 二、平台端：客户列表、套餐计数不含沙箱企业；对沙箱企业改套餐 / 延期 / 停用 / 合同 一律 403（它不是客户）。
 *
 * 上游的路由、控制器、服务类都不动；查不到沙箱登记表时放行（= 上游原样行为）。
 */
class Jdy2SandboxGuard
{
    /** 企业端：沙箱里关闭的写接口（路径前缀，均相对 api/v1/） */
    private const ORG_WRITE_PREFIXES = [
        'org/', 'internal/org/', 'admin-perm/', 'member-menu-grants/', 'weixin/', 'internal/weixin-member-bind/', 'company-cert/',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $path = ltrim((string) $request->path(), '/');
        if (! str_starts_with($path, 'api/v1/')) {
            return $next($request);
        }
        $rel = substr($path, 7);
        $write = ! in_array(strtoupper($request->getMethod()), ['GET', 'HEAD', 'OPTIONS'], true);

        // 平台端
        if (preg_match('#^platform/customers/(\d+)/#', $rel, $m) === 1 && $write && SandboxCompanies::isSandbox((int) $m[1])) {
            return $this->deny('沙箱企业不是平台客户，不能改套餐、延期、停用或签合同');
        }
        if ($rel === 'platform/customers' || $rel === 'platform/customers/plan-counts') {
            Company::addGlobalScope('jdy2_hide_sandbox', static function (Builder $q): void {
                $q->whereNotIn($q->getModel()->getTable().'.id', DB::table(SandboxCompanies::TABLE)->select('company_id'));
            });
        }

        if (! $write) {
            return $next($request);
        }
        $cid = (int) $request->headers->get('X-Company-Id', 0);
        if (preg_match('#^companies/(\d+)$#', $rel, $m) === 1 && SandboxCompanies::isSandbox((int) $m[1])) {
            return $this->deny('沙箱企业的企业资料不能修改');
        }
        if ($cid > 0 && SandboxCompanies::isSandbox($cid)) {
            foreach (self::ORG_WRITE_PREFIXES as $p) {
                if (str_starts_with($rel.'/', $p)) {
                    return $this->deny('沙箱里的组织是客户组织的只读镜像，不能修改');
                }
            }
        }

        return $next($request);
    }

    private function deny(string $message): Response
    {
        return response()->json(['code' => 'SANDBOX_ORG_READONLY', 'message' => $message, 'data' => null], 403);
    }
}
