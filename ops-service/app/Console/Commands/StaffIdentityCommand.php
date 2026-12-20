<?php

namespace App\Console\Commands;

use App\Rbac\Directory;
use App\Rbac\Identity;
use App\Rbac\StaffMap;
use App\Support\OpsException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Jdy2\LogClient\LogClient;
use Throwable;

/**
 * 引导用（R18 / S13-2）：还没有两位登记了证件的超级管理员时，没人能复核「登记证件」单。由运维在服务器上当面核对证件后执行：
 *   php artisan ops:staff-identity <员工 id> --type=id_card --by="张三（运维）"
 * 证件号从标准输入读，不进命令行历史、不回显、不写日志。已登记的员工不能用命令改，改走员工管理里的双人审核。
 * 已经有两位登记了证件的在职超管后，命令拒绝执行（加 --force 并写明原因才行，并留审计）。
 */
class StaffIdentityCommand extends Command
{
    protected $signature = 'ops:staff-identity {staff : 员工 id} {--type=id_card : id_card|passport|hk_mo_tw|other} {--by= : 执行人（必填，留痕）} {--force= : 已有两位登记证件的超管时仍要执行的原因}';

    protected $description = '给员工登记核对过的证件（只在引导期用；之后走员工管理里的双人审核）';

    public function handle(): int
    {
        $by = trim((string) $this->option('by'));
        if (mb_strlen($by) < 2) {
            $this->error('--by 必填：写明是谁核对的证件');

            return self::FAILURE;
        }
        $s = Directory::staff((int) $this->argument('staff'));
        if ($s === null || $s->status === 'left') {
            $this->error('员工不存在或已离职');

            return self::FAILURE;
        }
        if (($s->identity_digest ?? null) !== null) {
            $this->error('这位员工已经登记过证件；要改请在员工管理里提交，由另一位超管复核');

            return self::FAILURE;
        }
        $force = trim((string) $this->option('force'));
        if (self::verifiedSupers() >= 2 && mb_strlen($force) < 4) {
            $this->error('已经有两位登记了证件的在职超级管理员，请在员工管理里提交登记、由另一位超管复核；确需用命令请加 --force="原因"');

            return self::FAILURE;
        }
        $num = $this->input->isInteractive() ? $this->secret('证件号（不回显）') : trim((string) fgets(STDIN)); // -n：从标准输入读一行（脚本化引导用）
        try {
            $id = Identity::make((string) $this->option('type'), (string) $num);
            Identity::assertFree($id['digest'], (int) $s->id);
        } catch (OpsException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        DB::table('ops_staff')->where('id', $s->id)->update(['identity_digest' => $id['digest'], 'identity_hint' => $id['hint'], 'identity_set_by' => null,
            'identity_approved_by' => null, 'identity_change_id' => null, 'identity_via' => 'cli', 'identity_set_at' => now(), 'updated_at' => now()]);
        StaffMap::write();
        $detail = ['staff_id' => (int) $s->id, 'hint' => $id['hint'], 'by' => mb_substr($by, 0, 64), 'force' => $force !== '' ? mb_substr($force, 0, 200) : null];
        Log::warning('ops.staff_identity_cli', $detail);
        try {
            LogClient::audit(['side' => 'platform', 'module' => 'system', 'action' => 'ops.staff.identity_cli', 'level' => 4, 'target_type' => 'ops_staff',
                'target_id' => (string) $s->id, 'result' => 'success', 'diff' => $detail]);
        } catch (Throwable) {
        }
        $this->info('已登记：员工 #'.$s->id.' '.$s->name.'，'.$id['hint']);

        return self::SUCCESS;
    }

    public static function verifiedSupers(): int
    {
        $super = Directory::superRoleId();

        return $super <= 0 ? 0 : (int) DB::table('ops_staff_roles')->join('ops_staff', 'ops_staff.id', '=', 'ops_staff_roles.staff_id')
            ->where('ops_staff_roles.role_id', $super)->where('ops_staff.status', 'active')->whereNotNull('ops_staff.identity_digest')
            ->where(fn ($w) => $w->whereNull('ops_staff.expires_at')->orWhere('ops_staff.expires_at', '>', now()))->count();
    }
}
