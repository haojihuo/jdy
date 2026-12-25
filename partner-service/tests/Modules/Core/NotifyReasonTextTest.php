<?php

namespace Tests\Modules\Core;

use App\Modules\Core\Services\NotifyDefaults;

/** 通知里的原因：去掉结尾的「。」时不能把汉字切坏（rtrim 按字节削的老问题） */
class NotifyReasonTextTest extends CoreTestCase
{
    /** GB2312 一级常用汉字，3755 个 */
    private static function hanzi(): array
    {
        $out = [];
        for ($r = 0xB0; $r <= 0xD7; $r++) {
            for ($c = 0xA1; $c <= 0xFE; $c++) {
                $ch = @iconv('GB2312', 'UTF-8', chr($r).chr($c));
                $ch === false || $ch === '' || $out[] = $ch;
            }
        }

        return $out;
    }

    public function test_hanzi_list_is_complete(): void
    {
        $this->assertCount(3755, array_unique(self::hanzi()));
    }

    private static function review(string $reason): string
    {
        return NotifyDefaults::text('coop.profile_review_result', ['result' => 'rejected', 'reasons' => [$reason]])[1];
    }

    public function test_reason_keeps_every_character(): void
    {
        foreach (['一', '最', '需', '退', '检', '位', '完', '上', '下', '型', '项', ...self::hanzi()] as $c) {
            foreach (['', '。', '。。'] as $end) {
                $this->assertSame('你的伙伴主页未通过审核。原因：'.$c.'资料'.$c.'。请修改后重新提交。', self::review($c.'资料'.$c.$end));
            }
        }
        $down = NotifyDefaults::text('coop.directory_status_changed', ['listed' => false, 'reasons' => ['资料不全。', '证书要重检']])[1];
        $this->assertSame('你的企业暂时不在服务商名录中展示。原因：资料不全。；证书要重检。', $down);
    }

    public function test_empty_and_broken_input(): void
    {
        $this->assertSame('你的伙伴主页未通过审核。请修改后重新提交。', self::review(''));
        $this->assertSame("你的伙伴主页未通过审核。原因：坏\xE4。请修改后重新提交。", self::review("坏\xE4"));
    }
}
