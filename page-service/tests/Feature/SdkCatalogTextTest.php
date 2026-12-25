<?php

namespace Tests\Feature;

use App\Page\Admin\SdkCatalog;
use Tests\TestCase;

/** SDK 方法说明：去掉开头的空格和冒号时不能把汉字切坏（ltrim 按字节削的老问题） */
class SdkCatalogTextTest extends TestCase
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

    /** @return array<int, string> */
    private function summaries(array $tails): array
    {
        $docs = implode("\n", array_map(static fn (int $i, string $t): string => "- **`sdk.a({$i})`**{$t}", array_keys($tails), $tails));
        $out = (new \ReflectionMethod(SdkCatalog::class, 'methods'))->invoke(app(SdkCatalog::class), $docs);

        return array_column($out, 'summary');
    }

    public function test_summary_keeps_every_character(): void
    {
        $chars = ['一', '最', '需', '退', '检', '位', '完', '上', '下', '型', '项', '：', ...self::hanzi()];
        foreach (['', '：', ' ', ' ：', ': '] as $head) {
            $in = array_map(static fn (string $c): string => $head.$c.'说明'.$c, $chars);
            $want = array_map(static fn (string $c): string => $c === '：' ? '说明：' : $c.'说明'.$c, $chars);
            $this->assertSame($want, $this->summaries($in));
        }
        // 汉字的首字节撞不上「：」，真会切坏的是全角标点开头
        $this->assertSame(['（可选）', '，另见', '！注意'], $this->summaries(['（可选）', '：，另见', ' ！注意']));
        $this->assertSame(['', '', '→ { items }'], $this->summaries(['', '： ', ' → `{ items }`']));
    }

    public function test_component_docs_keep_every_character(): void
    {
        $read = new \ReflectionMethod(SdkCatalog::class, 'componentDocs');
        foreach (["\n", "\r\n"] as $eol) {
            $lines = array_map(static fn (string $c): string => "| `PgA` | {$c}参数{$c} | {$c}插槽{$c} |", self::hanzi());
            foreach (array_chunk($lines, 1) as $i => $one) {
                $c = self::hanzi()[$i] ?? '';
                $this->assertSame(['PgA' => ['props' => $c.'参数'.$c, 'slots' => $c.'插槽'.$c]], $read->invoke(app(SdkCatalog::class), '标题'.$eol.$one[0].$eol));
            }
        }
    }

    public function test_real_docs_are_read_in_full(): void
    {
        $m = (new \ReflectionMethod(SdkCatalog::class, 'methods'))->invoke(app(SdkCatalog::class), (string) file_get_contents(base_path('docs/sdk.md')));
        // 拆行没带 u 时，「关、全、内」这类字节里含 0x85 的字被当成换行，有几条读不出来
        $docs = (string) file_get_contents(base_path('docs/sdk.md'));
        $this->assertCount(preg_match_all('/^(?:- )?\*\*`(?:sdk\.[a-zA-Z]+|useQuery)\([^`]*\)`\*\*/mu', $docs), $m);
        foreach (['sdk.open(target)', 'sdk.fullscreen(on?)'] as $sig) {
            $this->assertContains($sig, array_column($m, 'signature'));
        }
        $components = (new \ReflectionMethod(SdkCatalog::class, 'componentDocs'))->invoke(app(SdkCatalog::class), $docs);
        $this->assertCount(preg_match_all('/^\| *`Pg[A-Za-z0-9]+` *\|/mu', $docs), $components);
        $this->assertArrayHasKey('PgPage', $components);
        $this->assertArrayHasKey('PgCard', $components);
        foreach ($m as $one) {
            $this->assertTrue(mb_check_encoding($one['summary'], 'UTF-8'), $one['signature']);
            $this->assertDoesNotMatchRegularExpression('/^[ ：:]/u', $one['summary']);
        }
    }
}
