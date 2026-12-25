<?php

namespace Tests\Modules\Govern;

use App\Modules\Listing\Services\Listings;
use Illuminate\Support\Facades\DB;
use Tests\Modules\Listing\MbFakes;
use Tests\TestCase;

/** 契约 61 §13.2：伙伴编辑页把截图存成 {screenshots:[…]}，以前按一维列表数，会数成 1 张 */
final class ScreenshotsTest extends TestCase
{
    use MbFakes;

    public function test_both_formats_count(): void
    {
        $this->fakeUpstreams();
        $this->partner(70, 7);
        $pid = $this->draftProduct(70);
        $shots = static fn (int $n) => array_map(static fn ($i) => "s{$i}.png", range(1, $n));
        $check = function (mixed $media) use ($pid): array {
            $this->putJson("/api/v1/market/partner/products/{$pid}", ['media' => $media], $this->gw(70, 10, 'admin'))->assertOk();
            $p = app(\App\Modules\Catalog\Services\Catalog::class)->product($pid);

            return array_values(array_filter(array_column(app(Listings::class)->readiness($p, $this->sellers[70]), 'field'), fn ($f) => $f === 'media'));
        };
        $this->assertSame([], $check($shots(3)));
        $this->assertSame(['media'], $check($shots(2)));
        $this->assertSame(['media'], $check(['screenshots' => $shots(2)]));
        $this->assertSame(['media'], $check(['screenshots' => $shots(11)]));
        $this->assertSame(['media'], $check(['screenshots' => []]));
        $this->assertSame(['media'], $check(['screenshots' => array_merge($shots(2), [['type' => 'video', 'url' => 'v.mp4']])]));
        $this->assertSame([], $check(['screenshots' => array_map(fn ($u) => ['url' => $u], $shots(3)), 'video' => 'v.mp4']));
        $this->assertSame([], $check(['screenshots' => $shots(3)]));
        $this->assertSame(['screenshots' => $shots(3)], json_decode(DB::table('mkt_products')->where('id', $pid)->value('media'), true)); // 不改已有数据
    }
}
