<?php

namespace Tests\Modules\Score;

use App\Modules\Score\Services\Rules;
use App\Modules\Score\Services\Settings;
use Illuminate\Support\Facades\DB;

/** 影子期不处罚；AUTO / CONFIRM / NOTIFY_ONLY 三种模式；清退两人确认 */
class PenaltyModesTest extends ScoreTestCase
{
    private function fireRestrict(int $mid): ?object
    {
        $rules = app(Rules::class);

        return $rules->fire($rules->get('SCORE_RESTRICT'), $this->subjectId($mid), $mid, 'D 档 30 天');
    }

    public function test_seeded_rules_are_all_confirm(): void
    {
        $this->assertSame(['CONFIRM'], DB::table('ps_penalty_rules')->distinct()->pluck('mode')->all());
        $this->assertTrue(app(Settings::class)->inShadow());
        $this->assertSame(90, (int) app(Settings::class)->get('shadow_days'));
    }

    public function test_shadow_period_records_but_never_punishes(): void
    {
        $mid = $this->activeMembership(2101);
        DB::table('ps_penalty_rules')->where('code', 'SCORE_RESTRICT')->update(['mode' => 'AUTO']);
        $s = $this->fireRestrict($mid);
        $this->assertSame('SHADOW', $s->status);
        $this->assertNotContains('OUTREACH_BLOCKED', $this->flags($mid));
        // 影子期内平台也不能确认执行
        $this->postJson('/api/v1/partner/admin/score/suggestions/'.$s->id.'/confirm', [], $this->admin())->assertStatus(409);
        $this->assertNotContains('OUTREACH_BLOCKED', $this->flags($mid));
        // 影子期结束后同一规则可再次触发（旧影子记录让位）
        $this->endShadow();
        $this->assertSame('EXECUTED', $this->fireRestrict($mid)->status);
    }

    public function test_auto_mode_executes(): void
    {
        $this->endShadow();
        $mid = $this->activeMembership(2102);
        DB::table('ps_penalty_rules')->where('code', 'SCORE_RESTRICT')->update(['mode' => 'AUTO']);
        $this->assertSame('EXECUTED', $this->fireRestrict($mid)->status);
        $this->assertContains('OUTREACH_BLOCKED', $this->flags($mid));
    }

    public function test_confirm_mode_creates_todo_then_admin_confirms(): void
    {
        $this->endShadow();
        $mid = $this->activeMembership(2103);
        $s = $this->fireRestrict($mid);
        $this->assertSame('OPEN', $s->status);
        $this->assertNotContains('OUTREACH_BLOCKED', $this->flags($mid));
        $this->assertNull($this->fireRestrict($mid), '同一身份同一规则不重复建议');
        $this->postJson('/api/v1/partner/admin/score/suggestions/'.$s->id.'/confirm', [], $this->gw(5000, 10, 'super_admin'))->assertStatus(403);
        $this->ok($this->postJson('/api/v1/partner/admin/score/suggestions/'.$s->id.'/confirm', ['note' => 'ok'], $this->admin()));
        $this->assertContains('OUTREACH_BLOCKED', $this->flags($mid));
        $this->postJson('/api/v1/partner/admin/score/suggestions/'.$s->id.'/confirm', [], $this->admin())->assertStatus(409);
    }

    public function test_notify_only_never_executes(): void
    {
        $this->endShadow();
        $mid = $this->activeMembership(2104);
        $this->ok($this->putJson('/api/v1/partner/admin/score/penalty-rules/SCORE_RESTRICT', ['mode' => 'NOTIFY_ONLY'], $this->admin()));
        $this->putJson('/api/v1/partner/admin/score/penalty-rules/SCORE_RESTRICT', ['mode' => 'WHATEVER'], $this->admin())->assertStatus(422);
        $this->assertSame('NOTIFIED', $this->fireRestrict($mid)->status);
        $this->assertNotContains('OUTREACH_BLOCKED', $this->flags($mid));
    }

    public function test_force_exit_needs_two_people(): void
    {
        $this->endShadow();
        $mid = $this->activeMembership(2105);
        $rules = app(Rules::class);
        $s = $rules->fire($rules->get('SCORE_EXPEL_REVIEW'), $this->subjectId($mid), $mid, '< 40');
        $this->assertSame('CONFIRMED', $this->ok($this->postJson('/api/v1/partner/admin/score/suggestions/'.$s->id.'/confirm', [], $this->admin(901)))['status']);
        $this->postJson('/api/v1/partner/admin/score/suggestions/'.$s->id.'/confirm', [], $this->admin(901))->assertStatus(409)->assertJsonPath('code', 'DUAL_REVIEW_REQUIRED');
        $this->ok($this->postJson('/api/v1/partner/admin/score/suggestions/'.$s->id.'/confirm', [], $this->admin(902)));
        $this->assertContains(DB::table('pt_memberships')->where('id', $mid)->value('status'), ['EXITING', 'EXITED']);
    }
}
