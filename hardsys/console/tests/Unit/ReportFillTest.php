<?php

namespace Tests\Unit;

use App\Pm\Research\ReportWriter;
use Tests\TestCase;

class ReportFillTest extends TestCase
{
    public function test_fill_from_cards_maps_claims_to_clauses_and_matrix(): void
    {
        $w = app(ReportWriter::class);
        $std = (object) ['term' => 'GB/T 33000-2016', 'kind' => 'standard', 'findings' => [
            ['claim' => '5.5.2 要求隐患分级 → 隐患等级字段', 'source_ids' => [3]],
        ]];
        $comp = (object) ['term' => '简道云安全管理', 'kind' => 'competitor', 'findings' => [
            ['claim' => '移动端随手拍上报', 'source_ids' => [7]],
        ]];
        $index = [
            3 => ['ref' => 'S1', 'url' => 'https://openstd.samr.gov.cn/x', 'title' => '国标', 'grade' => 'official', 'content' => null],
            7 => ['ref' => 'S2', 'url' => 'https://www.jiandaoyun.com/s', 'title' => '简道云', 'grade' => 'vendor', 'content' => null],
        ];
        $d = $w->fillFromCards([], [$std, $comp], $index);
        $this->assertSame('GB/T 33000-2016', $d['standards'][0]['term']);
        $this->assertSame('隐患等级字段', $d['standards'][0]['clauses'][0]['feature']);
        $this->assertSame(['S1'], $d['standards'][0]['clauses'][0]['cites']);
        $this->assertSame('简道云安全管理', $d['competitors'][0]['name']);
        $this->assertContains('移动端随手拍上报', $d['matrix']['features']);
        $this->assertSame('https://openstd.samr.gov.cn/x', collect($d['sources'])->firstWhere('ref', 'S1')['url']);
        $this->assertSame('A-01', $d['adopt'][0]['id']);

        $comps = $w->withUrls($d['competitors'], $index);
        $this->assertSame('https://www.jiandaoyun.com/s', $comps[0]['url'], '竞品没给 URL 时取第一条功能引用的来源 URL');
        $keep = $w->withUrls([['name' => 'X', 'url' => 'https://x.example', 'features' => []]], $index);
        $this->assertSame('https://x.example', $keep[0]['url']);
    }
}
