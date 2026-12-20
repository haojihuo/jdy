<?php
// 只用于 wrap_CP_e2e / wrap_CP_t_* 临时库
$t = '/srv/jdy-work/CP/'.getenv('TREE').'/partner-service';
require $t.'/vendor/autoload.php';
$app = require $t.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
use Illuminate\Support\Facades\DB;
if (! str_starts_with((string) DB::connection()->getDatabaseName(), 'wrap_CP_')) { exit("wrong db\n"); }
$lc = app(App\Modules\Core\Services\PartnerLifecycle::class);
$mk = function (int $cid, string $name) use ($lc) {
    $sid = $lc->ensureSubject($cid, null, 'ENTERPRISE', $name);
    $role = DB::table('pt_role_types')->where('code', 'PARTNER')->exists() ? ['PARTNER', 'PT_BASIC'] : ['SW_SP', 'SW_STD'];
    $mid = $lc->createApplication($sid, $role[0], $role[1], ['operator_id' => 1, 'invited' => true]);
    $lc->activate($mid, ['payment_waived' => true, 'operator_id' => 1]);
    return [$sid, $mid, $role[0]];
};
[$s1, $m1, $rc] = $mk(200, '云图信息技术有限公司');
[$s2, $m2] = $mk(210, '远航数字科技有限公司');
foreach ([202 => 'PARTNER_ADMIN', 203 => 'COOP_MANAGER', 204 => 'FINANCE'] as $u => $r) {
    DB::table('pt_company_staff')->insertOrIgnore(['company_id' => 200, 'user_id' => $u, 'role' => $r, 'created_at' => now(), 'updated_at' => now()]);
}
$coop = fn (int $company, int $sid, int $mid, $acc, $end = null) => DB::table('pd_cooperations')->insertGetId([
    'company_id' => $company, 'subject_id' => $sid, 'membership_id' => $mid, 'role_code' => $rc, 'origin' => 'company', 'initiator_side' => 'company',
    'status' => $end ? 'ended' : 'accepted', 'accepted_at' => $acc, 'ended_at' => $end, 'company_user_id' => 102, 'created_at' => now(), 'updated_at' => now()]);
$a = $coop(100, $s1, $m1, now()->subDays(40));
$b = $coop(100, $s2, $m2, now()->subDays(400), now()->subDays(200));
$c = $coop(300, $s2, $m2, now()->subDays(20));
foreach ([1 => [1, 2], 100 => [101], 200 => [201], 210 => [211], 300 => [301]] as $cid => $us) {
    foreach ($us as $u) {
        DB::statement("CREATE TABLE IF NOT EXISTS wrap_CP_t_$cid.iam_user (user_id bigint, company_id bigint, permission_level varchar(32), display_name varchar(64), employment_status int, deleted_at datetime null)");
        DB::insert("INSERT INTO wrap_CP_t_$cid.iam_user VALUES (?,?,'super_admin',?,1,NULL)", [$u, $cid, 'U'.$u]);
    }
}
$pid = DB::table('pf_review_posts')->where('code', 'PARTNER_REVIEW')->value('id') ?? DB::table('pf_review_posts')->insertGetId(['code' => 'PARTNER_REVIEW', 'name' => '复核', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
foreach ([1, 2] as $u) { DB::table('pf_review_post_members')->insertOrIgnore(['post_id' => $pid, 'user_id' => $u, 'created_at' => now(), 'updated_at' => now()]); }
echo json_encode(['coop' => $a, 'expired' => $b, 'other' => $c, 's1' => $s1, 'm1' => $m1]);
