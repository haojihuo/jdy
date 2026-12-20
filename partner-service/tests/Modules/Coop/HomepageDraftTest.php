<?php

namespace Tests\Modules\Coop;

use App\Modules\Coop\Services\DirectoryService;
use App\Modules\Coop\Services\HomepageDraftService;
use App\Modules\Coop\Services\ProfileService;
use App\Modules\Core\Events\PartnerEvents;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** 入驻流程「生成主页草稿」：预填、幂等、提醒，以及补全并过审后真的进名录 */
final class HomepageDraftTest extends CoopTestCase
{
    private const SID = 70;

    private function application(array $values): string
    {
        Schema::disableForeignKeyConstraints();
        $no = 'PATEST'.self::SID;
        $id = $this->insertRow('pf_instances', ['instance_no' => $no, 'subject_id' => self::SID, 'company_id' => 1070, 'status' => 'running']);
        $this->insertRow('pf_node_runs', ['instance_id' => $id, 'node_id' => 'profile', 'node_type' => 'form', 'status' => 'completed',
            'data' => json_encode(['values' => $values], JSON_UNESCAPED_UNICODE)]);

        return $no;
    }

    /** 只关心几列，其余 NOT NULL 且没默认值的列填占位 */
    private function insertRow(string $table, array $row): int
    {
        foreach (Schema::getColumns($table) as $c) {
            if (! array_key_exists($c['name'], $row) && ! $c['nullable'] && $c['default'] === null && ! $c['auto_increment']) {
                $row[$c['name']] = str_contains($c['type_name'], 'int') ? 1 : (str_contains($c['type_name'], 'date') ? now() : '{}');
            }
        }

        return (int) DB::table($table)->insertGetId($row);
    }

    private function fire(string $no, string $uid = 'u1'): void
    {
        PartnerEvents::emit('flow.action.homepage_draft', ['instance_no' => $no, 'subject_id' => self::SID, 'company_id' => 1070, 'applicant_user_id' => 10701], $uid);
    }

    public function test_event_prefills_draft_and_reminds(): void
    {
        $this->partner(self::SID, null, ['CAP_DIRECTORY'], false);
        $no = $this->application(['industries' => ['制造业', '商贸零售'], 'regions' => '天津市、北京市', 'team_size' => 30, 'promotion_plan' => '内部计划', 'cases' => '智巡<b>平台']);
        $this->fire($no);

        $v = DB::table('pd_profile_versions')->where('subject_id', self::SID)->get();
        $this->assertCount(1, $v);
        $this->assertSame('draft', $v[0]->status);
        $this->assertStringContainsString('制造业', $v[0]->intro);
        $this->assertStringContainsString('智巡', $v[0]->intro);
        $this->assertStringNotContainsString('<', $v[0]->intro);
        $this->assertStringNotContainsString('内部计划', $v[0]->intro);
        $p = DB::table('pd_profiles')->where('subject_id', self::SID)->first();
        $this->assertSame(['manufacturing', 'retail'], json_decode($p->industries_json, true));
        $this->assertEqualsCanonicalizing(['120000', '110000'], json_decode($p->regions_json, true));
        $this->assertArrayHasKey(HomepageDraftService::todoKey(self::SID), $this->notify->todos);
        $this->assertContains('coop.homepage_draft_ready', array_column($this->notify->sent, 'event'));

        $this->fire($no, 'u2');
        $this->assertSame(1, DB::table('pd_profile_versions')->where('subject_id', self::SID)->count());
    }

    public function test_contact_info_in_application_still_leaves_usable_draft(): void
    {
        $this->partner(self::SID, null, ['CAP_DIRECTORY'], false);
        $this->fire($this->application(['industries' => ['制造业'], 'regions' => '天津', 'cases' => '联系 13812345678']));
        $v = DB::table('pd_profile_versions')->where('subject_id', self::SID)->first();
        $this->assertNotNull($v);
        $this->assertStringNotContainsString('13812345678', (string) $v->intro);
    }

    public function test_listed_only_after_completed_and_approved(): void
    {
        $this->partner(self::SID, null, ['CAP_DIRECTORY'], false);
        $this->partners->ent[self::SID]['p_directory_listed'] = true;
        $this->fire($this->application(['industries' => ['制造业'], 'regions' => '天津', 'cases' => '智巡']));
        $this->assertFalse(app(DirectoryService::class)->recompute(self::SID)['listed']);

        $ps = app(ProfileService::class);
        $ps->saveFree(self::SID, ['tags' => ['form_build']]);
        $ps->saveDraft(self::SID, ['brand_name' => '津点云', 'logo_file_id' => '1', 'intro' => '做系统搭建',
            'qualifications' => [['type_code' => 'business_license', 'name' => '营业执照', 'file_ids' => ['2']]]], 10701);
        $ps->submit(self::SID, 10701);
        $this->assertArrayNotHasKey(HomepageDraftService::todoKey(self::SID), $this->notify->todos);
        $ps->review((int) DB::table('pd_profile_versions')->where('subject_id', self::SID)->value('id'), true, [], 1);
        $r = app(DirectoryService::class)->recompute(self::SID);
        $this->assertTrue($r['listed'], json_encode($r['reasons'], JSON_UNESCAPED_UNICODE));
        $this->assertContains('津点云', array_column(app(DirectoryService::class)->search([], 1070)['items'], 'name'));
    }

    /** 简介直接显示在名录、主页和审核页：原来的正则拦不住 <img/onerror=…>（S05-03） */
    public function test_intro_keeps_layout_and_drops_scripts(): void
    {
        $ps = app(ProfileService::class);
        $save = fn (string $intro): string => (string) $ps->saveDraft(self::SID, ['brand_name' => '津点云', 'intro' => $intro], 1)['draft']['intro'];
        $good = '<p style="text-align: center;">做<strong>系统</strong></p><ul><li>一</li></ul><img src="https://a.example/1.png" alt="图">';
        $this->assertSame($good, $save($good));
        $this->assertSame('<p>做</p><img src="x">', $save('<p>做</p><img/onerror=alert(1) src=x>'));
        $this->assertSame('<p>a</p>b', $save('<p onclick="alert(1)">a</p><a href="javascript:alert(1)">b</a><script>alert(1)</script>'));
    }
}
