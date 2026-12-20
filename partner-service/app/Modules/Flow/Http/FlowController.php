<?php

namespace App\Modules\Flow\Http;

use App\Modules\Flow\Ports\CorePort;
use App\Modules\Flow\Support\Ctx;
use App\Modules\Flow\Support\FlowException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** B 包控制器公共：操作人、实例归属校验、企业内权限 */
abstract class FlowController
{
    /** 企业端写操作需要的团队角色（契约 §2：超管或伙伴事务管理员） */
    public const WRITE_ROLES = ['SUPER_ADMIN', 'PARTNER_ADMIN'];

    /** 企业端查看申请：再加财务（要看缴费） */
    public const READ_ROLES = ['SUPER_ADMIN', 'PARTNER_ADMIN', 'FINANCE'];

    protected function actor(Request $r, string $type = 'company'): array
    {
        return ['type' => $type, 'id' => Ctx::userId($r), 'ip' => Ctx::ip($r), 'company_id' => Ctx::companyId($r)];
    }

    /** @return list<string> */
    protected function staffRoles(Request $r): array
    {
        $roles = $r->attributes->get('partner_staff_roles');
        if (! is_array($roles)) {
            $cid = Ctx::companyId($r);
            $uid = Ctx::userId($r);
            $roles = $cid > 0 && $uid > 0 ? app(CorePort::class)->staffRoles($cid, $uid) : [];
        }
        if (Ctx::companyRole($r) === 'super_admin' && ! in_array('SUPER_ADMIN', $roles, true)) {
            $roles[] = 'SUPER_ADMIN';
        }

        return $roles;
    }

    protected function requireStaff(Request $r, array $roles): void
    {
        if (array_intersect($roles, $this->staffRoles($r)) === []) {
            throw FlowException::staffForbidden();
        }
    }

    /** 当前请求能看到的实例：本企业的；自然人主体的申请只对本人可见。看不到一律 404（不泄露别家单号是否存在） */
    protected function ownInstance(Request $r, string $no): object
    {
        $i = DB::table('pf_instances')->where('instance_no', $no)->first();
        if ($i === null) {
            throw FlowException::notFound('申请不存在');
        }
        $cid = Ctx::companyId($r);
        $person = $r->attributes->get('partner_person');
        $ok = ((int) $i->company_id > 0 && (int) $i->company_id === $cid)
            || ((int) $i->company_id === 0 && is_array($person) && (int) ($person['id'] ?? 0) === (int) $i->subject_id);
        if (! $ok) {
            throw FlowException::notFound('申请不存在');
        }

        return $i;
    }

    /** 实例的某次节点运行 */
    protected function run(object $i, int $runId): object
    {
        $run = DB::table('pf_node_runs')->where('id', $runId)->where('instance_id', $i->id)->first();
        if ($run === null) {
            throw FlowException::notFound('节点不存在');
        }

        return $run;
    }

    /** 自然人申请（company_id=0）只有本人；企业申请看团队角色 */
    protected function requireInstanceStaff(Request $r, object $i, array $roles): void
    {
        if ((int) $i->company_id === 0) {
            return; // ownInstance 已校验是本人
        }
        $this->requireStaff($r, $roles);
    }

    protected function page(Request $r): array
    {
        return [max(1, (int) $r->query('page', 1)), min(100, max(1, (int) $r->query('page_size', 20)))];
    }
}
