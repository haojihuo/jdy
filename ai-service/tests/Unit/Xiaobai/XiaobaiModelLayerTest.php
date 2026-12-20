<?php

namespace Tests\Unit\Xiaobai;

use App\Domain\Generation\Chat\IntentRouter;
use App\Domain\Generation\SessionService;
use App\Models\AiGenSession;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fakes\FakeDeepSeekClient;
use Tests\TestCase;

/**
 * 小白提问测试集 · 模型层（假模型）。
 *
 * 假模型扮演实测里最差的那种分类：每句都回「clarify_needed」，反问「能说得具体一点吗？比如是哪张表单、哪个字段」
 * （小白实测 11 次反问里 10 次是这样）。看 IntentRouter::route 最后交给用户的是什么：
 * 技术反问、先猜再确认、还是直接进修改（规则有把握时根本不问模型）。
 */
class XiaobaiModelLayerTest extends TestCase
{
    private const WORST_ASK = '能说得具体一点吗？比如是哪张表单、哪个字段。';

    /** @var array<string, string> */
    private static array $seen = [];

    public static function cases(): array
    {
        return XiaobaiRoutingTest::cases();
    }

    #[DataProvider('cases')]
    public function test_the_user_never_gets_a_technical_ask(array $case): void
    {
        $client = (new FakeDeepSeekClient)->pushJson(['intent' => 'clarify_needed', 'confidence' => 0.6, 'reason' => '不知道改哪里', 'reply' => self::WORST_ASK]);
        $router = new IntentRouter($client, $this->createMock(SessionService::class));

        $intent = $router->route(new AiGenSession(['id' => 1]), XiaobaiRoutingTest::context($case));

        $outcome = match (true) {
            $intent->kind !== 'clarify_needed' => 'routed',
            XiaobaiRoutingTest::technicalAsk($intent->reply) => 'technical_ask',
            default => 'guess',
        };
        self::$seen[$case['id']] = $outcome.(count($client->calls) === 0 ? '·no_call' : '');

        $this->assertNotSame('technical_ask', $outcome, $case['id'].'「'.$case['text'].'」回给用户：'.$intent->reply);
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$seen === []) {
            return;
        }
        $n = static fn (string $prefix): int => count(array_filter(self::$seen, static fn (string $o): bool => str_starts_with($o, $prefix)));
        $noCall = count(array_filter(self::$seen, static fn (string $o): bool => str_ends_with($o, '·no_call')));

        fwrite(STDERR, implode("\n", [
            '',
            '== 小白提问测试集 · 模型层（假模型每句都反问「哪张表单、哪个字段」）==',
            '  技术反问到了用户眼前    '.$n('technical_ask'),
            '  换成先猜再确认          '.$n('guess'),
            '  照样进了修改 / 回答等   '.$n('routed').'（其中规则有把握、没调模型 '.$noCall.'）',
        ])."\n");
    }
}
