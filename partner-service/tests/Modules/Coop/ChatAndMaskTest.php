<?php

namespace Tests\Modules\Coop;

use App\Modules\Coop\Services\ChatService;
use App\Modules\Coop\Services\CoopService;
use App\Modules\Coop\Support\Mask;
use App\Modules\Coop\Support\Sensitive;
use Illuminate\Support\Facades\DB;

/** 脱敏与对话：合作前联系方式打码、合作后不打码只留痕、泄露计数事件、跨方不可读 */
final class ChatAndMaskTest extends CoopTestCase
{
    public function test_mask_helpers(): void
    {
        $this->assertSame('杭州**制造有限公司', Mask::companyName('杭州某某精密制造有限公司'));
        $this->assertSame('某**', Mask::companyName('某某公司'));
        $this->assertSame('138****0000', Mask::mobile('13800000000'));
        foreach (['电话 138 1234 5678', '微信：abc_12345', 'vx abc12345', 'QQ 123456789', '邮箱 a.b@example.com', '座机 0571-88886666', '官网 www.example.com'] as $s) {
            [$out, $masked] = Sensitive::mask($s);
            $this->assertTrue($masked, $s);
            $this->assertStringContainsString(Sensitive::MASK, $out, $s);
        }
        [$out, $masked] = Sensitive::mask('我们有 200 台设备，预算 5 万');
        $this->assertFalse($masked);
        $this->assertSame('我们有 200 台设备，预算 5 万', $out);
    }

    public function test_contact_masked_before_cooperation_and_kept_after(): void
    {
        $this->partner(1);
        $id = $this->demand([1])['cooperations'][0]['cooperation_id'];
        $conv = (int) DB::table('pd_conversations')->where('type', 'cooperation')->where('ref_id', $id)->value('id');
        $chat = app(ChatService::class);
        $chat->send($this->companyCtx(), $conv, ['body' => '您好，方便聊聊吗']);
        $r = $chat->send($this->partnerCtx(1), $conv, ['body' => '可以，加我微信 abc_12345 详聊']);
        $this->assertTrue($r['masked']);
        $stored = DB::table('pd_messages')->find($r['id']);
        $this->assertStringNotContainsString('abc_12345', (string) $stored->body);
        $this->assertCount(1, $this->events->of('chat.first_replied'));

        app(CoopService::class)->partnerRespond($this->partnerCtx(1), $id, 'accept', []);
        $r2 = $chat->send($this->partnerCtx(1), $conv, ['body' => '我的电话 13912345678']);
        $this->assertFalse($r2['masked']);
        $this->assertStringContainsString('13912345678', (string) DB::table('pd_messages')->find($r2['id'])->body);
    }

    public function test_leak_event_every_three_masked_messages(): void
    {
        $this->partner(1);
        $id = $this->demand([1])['cooperations'][0]['cooperation_id'];
        $conv = (int) DB::table('pd_conversations')->where('type', 'cooperation')->where('ref_id', $id)->value('id');
        $chat = app(ChatService::class);
        foreach (range(1, 3) as $i) {
            $chat->send($this->companyCtx(), $conv, ['body' => '第 '.$i.' 个问题']);
            $chat->send($this->partnerCtx(1), $conv, ['body' => '电话 1391234567'.$i]);
        }
        $this->assertCount(1, $this->events->of('chat.contact_leak_suspected'));
    }

    public function test_outsider_cannot_read_conversation(): void
    {
        $this->partner(1);
        $this->partner(2);
        $id = $this->demand([1])['cooperations'][0]['cooperation_id'];
        $conv = (int) DB::table('pd_conversations')->where('type', 'cooperation')->where('ref_id', $id)->value('id');
        $this->expectCoop('NOT_FOUND', fn () => app(ChatService::class)->messages($this->partnerCtx(2), $conv, []), 404);
        $this->expectCoop('NOT_FOUND', fn () => app(ChatService::class)->messages($this->companyCtx(999), $conv, []), 404);
    }

    public function test_partner_profile_contact_blocked(): void
    {
        $this->expectCoop('VALIDATION_FAILED', fn () => Sensitive::assertClean(['intro' => '欢迎来电 13800001111']), 422);
        Sensitive::assertClean(['intro' => '专注制造业数字化十年']);
        $this->assertTrue(true);
    }
}
