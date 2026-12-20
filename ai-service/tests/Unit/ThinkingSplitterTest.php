<?php

namespace Tests\Unit;

use App\Infrastructure\DeepSeek\ThinkingSplitter;
use PHPUnit\Framework\TestCase;

class ThinkingSplitterTest extends TestCase
{
    /** @var array<int, string> */
    private array $thinking = [];

    /** @var array<int, string> */
    private array $json = [];

    private function make(): ThinkingSplitter
    {
        $this->thinking = [];
        $this->json = [];

        return new ThinkingSplitter(
            function (string $t): void {
                $this->thinking[] = $t;
            },
            function (string $t): void {
                $this->json[] = $t;
            },
        );
    }

    private function feed(ThinkingSplitter $splitter, string $content, int $size): void
    {
        foreach (mb_str_split($content, $size) as $piece) {
            $splitter->push($piece);
        }

        $splitter->finish();
    }

    public function test_splits_leading_thinking_from_rest_of_json_at_any_chunk_size(): void
    {
        $content = '{"thinking": "用户要做安评机构的 CRM，\n我需要先问\"服务对象\"。", "app": {"name": "安评系统"}, "n": 1}';

        foreach ([1, 3, 7, 50, 1000] as $size) {
            $splitter = $this->make();
            $this->feed($splitter, $content, $size);

            $this->assertSame("用户要做安评机构的 CRM，\n我需要先问\"服务对象\"。", implode('', $this->thinking), "chunk={$size}");
            $this->assertSame($splitter->thinking(), implode('', $this->thinking));

            $rest = implode('', $this->json);
            $this->assertSame('{"app": {"name": "安评系统"}, "n": 1}', $rest, "chunk={$size}");
            $this->assertSame(['app' => ['name' => '安评系统'], 'n' => 1], json_decode($rest, true));
            $this->assertSame($content, $splitter->raw());
        }
    }

    public function test_decodes_unicode_escapes_spanning_chunks(): void
    {
        $content = '{"thinking":"\u7528\u6237\\\\ok\u00e9","x":true}';

        foreach ([1, 2, 4, 9] as $size) {
            $splitter = $this->make();
            $this->feed($splitter, $content, $size);

            $this->assertSame('用户\\oké', implode('', $this->thinking), "chunk={$size}");
            $this->assertSame(['x' => true], json_decode(implode('', $this->json), true));
        }
    }

    public function test_without_thinking_key_everything_is_json(): void
    {
        $content = '{"app": {"name": "x"}, "thinking": "后面的不算"}';

        $splitter = $this->make();
        $this->feed($splitter, $content, 4);

        $this->assertSame([], $this->thinking);
        $this->assertFalse($splitter->hadThinking());
        $this->assertSame($content, implode('', $this->json));
    }

    public function test_tolerates_leading_whitespace_and_pretty_printing(): void
    {
        $content = "  \n{\n  \"thinking\" : \"想一想\",\n  \"a\": 1\n}";

        $splitter = $this->make();
        $this->feed($splitter, $content, 2);

        $this->assertSame('想一想', implode('', $this->thinking));
        $this->assertSame(['a' => 1], json_decode(implode('', $this->json), true));
    }

    public function test_incomplete_head_is_flushed_as_json_on_finish(): void
    {
        $splitter = $this->make();
        $splitter->push('{"thin');
        $this->assertSame([], $this->json, '还没判定出来之前不该放行');
        $splitter->finish();

        $this->assertSame('{"thin', implode('', $this->json));
        $this->assertSame([], $this->thinking);
    }
}
