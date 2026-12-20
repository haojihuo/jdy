<?php

namespace Tests\Modules\Core;

use Illuminate\Support\Facades\DB;

/** 文件代理：本企业原样、他人看主页资料要伙伴可见且加水印、HTML 一律下载、跨企业 403 */
class FileProxyTest extends CoreTestCase
{
    private function png(): string
    {
        $img = imagecreatetruecolor(200, 120);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 255, 255));
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    public function test_owner_sees_original_others_need_scope(): void
    {
        if (! function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('需要 GD');
        }
        $png = $this->png();
        $this->ossFiles = [11 => [100, 'image/png', $png], 12 => [100, 'text/html', '<script>alert(1)</script>']];
        $this->activeMembership(100, 'SW_SP', 'SW_CERT');

        $own = $this->get('/api/v1/partner/files/11', $this->gw(100));
        $own->assertOk();
        $this->assertSame($png, $own->getContent());

        // 未登记可见范围：别的企业 403
        $this->get('/api/v1/partner/files/11', $this->gw(200))->assertStatus(403)->assertJsonPath('code', 'FILE_FORBIDDEN');
        // 伙伴把它登记为主页资料 → 别的企业可看，带水印（内容变了，仍是 PNG）
        $this->postJson('/api/v1/partner/files', ['oss_file_id' => 11, 'scope' => 'PROFILE'], $this->gw(100))->assertSuccessful();
        $other = $this->get('/api/v1/partner/files/11', $this->gw(200));
        $other->assertOk();
        $this->assertNotSame($png, $other->getContent());
        $this->assertStringStartsWith("\x89PNG", $other->getContent());
        // 不能登记别人的文件
        $this->postJson('/api/v1/partner/files', ['oss_file_id' => 11, 'scope' => 'PROFILE'], $this->gw(200))->assertStatus(403);
        // 伙伴被平台冻结 → 主页资料不再对外
        $mid = (int) DB::table('pt_memberships')->value('id');
        $this->lifecycle()->setFlag($mid, 'PLATFORM_FROZEN', true, 't');
        $this->get('/api/v1/partner/files/11', $this->gw(200))->assertStatus(403);

        // HTML 强制下载
        $h = $this->get('/api/v1/partner/files/12', $this->gw(100));
        $h->assertOk();
        $this->assertSame('application/octet-stream', $h->headers->get('Content-Type'));
        $this->assertStringStartsWith('attachment', (string) $h->headers->get('Content-Disposition'));
        // 不存在
        $this->get('/api/v1/partner/files/99', $this->gw(100))->assertStatus(404);
    }

    private function flowInstance(int $companyId, string $snapshot = '{}', string $status = 'running'): int
    {
        return (int) DB::table('pf_instances')->insertGetId([
            'instance_no' => 'PA'.$companyId.mt_rand(1000, 9999), 'company_id' => $companyId, 'applicant_user_id' => 10, 'role_type_code' => 'SW_SP', 'purpose' => 'onboard',
            'flow_code' => 'SW_STD_JOIN', 'flow_version' => 1, 'compiled_snapshot' => $snapshot, 'status' => $status, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_reviewer_reads_only_files_of_own_review_tasks_with_audit(): void
    {
        $this->ossFiles = [21 => [100, 'application/pdf', '%PDF-a'], 22 => [100, 'application/pdf', '%PDF-b'], 23 => [300, 'application/pdf', '%PDF-c']];
        $inst = $this->flowInstance(100);
        $run = (int) DB::table('pf_node_runs')->insertGetId(['instance_id' => $inst, 'node_id' => 'up', 'node_type' => 'upload', 'status' => 'completed', 'actor' => 'E',
            'data' => json_encode(['slots' => ['license' => [['id' => 21, 'name' => 'a.pdf']]]]), 'created_at' => now(), 'updated_at' => now()]);
        $post = (int) DB::table('pf_review_posts')->insertGetId(['code' => 'PARTNER_REVIEW_T', 'name' => '审核岗', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pf_review_post_members')->insert(['post_id' => $post, 'user_id' => 501, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pf_tasks')->insert(['instance_id' => $inst, 'node_run_id' => $run, 'assignee_type' => 'post', 'assignee_id' => $post, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->flowInstance(300); // 别家的申请，与 501 无关

        $reviewer = $this->gw(1, 501, 'member');
        $this->get('/api/v1/partner/files/21', $reviewer)->assertOk();
        $this->assertTrue(DB::table('pt_audit_logs')->where('action', 'file.read')->where('target_id', '21')->where('actor_user_id', 501)->where('reason', 'like', 'REVIEW_TASK:%')->exists());
        // 同企业但不在实例数据里的文件、别家申请的文件、非岗位成员：都 403
        $this->get('/api/v1/partner/files/22', $reviewer)->assertStatus(403);
        $this->get('/api/v1/partner/files/23', $reviewer)->assertStatus(403);
        $this->get('/api/v1/partner/files/21', $this->gw(1, 502, 'member'))->assertStatus(403);
        // 非平台企业的用户即便在岗位里也不行
        DB::table('pf_review_post_members')->insert(['post_id' => $post, 'user_id' => 503, 'created_at' => now(), 'updated_at' => now()]);
        $this->get('/api/v1/partner/files/21', $this->gw(200, 503))->assertStatus(403);
        // 按实例登记的附件也算
        DB::table('pt_files')->insert(['oss_file_id' => 22, 'owner_company_id' => 100, 'scope' => 'PRIVATE', 'ref_type' => 'flow_instance', 'ref_id' => DB::table('pf_instances')->where('id', $inst)->value('instance_no'), 'created_at' => now(), 'updated_at' => now()]);
        $this->get('/api/v1/partner/files/22', $reviewer)->assertOk();
        // 平台管理员读取也留审计
        $this->get('/api/v1/partner/files/23', $this->admin(900))->assertOk();
        $this->assertTrue(DB::table('pt_audit_logs')->where('target_id', '23')->where('reason', 'PLATFORM_ADMIN')->exists());
        // 收紧开关：管理员只能读审核关联 / 已登记文件
        config(['partner.files.admin_any' => false]);
        $this->get('/api/v1/partner/files/23', $this->admin(900))->assertStatus(403);
    }

    public function test_contract_template_downloadable_by_applicant_only(): void
    {
        $this->ossFiles = [31 => [1, 'application/pdf', '%PDF-tpl']];
        DB::table('pf_contract_templates')->insert(['code' => 'CT_SW', 'name' => '服务商协议', 'file_id' => '31', 'status' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        $this->flowInstance(100, json_encode(['nodes' => [['type' => 'sign', 'config' => ['contract_template' => 'CT_SW']]]]));
        $this->flowInstance(200, json_encode(['nodes' => []]));

        $r = $this->get('/api/v1/partner/files/31', $this->gw(100));
        $r->assertOk();
        $this->assertStringStartsWith('attachment', (string) $r->headers->get('Content-Disposition'));
        $this->assertTrue(DB::table('pt_audit_logs')->where('target_id', '31')->where('reason', 'CONTRACT_TEMPLATE:CT_SW')->exists());
        // 流程没引用该模板、没有申请的企业：403
        $this->get('/api/v1/partner/files/31', $this->gw(200))->assertStatus(403);
        $this->get('/api/v1/partner/files/31', $this->gw(400))->assertStatus(403);
        // 模板停用后不再开放
        DB::table('pf_contract_templates')->where('code', 'CT_SW')->update(['status' => 'DISABLED']);
        $this->get('/api/v1/partner/files/31', $this->gw(100))->assertStatus(403);
    }
}
