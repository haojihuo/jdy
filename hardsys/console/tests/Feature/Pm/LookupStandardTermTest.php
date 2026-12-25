<?php

namespace Tests\Feature\Pm;

use App\Models\HsPmSession;
use App\Models\HsResearchCard;
use App\Pm\Agent\PmTools;
use App\Pm\Research\QueryScrubber;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** 查法规时去掉书名号：只去书名号，不能把首尾汉字切掉半个 */
class LookupStandardTermTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: string}> */
    public static function names(): array
    {
        $out = [
            '书名号去掉' => ['《安全生产法》', '安全生产法'],
            '没有书名号' => ['安全生产法', '安全生产法'],
            '多层书名号' => ['《《安全生产法》》', '安全生产法'],
            '中间的书名号留着' => ['关于《安全生产法》的说明', '关于《安全生产法》的说明'],
        ];
        // 这些字的字节和书名号的字节相同，按字节削会被切坏
        foreach (['上', '下', '需', '退', '检', '位', '完', '型'] as $c) {
            $out["结尾是{$c}"] = ["设备{$c}", "设备{$c}"];
            $out["结尾是{$c}，带书名号"] = ["《设备{$c}》", "设备{$c}"];
            $out["开头是{$c}，带书名号"] = ["《{$c}设备》", "{$c}设备"];
        }

        return $out;
    }

    private function lookup(string $input, string $expected): array
    {
        Http::preventStrayRequests();
        $s = HsPmSession::query()->create(['system_id' => 1, 'company_id' => 1, 'status' => 'thinking', 'phase' => 'requirements', 'brief' => 'x', 'stats' => [], 'budget' => [], 'started_at' => now()]);
        // 已有查好的卡：名字对得上就直接用，不会去联网
        HsResearchCard::query()->create(['session_id' => $s->id, 'term' => $expected, 'kind' => 'regulation', 'status' => 'done', 'questions' => [], 'findings' => []]);
        $out = app(PmTools::class)->call($s, 'lookup_standard', ['no' => $input], new QueryScrubber);

        return [$out, HsResearchCard::query()->pluck('term')->all()];
    }

    #[DataProvider('names')]
    public function test_only_book_marks_are_removed(string $input, string $expected): void
    {
        [$out, $terms] = $this->lookup($input, $expected);
        $this->assertSame([$expected], $terms, '应该用上已有的卡，不另建');
        $term = json_decode($out, true)['term'] ?? null;
        $this->assertSame($expected, $term);
        $this->assertTrue(mb_check_encoding($term, 'UTF-8'));
    }

    public function test_empty_input(): void
    {
        [$out] = $this->lookup('', '占位');
        $this->assertSame('标准号为空', json_decode($out, true)['error']);
    }

    public function test_broken_encoding_is_kept_as_is(): void
    {
        [, $terms] = $this->lookup("设备\xE4\xB8", "设备\xE4\xB8");
        $this->assertSame(["设备\xE4\xB8"], $terms);
    }
}
