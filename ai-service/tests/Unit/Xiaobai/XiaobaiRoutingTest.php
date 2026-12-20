<?php

namespace Tests\Unit\Xiaobai;

use App\Domain\Generation\Chat\Intent;
use App\Domain\Generation\Chat\IntentRouter;
use App\Domain\Generation\SessionService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 小白提问测试集（product/cube-ai-design/小白提问测试集.json，99 句）· 规则层。
 *
 * 不调模型，直接看 IntentRouter::byRules 把每句话送到哪：直接改、先猜再确认、反问、出方案、当提问、当数据。
 * 前提和测试集一致：用户没有点选任何东西；除进销存外系统都没发布。
 * 每句的「理想去向」写在 tests/Fixtures/xiaobai/cases.json 的 ideal 里，可接受多种时都列出。
 *
 * 跑完在 STDERR 打一张统计表（一轮处理 / 猜后确认 / 反问 / 绕去出方案 / 走偏），用来和改之前对比。
 */
class XiaobaiRoutingTest extends TestCase
{
    /** 「还是不对」「不好用」这类话在测试集里接在门店巡检整改的几轮修改之后 */
    private const S10_HISTORY = "用户：拍照那个要必须拍\nAI：好，整改单的「整改照片」以后不拍就交不了。";

    /** @var array<string, array{outcome: string, ok: bool, kind: string, reply: string}> */
    private static array $seen = [];

    public static function cases(): array
    {
        $data = json_decode((string) file_get_contents(__DIR__.'/../../Fixtures/xiaobai/cases.json'), true);
        $out = [];

        foreach ($data['cases'] as $case) {
            $out[$case['id'].' '.$case['text']] = [$case];
        }

        return $out;
    }

    /** 把规则的结论翻成测试集的去向 */
    public static function outcome(Intent $intent): string
    {
        return match ($intent->kind) {
            Intent::QUICK_EDIT => 'edit',
            Intent::PROPOSAL => 'proposal',
            Intent::QUESTION, 'ack' => 'question',
            Intent::DATA, Intent::RULE, Intent::MEMORY => 'data',
            // 反问里出现技术词、或者让用户去右边点，是「反问」；先猜一个、带推荐改法的，是「先猜再确认」
            default => self::technicalAsk($intent->reply) ? 'ask' : 'confirm',
        };
    }

    public static function technicalAsk(string $reply): bool
    {
        return $reply === '' || preg_match('/右边|点一下|表单|字段|控件|下拉|哪张|哪个字段|说得具体|具体一点/u', $reply) === 1;
    }

    public static function context(array $case): array
    {
        $columns = implode("\n", array_map(static fn (string $f): string => '- '.$f.' [form]', $case['forms']));

        return [
            'instruction' => $case['text'],
            'selection' => [],
            'selection_text' => '',
            'columns_text' => $columns,
            'history_text' => $case['scenario'] === 'S10' ? self::S10_HISTORY : '',
            'published' => (bool) $case['published'],
            'known_names' => $case['known_names'],
        ];
    }

    #[DataProvider('cases')]
    public function test_each_saying_goes_where_a_consultant_would_take_it(array $case): void
    {
        $router = new IntentRouter(new FakeDeepSeekClient, $this->createMock(SessionService::class));
        $intent = $router->byRules(self::context($case));
        $outcome = self::outcome($intent);
        $ok = in_array($outcome, $case['ideal'], true);

        self::$seen[$case['id']] = ['outcome' => $outcome, 'ok' => $ok, 'kind' => $intent->kind, 'reply' => $intent->reply, 'confidence' => $intent->confidence, 'reason' => $intent->reason];

        $this->assertTrue($ok, sprintf('%s「%s」规则判成 %s（%s，%.2f），理想是 %s。回复：%s', $case['id'], $case['text'], $intent->kind, $intent->reason, $intent->confidence, implode('/', $case['ideal']), $intent->reply));

        if ($outcome === 'confirm') {
            // 先猜再确认：不问控件名、字段名，也不让用户去右边点
            $this->assertDoesNotMatchRegularExpression('/右边|控件|字段/u', $intent->reply, $case['id']);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$seen === []) {
            return;
        }

        $count = ['一轮处理（直接改 / 答对）' => 0, '先猜再确认' => 0, '反问' => 0, '绕去出方案' => 0, '走偏（当提问 / 当数据 / 不该改的去改）' => 0];
        $kinds = [];
        $skip = 0;

        foreach (self::$seen as $row) {
            $kinds[$row['kind']] = ($kinds[$row['kind']] ?? 0) + 1;
            $skip += $row['confidence'] >= 0.9 ? 1 : 0;

            match (true) {
                $row['outcome'] === 'ask' => $count['反问']++,
                $row['ok'] && $row['outcome'] === 'confirm' => $count['先猜再确认']++,
                $row['ok'] => $count['一轮处理（直接改 / 答对）']++,
                $row['outcome'] === 'proposal' => $count['绕去出方案']++,
                default => $count['走偏（当提问 / 当数据 / 不该改的去改）']++,
            };
        }

        $lines = ['', '== 小白提问测试集 · 规则层（'.count(self::$seen).' 句，未点选、未调模型）=='];

        foreach ($count as $label => $n) {
            $lines[] = sprintf('  %-28s %d', $label, $n);
        }
        ksort($kinds);
        $lines[] = '  规则判成：'.implode('，', array_map(static fn (string $k, int $n): string => "{$k} {$n}", array_keys($kinds), $kinds));
        $lines[] = '  规则把握 ≥0.9、不再问模型：'.$skip;
        $lines[] = '  直接改里属于平台暂时做不到、要如实说的：'.count(array_filter(self::$seen, static fn (array $r): bool => str_contains($r['reason'] ?? '', '如实说')));
        $lines[] = '  出方案的：'.implode('、', array_keys(array_filter(self::$seen, static fn (array $r): bool => $r['outcome'] === 'proposal')));
        $lines[] = '  不在理想去向里的：'.implode('、', array_keys(array_filter(self::$seen, static fn (array $r): bool => ! $r['ok'])));

        fwrite(STDERR, implode("\n", $lines)."\n");
    }
}
