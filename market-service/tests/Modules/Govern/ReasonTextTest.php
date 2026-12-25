<?php

namespace Tests\Modules\Govern;

use App\Modules\Catalog\Services\VersionRecall;
use App\Modules\Govern\Services\Disposals;
use App\Modules\Govern\Services\PaidNotInstalled;
use App\Modules\License\Services\Stranded;
use App\Support\Text;
use Illuminate\Support\Facades\DB;

/** 通知里的原因：去掉结尾的「。」时不能把汉字切坏（rtrim 按字节削的老问题） */
final class ReasonTextTest extends GovernCase
{
    private const TAILS = ['一', '最', '需', '退', '检', '位', '完', '上', '下', '型', '项'];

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

    /** @return list<string> 11 个容易坏的字结尾，不带句号和带句号 */
    private static function reasons(): array
    {
        return array_merge(...array_map(static fn (string $c): array => ['商品要重新核'.$c, '商品要重新核'.$c.'。'], self::TAILS));
    }

    private function last(string $event): string
    {
        $c = (string) DB::table('mkt_notifications')->where('event', $event)->orderByDesc('id')->value('content');
        DB::table('mkt_notifications')->where('event', $event)->delete();

        return $c;
    }

    private function line(int $pid): void
    {
        $o = DB::table('mkt_orders')->insertGetId(['order_no' => 'MORT'.$pid, 'company_id' => 5, 'user_id' => 50, 'status' => 'PAID', 'title' => 't', 'pay_cents' => 10000, 'paid_cents' => 10000, 'paid_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        DB::table('mkt_order_lines')->insert(['order_id' => $o, 'order_no' => 'MORT'.$pid, 'line_no' => 1, 'company_id' => 5, 'product_id' => $pid, 'version_id' => DB::table('mkt_products')->where('id', $pid)->value('current_version_id'), 'sku_id' => 1,
            'product_type' => 'APP_SYSTEM', 'title' => 'MKTMGR-商品', 'fulfill_type' => 'INSTALL', 'pay_cents' => 10000, 'status' => 'TO_INSTALL', 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_text_rtrim(): void
    {
        foreach (self::hanzi() as $c) {
            foreach ([$c, $c.'商品', '商品'.$c, $c.'品'.$c] as $s) {
                foreach (['', '。', '。。'] as $end) {
                    $this->assertSame($s, Text::rtrim($s.$end, '。'));
                    $this->assertSame($s, Text::rtrim($s.$end.' ', '。 '));
                }
            }
        }
        foreach ([['', ''], ['。', ''], ['。 。', ''], ['a.', 'a.'], ['。开头', '。开头'], ["坏\xE4", "坏\xE4"], ["坏\xE4。", "坏\xE4。"], ["行尾。\n", "行尾。\n"]] as [$in, $want]) {
            $this->assertSame($want, Text::rtrim($in, '。 '));
        }
        $this->assertSame('a。', Text::rtrim('a。', ''));
    }

    public function test_disposal_reason(): void
    {
        foreach (self::hanzi() as $c) {
            foreach (['', '。', '。 '] as $end) {
                $this->assertStringEndsWith('。说明：'.$c.'商品'.$c.'。', Disposals::why((object) ['reason_code' => 'MALWARE', 'reason' => $c.'商品'.$c.$end]));
            }
        }
        $this->assertStringEndsWith('。说明：。', Disposals::why((object) ['reason_code' => 'MALWARE', 'reason' => null]));
    }

    public function test_emergency_pause(): void
    {
        foreach (self::reasons() as $r) {
            $pid = $this->goods();
            $this->postJson(self::A."product-board/{$pid}/emergency-pause", ['reason_code' => 'MALWARE', 'reason' => $r, 'follow_action' => 'PRODUCT_OFF_SHELF', 'level' => 'SEVERE'], $this->admin())->assertOk();
            $all = DB::table('mkt_notifications')->where('event', 'govern.product.emergency')->pluck('content')->all();
            $this->assertCount(2, $all);
            foreach ($all as $c) {
                $this->assertStringContainsString('。说明：'.mb_substr($r, 0, 7).'。', $c);
                $this->assertStringNotContainsString('。。', $c);
                $this->assertNotFalse(json_encode($c));
            }
            $this->last('govern.product.emergency');
        }
    }

    public function test_appeal_reply(): void
    {
        foreach (self::reasons() as $r) {
            $pid = $this->goods();
            $this->done($pid, 'PRODUCT_OFF_SHELF');
            $h = (int) $this->hold($pid, 'OFF')->id;
            $a = (int) $this->postJson(self::P."holds/{$h}/appeals", ['kind' => 'APPEAL', 'content' => '我们有原创证明，请重新核对'], $this->gw(70))->assertOk()->json('data.id');
            $this->postJson(self::A."product-appeals/{$a}/reject", ['reply' => $r], $this->admin(902))->assertOk();
            $this->assertSame('平台答复：'.mb_substr($r, 0, 7).'。平台限制继续有效。', $this->last('govern.appeal.closed'));
        }
    }

    public function test_delete_notice_to_buyers(): void
    {
        $pid = $this->goods();
        $this->line($pid);
        $p = $this->row('mkt_products', $pid);
        $due = now()->addDays(7)->format('Y-m-d H:i:s');
        $id = 0;
        foreach (self::hanzi() as $c) {
            foreach (['', '。'] as $end) {
                $rv = (object) ['id' => ++$id, 'reason_code' => 'MALWARE', 'payload' => json_encode(['public_reason' => $c.'商品'.$c.$end])];
                $this->assertSame(1, app(PaidNotInstalled::class)->warn($p, $rv, $due));
                $this->assertStringStartsWith('原因：'.$c.'商品'.$c.'。您已付款', $this->last('govern.product.delete_notice'));
            }
        }
    }

    public function test_cannot_install_notice_to_buyers(): void
    {
        $pid = $this->goods();
        $this->line($pid);
        DB::table('mkt_product_versions')->where('product_id', $pid)->update(['review_status' => 'YANKED']);
        DB::table('mkt_products')->where('id', $pid)->update(['current_version_id' => null]);
        foreach (self::hanzi() as $c) {
            foreach (['', '。'] as $end) {
                $this->assertSame(1, app(Stranded::class)->tell($pid, $c.'商品'.$c.$end));
                $this->assertStringStartsWith('原因：'.$c.'商品'.$c.'。您已付款', $this->last('market.install.unavailable'));
            }
        }
    }

    public function test_recall_notice(): void
    {
        $pid = $this->goods();
        $v = $this->row('mkt_product_versions', (int) $this->row('mkt_products', $pid)->current_version_id);
        DB::table('lic_installations')->insert(['installation_id' => 'rt1', 'license_id' => 1, 'company_id' => 5, 'product_id' => $pid, 'version_id' => $v->id, 'state' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
        $tell = new \ReflectionMethod(VersionRecall::class, 'tellCompanies');
        foreach (self::hanzi() as $c) {
            foreach (['', '。'] as $end) {
                $this->assertSame(1, $tell->invoke(app(VersionRecall::class), $pid, $v, $c.'商品'.$c.$end));
                $this->assertStringStartsWith('原因：'.$c.'商品'.$c.'。已经装好的', $this->last('govern.version.recalled'));
            }
        }
        // 从处理单走一遍
        foreach (['需要下架重检', '需要下架重检。'] as $r) {
            $pid = $this->goods();
            $vid = (int) $this->row('mkt_products', $pid)->current_version_id;
            DB::table('lic_installations')->insert(['installation_id' => 'rt'.$pid, 'license_id' => 1, 'company_id' => 5, 'product_id' => $pid, 'version_id' => $vid, 'state' => 'ACTIVE', 'created_at' => now(), 'updated_at' => now()]);
            $this->done($pid, 'PRODUCT_RECALL', ['version_id' => $vid, 'public_reason' => $r]);
            $this->assertStringStartsWith('原因：需要下架重检。已经装好的', $this->last('govern.version.recalled'));
        }
    }
}
