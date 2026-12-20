<?php

namespace Tests\Feature;

use App\Domain\Weixin\WeixinArticleService;
use App\Domain\Weixin\WeixinAutoReplyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use ReflectionMethod;
use Tests\TestCase;

/** 公众号图文、草稿、自动回复的正文存之前过白名单（S05-03）。白名单本身的用例在 forms-service 的 RichHtmlSanitizerTest。 */
class Jdy2RichHtmlTest extends TestCase
{
    use RefreshDatabase;

    private const BAD = '<p style="color: red;">正文</p><img src=x onerror=alert(1)><a href="javascript:alert(1)">看</a>';

    private const GOOD = '<p style="color: red;">正文</p><img src="x">看';

    public function test_article_draft_and_auto_reply_content(): void
    {
        foreach ([WeixinArticleService::class, WeixinAutoReplyService::class] as $class) {
            $normalize = new ReflectionMethod($class, 'normalizeInput');
            $out = $normalize->invoke(app($class), ['biz_type' => 'message', 'content' => self::BAD], true);
            $this->assertSame(self::GOOD, $out['content'], $class);
            $out = $normalize->invoke(app($class), ['biz_type' => 'message', 'content' => self::GOOD], true);
            $this->assertSame(self::GOOD, $out['content'], $class);
        }
    }
}
