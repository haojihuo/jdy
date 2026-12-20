<?php

namespace Tests\Feature\SitePartnerKit;

use App\Site\Catalog\SectionRegistry;
use App\Site\Catalog\ThemeRegistry;
use App\SitePartnerKit\Models\KitPackage;
use App\SitePartnerKit\Models\KitVersion;
use App\SitePartnerKit\Package\PackageReader;
use App\SitePartnerKit\Render\KitPaths;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * Q2 接口：内部校验 / 预览 / 版本 / 回写安装（Q1 用），伙伴中心工作台（鉴权、跨服务商隔离、提交流程），
 * 以及装好之后 S1 渲染器经桥接文件渲染服务商区块。
 */
class SitePartnerKitApiTest extends TestCase
{
    use KitSupport;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpKit();
        $this->fakePlatform();   // S1 的假 company（site.admin 问等级）+ '*' 兜底，必须排在 KitSupport 的假 partner / market 后面
    }

    protected function tearDown(): void
    {
        $this->tearDownKit();
        parent::tearDown();
    }

    private function wb(int $company = 70, int $user = 11): array
    {
        return $this->gatewayHeaders($company, $user);
    }

    // ------------------------------------------------------------------ 内部接口

    public function test_internal_validate_requires_token(): void
    {
        $body = ['package' => $this->zipB64($this->example('section'))];
        $this->postJson('/api/v1/internal/site/kit/validate', $body, ['Accept' => 'application/json'])->assertStatus(403)->assertJsonPath('code', 'SITE_KIT_FORBIDDEN');
        $this->postJson('/api/v1/internal/site/kit/validate', $body, $this->internalHeaders(['X-Internal-Service-Token' => 'wrong']))->assertStatus(403);
        // 网关口令进不了内部接口
        $this->postJson('/api/v1/internal/site/kit/validate', $body, $this->wb())->assertStatus(403);
        config(['site_kit.internal_token' => '']);
        $this->postJson('/api/v1/internal/site/kit/validate', $body, $this->internalHeaders(['X-Internal-Service-Token' => '']))->assertStatus(403);
    }

    public function test_internal_validate_example_and_attack(): void
    {
        $r = $this->postJson('/api/v1/internal/site/kit/validate', ['package' => $this->zipB64($this->example('section')), 'partner_id' => 7], $this->internalHeaders())->assertOk();
        $r->assertJsonPath('data.ok', true)->assertJsonPath('data.kind', 'section')->assertJsonPath('data.key', 'glow_banner')
            ->assertJsonPath('data.installed_key', 'pk7_glow_banner_<n>')
            ->assertJsonPath('data.render.steady-blue.ok', true)->assertJsonPath('data.render.tech-dark.ok', true)->assertJsonPath('data.render.clean-white.ok', true);
        $this->assertSame(PackageReader::contentHash($this->example('section')), $r->json('data.sha256'));

        $files = PackageReader::toFileMap($this->example('theme'));
        $this->postJson('/api/v1/internal/site/kit/validate', ['files' => $files], $this->internalHeaders())->assertOk()->assertJsonPath('data.ok', true)->assertJsonPath('data.kind', 'theme');

        $bad = $this->example('section');
        $bad['templates/slides.mustache'] = '<div onclick="alert(1)">{{{props.x}}}</div>';
        $bad['style.css'] = '@import url(https://evil/x.css);';
        $r = $this->postJson('/api/v1/internal/site/kit/validate', ['package' => $this->zipB64($bad)], $this->internalHeaders())->assertOk();
        $r->assertJsonPath('data.ok', false);
        $codes = array_column($r->json('data.errors'), 'code');
        $this->assertContains('TPL_TAG_FORBIDDEN', $codes);
        $this->assertContains('CSS_AT_RULE_FORBIDDEN', $codes);
        $this->assertNull($r->json('data.render'), '有错误时不渲染');

        $this->postJson('/api/v1/internal/site/kit/validate', ['package' => 'not base64 !!!'], $this->internalHeaders())->assertOk()->assertJsonPath('data.ok', false);
        $this->postJson('/api/v1/internal/site/kit/validate', [], $this->internalHeaders())->assertStatus(422)->assertJsonPath('code', 'SITE_INVALID');
    }

    public function test_internal_preview_returns_sandboxable_html(): void
    {
        $r = $this->postJson('/api/v1/internal/site/kit/preview', ['files' => PackageReader::toFileMap($this->example('section')), 'theme' => 'clean-white'], $this->internalHeaders())->assertOk();
        $html = (string) $r->json('data.html.clean-white');
        $this->assertStringStartsWith('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('t-clean-white', $html);
        $this->assertSame([], array_keys(array_diff_key((array) $r->json('data.html'), ['clean-white' => 1])));
        // Q1 的写法：themes[] + devices[]（多余字段不报错）
        $r = $this->postJson('/api/v1/internal/site/kit/preview', ['files' => PackageReader::toFileMap($this->example('section')), 'themes' => ['tech-dark', 'nope'], 'devices' => ['desktop', 'mobile']], $this->internalHeaders())->assertOk();
        $this->assertSame(['tech-dark'], array_keys((array) $r->json('data.html')));
        $this->assertSame(375, $r->json('data.devices.mobile'));
    }

    public function test_switch_off(): void
    {
        config(['site_kit.enabled' => false]);
        $this->postJson('/api/v1/internal/site/kit/validate', ['files' => []], $this->internalHeaders())->assertStatus(503)->assertJsonPath('code', 'SITE_KIT_DISABLED');
        $this->getJson('/api/v1/website/kit/me', $this->wb())->assertStatus(503);
    }

    // ------------------------------------------------------------------ 工作台鉴权

    public function test_workbench_identity(): void
    {
        $this->getJson('/api/v1/website/kit/me', ['Accept' => 'application/json', 'X-Company-Id' => '70', 'X-User-Id' => '11'])->assertStatus(403);   // 没有网关口令
        $this->getJson('/api/v1/website/kit/me', $this->wb(101))->assertStatus(403)->assertJsonPath('code', 'SITE_KIT_NOT_PARTNER');          // 不是服务商
        $this->getJson('/api/v1/website/kit/me', $this->wb(90))->assertStatus(403)->assertJsonPath('code', 'SITE_KIT_NOT_PARTNER');           // 服务商被暂停
        $this->getJson('/api/v1/website/kit/me', $this->wb(70, 300))->assertStatus(403);                                                       // 普通员工
        $this->getJson('/api/v1/website/kit/me', $this->wb(70))->assertOk()->assertJsonPath('data.partner_id', 7);
        // 前端传 partner_id 没用：身份只由网关头推导
        $this->getJson('/api/v1/website/kit/me?partner_id=8', $this->wb(70, 11) + ['X-Partner-Id' => '8'])->assertOk()->assertJsonPath('data.partner_id', 7);
        // partner 口令没配 → 一律不是服务商（不放行）
        config(['site_kit.partner_token' => '']);
        \Illuminate\Support\Facades\Cache::flush();
        $this->getJson('/api/v1/website/kit/me', $this->wb(70))->assertStatus(403);
    }

    public function test_cross_partner_isolation(): void
    {
        $id = (int) $this->postJson('/api/v1/website/kit/packages', ['kind' => 'section', 'key' => 'glow_banner', 'name' => '流光横幅', 'from' => 'example'], $this->wb(70))->assertOk()->json('data.id');
        $other = $this->wb(80);
        $this->getJson('/api/v1/website/kit/packages/'.$id, $other)->assertStatus(404);
        $this->putJson('/api/v1/website/kit/packages/'.$id.'/files', ['files' => ['style.css' => '.x{}']], $other)->assertStatus(404);
        $this->postJson('/api/v1/website/kit/packages/'.$id.'/preview', [], $other)->assertStatus(404);
        $this->postJson('/api/v1/website/kit/packages/'.$id.'/submit', [], $other)->assertStatus(404);
        $this->get('/api/v1/website/kit/packages/'.$id.'/export', $other)->assertStatus(404);
        $this->getJson('/api/v1/website/kit/packages/'.$id.'/versions', $other)->assertStatus(404);
        $this->deleteJson('/api/v1/website/kit/packages/'.$id, [], $other)->assertStatus(404);
        $this->assertSame([], $this->getJson('/api/v1/website/kit/packages', $other)->assertOk()->json('data.items'));
        // 同一服务商同 key 不能建两次；别的服务商可以用同样的 key
        $this->postJson('/api/v1/website/kit/packages', ['kind' => 'section', 'key' => 'glow_banner', 'name' => 'x'], $this->wb(70))->assertStatus(409);
        $this->postJson('/api/v1/website/kit/packages', ['kind' => 'section', 'key' => 'glow_banner', 'name' => 'x'], $other)->assertOk();
    }

    // ------------------------------------------------------------------ 工作台流程 + Q1 回写 + 渲染器

    public function test_full_flow_draft_submit_list_render_offline(): void
    {
        $h = $this->wb(70);
        $id = (int) $this->postJson('/api/v1/website/kit/packages', ['kind' => 'section', 'key' => 'glow_banner', 'name' => '流光横幅', 'from' => 'example'], $h)->assertOk()->json('data.id');
        $pkg = $this->getJson('/api/v1/website/kit/packages/'.$id, $h)->assertOk();
        $rev = (int) $pkg->json('data.revision');
        $this->assertArrayHasKey('templates/slides.mustache', $pkg->json('data.files'));

        // 非法路径 / 版本冲突
        $this->putJson('/api/v1/website/kit/packages/'.$id.'/files', ['files' => ['../x.php' => '<?php'], 'revision' => $rev], $h)->assertStatus(422);
        $this->putJson('/api/v1/website/kit/packages/'.$id.'/files', ['files' => ['images/evil.svg' => 'base64:'.base64_encode('<svg/>')], 'revision' => $rev], $h)->assertStatus(422);
        $this->putJson('/api/v1/website/kit/packages/'.$id.'/files', ['files' => ['README.md' => 'x'], 'revision' => $rev + 5], $h)->assertStatus(409);

        // 上传图片：按内容认类型，SVG / 伪装成 png 的 HTML 拒收
        $png = (string) file_get_contents(app_path('SitePartnerKit/Starter/example-section/images/slide2.png'));
        $this->post('/api/v1/website/kit/packages/'.$id.'/images', ['file' => UploadedFile::fake()->createWithContent('a.png', '<html><script>alert(1)</script>'), 'name' => 'evil'], $h)->assertStatus(422);
        $this->post('/api/v1/website/kit/packages/'.$id.'/images', ['file' => UploadedFile::fake()->createWithContent('x.png', $png), 'name' => 'extra'], $h)->assertOk()->assertJsonPath('data.path', 'images/extra.png');

        // 实时预览（带未保存的改动），只回 HTML 字符串
        $r = $this->postJson('/api/v1/website/kit/packages/'.$id.'/preview', ['theme' => 'steady-blue', 'files' => ['style.css' => '.x{color:red}']], $h)->assertOk();
        $this->assertStringContainsString('<!DOCTYPE html>', (string) $r->json('data.html.steady-blue'));
        $r = $this->postJson('/api/v1/website/kit/packages/'.$id.'/preview', ['files' => ['templates/slides.mustache' => '<script>x</script>']], $h)->assertOk();
        $this->assertSame([], $r->json('data.html'));
        $this->assertContains('TPL_HTML_TAG_FORBIDDEN', array_column($r->json('data.errors'), 'code'));

        // 校验 → 提交
        $this->postJson('/api/v1/website/kit/packages/'.$id.'/validate', [], $h)->assertOk()->assertJsonPath('data.ok', true);
        $v = $this->postJson('/api/v1/website/kit/packages/'.$id.'/submit', ['note' => '首发'], $h)->assertOk();
        $vid = (int) $v->json('data.id');
        $v->assertJsonPath('data.installed_key', 'pk7_glow_banner_1')->assertJsonPath('data.status', 'review')->assertJsonPath('data.market_product_id', 555);
        $this->assertCount(1, $this->marketCalls);
        $this->assertSame(['tok-market'], $this->marketCalls[0]['headers']['X-Market-Internal-Token']);
        $this->assertSame(7, $this->marketCalls[0]['body']['partner_id']);
        $this->assertFileExists(KitPaths::versionZip($vid));
        // 审核中不能再提交；版本号不变也不行
        $this->postJson('/api/v1/website/kit/packages/'.$id.'/submit', [], $h)->assertStatus(409)->assertJsonPath('code', 'KIT_IN_REVIEW');

        // Q1 拉包 / 看元数据
        $zip = $this->get('/api/v1/internal/site/kit/versions/'.$vid.'/package', $this->internalHeaders())->assertOk();
        $this->assertSame(KitVersion::find($vid)->sha256, $zip->headers->get('X-Kit-Sha256'));
        $meta = $this->getJson('/api/v1/internal/site/kit/versions/'.$vid, $this->internalHeaders())->assertOk();
        $this->assertStringStartsWith('data:image/png;base64,', (string) $meta->json('data.screenshots.desktop'));
        $this->getJson('/api/v1/internal/site/kit/versions/'.$vid, $this->wb(70))->assertStatus(403);

        // Q1 审核通过 → 安装进 S1 目录
        $this->postJson('/api/v1/internal/site/kit/versions/'.$vid.'/status', ['status' => 'listed', 'price_mode' => 'paid', 'market_version_id' => 9], $this->internalHeaders())
            ->assertOk()->assertJsonPath('data.status', 'listed');
        $dir = KitPaths::sections().'/pk7_glow_banner_1';
        $this->assertFileExists($dir.'/kit.compiled.json');
        $this->assertFileExists($dir.'/variants/slides.blade.php');
        $this->assertFileExists($dir.'/static/images/slide1.png');
        $this->assertFileExists($dir.'/script.js');
        $this->assertStringNotContainsString('{{', (string) file_get_contents($dir.'/kit.compiled.json'), '模板以 AST 存盘，不再是模板文本');

        $reg = app(SectionRegistry::class);
        $reg->usePaths([resource_path('sections'), KitPaths::sections()]);
        $def = $reg->get('pk7_glow_banner_1');
        $this->assertNotNull($def);
        $this->assertSame(['slides', 'split'], $def['variants']);
        $this->assertSame('partner:7', $def['meta']['owner']);
        $this->assertSame('paid', $def['meta']['price_mode']);

        // 经 Blade 桥接文件渲染（S1 渲染器就是这样调用变体模板的）：闭包按 S1-接口 §4.1
        $html = view()->file($def['variant_files']['slides'], [
            'props' => $def['fixture']['props'],
            'section' => ['id' => 's9', 'type' => 'pk7_glow_banner_1', 'variant' => 'slides', 'anchor' => 'sec-s9'],
            'items' => [], 'mode' => 'publish',
            'url' => fn ($l) => $l === 'page:contact' ? '../contact/' : '#',
            'img' => fn ($r) => is_string($r) && str_starts_with($r, 'static:') ? './_assets/static/'.substr($r, 7) : '',
            'srcset' => fn ($r) => '', 'rich' => fn ($x) => '', 'nl2br' => fn ($t) => nl2br(e($t), false),
        ])->render();
        $this->assertStringContainsString('<section class="sec sec-pk7_glow_banner_1 v-slides jdy-kit"', $html, 'id 由 S1 外层 sec-wrap 给，区块自己不带');
        $this->assertStringNotContainsString('id="sec-s9"', $html);
        $this->assertStringContainsString('background-image:url(./_assets/static/sections/pk7_glow_banner_1/images/slide1.png)', $html);
        $this->assertStringContainsString('href="../contact/"', $html);
        // 已安装的 CSS 是过滤后再序列化的版本：全部加了作用域，keyframes 已改名
        $css = (string) file_get_contents($dir.'/style.css');
        $this->assertStringContainsString('.sec-pk7_glow_banner_1 .slide{', $css);
        $this->assertStringContainsString('@keyframes pk7_glow_banner_1-glow', $css);

        // Q5 查已安装键
        $this->getJson('/api/v1/internal/site/kit/installed?keys=pk7_glow_banner_1,hero,../x', $this->internalHeaders())->assertOk()
            ->assertJsonPath('data.pk7_glow_banner_1.partner_id', 7)->assertJsonPath('data.pk7_glow_banner_1.installed', true);

        // 有上架版本时不能删包
        $this->deleteJson('/api/v1/website/kit/packages/'.$id, [], $h)->assertStatus(409);

        // 新版本：版本号必须变大
        $this->putJson('/api/v1/website/kit/packages/'.$id.'/files', ['files' => ['README.md' => 'v2']], $h)->assertOk();
        $this->postJson('/api/v1/website/kit/packages/'.$id.'/submit', [], $h)->assertStatus(422)->assertJsonPath('code', 'KIT_VERSION_NOT_NEWER');
        $m = json_decode((string) KitPackage::find($id)->files['manifest.json'], true);
        $m['version'] = '1.1.0';
        $this->putJson('/api/v1/website/kit/packages/'.$id.'/files', ['files' => ['manifest.json' => json_encode($m, JSON_UNESCAPED_UNICODE)]], $h)->assertOk();
        $this->marketUp = false;   // Q1 不通：版本停在 submitted，等 Q1 来拉
        $v2 = $this->postJson('/api/v1/website/kit/packages/'.$id.'/submit', [], $h)->assertOk();
        $v2->assertJsonPath('data.installed_key', 'pk7_glow_banner_2')->assertJsonPath('data.status', 'submitted');
        $this->assertDirectoryExists($dir, '旧版本不受新版本影响（J3 不强制覆盖）');
        $this->assertCount(2, $this->getJson('/api/v1/website/kit/packages/'.$id.'/versions', $h)->assertOk()->json('data.items'));

        // 下架 → 从目录移除
        $this->postJson('/api/v1/internal/site/kit/versions/'.$vid.'/status', ['status' => 'offline', 'reason' => '违规'], $this->internalHeaders())->assertOk();
        $this->assertDirectoryDoesNotExist($dir);
        $reg->forget();
        $this->assertNull($reg->get('pk7_glow_banner_1'));
    }

    public function test_q1_needs_listing_resend_and_kit_status(): void
    {
        $h = $this->wb(70);
        $id = (int) $this->postJson('/api/v1/website/kit/packages', ['kind' => 'section', 'key' => 'glow_banner', 'name' => '流光横幅', 'from' => 'example'], $h)->assertOk()->json('data.id');

        // Q1 不通 → submitted、market 为空 → 可以重新发送
        $this->marketUp = false;
        $vid = (int) $this->postJson('/api/v1/website/kit/packages/'.$id.'/submit', [], $h)->assertOk()->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.market', null)->json('data.id');
        $this->postJson('/api/v1/website/kit/packages/'.$id.'/versions/'.$vid.'/resend', [], $h)->assertStatus(503)->assertJsonPath('code', 'KIT_MARKET_UNAVAILABLE');
        $this->postJson('/api/v1/website/kit/packages/'.$id.'/versions/'.$vid.'/resend', [], $this->wb(80))->assertStatus(404);

        // Q1 回来了，新素材首次提交 → NEEDS_LISTING：本地仍 submitted，带上 product_code / blocked 给工作台提示
        $this->marketUp = true;
        $this->marketStatus = 'NEEDS_LISTING';
        $r = $this->postJson('/api/v1/website/kit/packages/'.$id.'/versions/'.$vid.'/resend', [], $h)->assertOk();
        $r->assertJsonPath('data.status', 'submitted')->assertJsonPath('data.market.status', 'NEEDS_LISTING')
            ->assertJsonPath('data.market.product_code', 'P555')->assertJsonPath('data.market_product_id', 555)->assertJsonPath('data.market_version_id', 77);
        $this->assertSame(['商品还没有截图', '还没设置价格'], $r->json('data.market.blocked'));
        $this->postJson('/api/v1/website/kit/packages/'.$id.'/versions/'.$vid.'/resend', [], $h)->assertStatus(409)->assertJsonPath('code', 'KIT_ALREADY_SENT');
        // 在途版本不能再提交新版本
        $this->postJson('/api/v1/website/kit/packages/'.$id.'/submit', [], $h)->assertStatus(409)->assertJsonPath('code', 'KIT_IN_REVIEW');

        // 版本列表带 Q1 兜底状态（白名单字段，不带多余内容）
        $v = $this->getJson('/api/v1/website/kit/packages/'.$id.'/versions', $h)->assertOk();
        $v->assertJsonPath('data.items.0.market_live.status', 'review')->assertJsonPath('data.items.0.market_live.product_status', 'DRAFT');
        $this->assertArrayNotHasKey('token', (array) $v->json('data.items.0.market_live'));

        // 伙伴在伙伴中心补齐后自己提审 → Q1 回写 review → listed（带 price_mode）；商品下架 → offline；重新上架 → listed
        $in = $this->internalHeaders();
        $this->postJson('/api/v1/internal/site/kit/versions/'.$vid.'/status', ['status' => 'review'], $in)->assertOk()->assertJsonPath('data.status', 'review');
        $this->postJson('/api/v1/internal/site/kit/versions/'.$vid.'/status', ['status' => 'listed', 'price_mode' => 'free'], $in)->assertOk();
        $this->assertDirectoryExists(KitPaths::sections().'/pk7_glow_banner_1');
        $this->postJson('/api/v1/internal/site/kit/versions/'.$vid.'/status', ['status' => 'offline'], $in)->assertOk();
        $this->assertDirectoryDoesNotExist(KitPaths::sections().'/pk7_glow_banner_1');
        $this->postJson('/api/v1/internal/site/kit/versions/'.$vid.'/status', ['status' => 'listed'], $in)->assertOk();
        $this->assertDirectoryExists(KitPaths::sections().'/pk7_glow_banner_1');
        $this->assertSame('free', KitVersion::find($vid)->price_mode, '没带 price_mode 时沿用上次');

        // Q1 直接回 REJECTED（例如重复提交已驳回）
        $id2 = (int) $this->postJson('/api/v1/website/kit/packages', ['kind' => 'theme', 'key' => 'ocean', 'name' => '海洋蓝', 'from' => 'example'], $h)->assertOk()->json('data.id');
        $this->marketStatus = 'REJECTED';
        $this->postJson('/api/v1/website/kit/packages/'.$id2.'/submit', [], $h)->assertOk()->assertJsonPath('data.status', 'rejected');
    }

    public function test_installed_kit_renders_through_s1_renderer(): void
    {
        $h = $this->wb(70);
        $in = $this->internalHeaders();
        foreach ([['section', 'glow_banner', '流光横幅'], ['theme', 'ocean', '海洋蓝']] as [$kind, $key, $name]) {
            $id = (int) $this->postJson('/api/v1/website/kit/packages', ['kind' => $kind, 'key' => $key, 'name' => $name, 'from' => 'example'], $h)->assertOk()->json('data.id');
            $vid = (int) $this->postJson('/api/v1/website/kit/packages/'.$id.'/submit', [], $h)->assertOk()->json('data.id');
            $this->postJson('/api/v1/internal/site/kit/versions/'.$vid.'/status', ['status' => 'listed', 'price_mode' => 'paid'], $in)->assertOk();
        }
        // 生产里由本包的 provider 在 register 阶段把安装目录追加进 site.section_paths / theme_paths；S1 TestCase 覆盖了路径，这里补回
        app(SectionRegistry::class)->usePaths([resource_path('sections'), KitPaths::sections()]);
        app(ThemeRegistry::class)->usePaths([resource_path('themes'), KitPaths::themes()]);
        \Illuminate\Support\Facades\View::addNamespace('sections', KitPaths::sections());
        \Illuminate\Support\Facades\View::addNamespace('themes', KitPaths::themes());

        $site = $this->postJson('/api/v1/website/site', ['name' => '海川评价'], $this->gatewayHeaders(101, 11))->assertStatus(201)->json('data.site');
        $model = \App\Site\Models\Site::query()->find($site['id']);
        $def = app(SectionRegistry::class)->get('pk7_glow_banner_1');
        $cfg = app(\App\Site\SiteService::class)->skeleton('pk7-ocean-1', '测试');
        $cfg['pages'][0]['sections'] = [
            ['id' => 'k1', 'type' => 'pk7_glow_banner_1', 'variant' => 'slides', 'visible' => true, 'props' => $def['fixture']['props']],
            ['id' => 'k2', 'type' => 'pk7_glow_banner_1', 'variant' => 'split', 'visible' => true, 'props' => $def['fixture']['props']],
        ];
        $html = app(\App\Site\Render\Renderer::class)->renderPage($model, $cfg, 'home', ['mode' => 'gallery', 'strict' => true]);
        $this->assertStringContainsString('</html>', $html);
        $this->assertStringContainsString('<div id="sec-k1" class="sec-wrap" data-sec="pk7_glow_banner_1"><section class="sec sec-pk7_glow_banner_1 v-slides jdy-kit"', $html);
        $this->assertStringContainsString('class="sec sec-pk7_glow_banner_1 v-split jdy-kit"', $html);
        $this->assertSame(1, substr_count($html, 'id="sec-k1"'), '不重复 id');
        $this->assertStringContainsString('专业评价 守护安全', $html);
        $this->assertStringContainsString('_assets/static/sections/pk7_glow_banner_1/images/slide1.png', $html);

        // S1 site:lint：FD7 起 S1 白名单认 Q2 生成的 {!! KitBladeBridge::render('<键>', '<变体>', get_defined_vars()) !!}（Q2.md §5），装好的桥接文件不再被点名
        $problems = \App\Site\Render\TemplateLint::run(app(SectionRegistry::class), app(ThemeRegistry::class));
        $this->assertSame([], $problems, '桥接文件与官方模板都应通过 site:lint');
    }

    public function test_tampered_frozen_package_is_not_installed(): void
    {
        $h = $this->wb(70);
        $id = (int) $this->postJson('/api/v1/website/kit/packages', ['kind' => 'theme', 'key' => 'ocean', 'name' => '海洋蓝', 'from' => 'example'], $h)->assertOk()->json('data.id');
        $vid = (int) $this->postJson('/api/v1/website/kit/packages/'.$id.'/submit', [], $h)->assertOk()->json('data.id');
        // 磁盘上的冻结包被换成带 @import 的版本
        $files = $this->example('theme');
        $files['style.css'] = '@import url(https://evil/x.css);';
        file_put_contents(KitPaths::versionZip($vid), PackageReader::toZip($files));
        $this->postJson('/api/v1/internal/site/kit/versions/'.$vid.'/status', ['status' => 'listed'], $this->internalHeaders())->assertStatus(422)->assertJsonPath('code', 'KIT_INSTALL_FAILED');
        $this->assertDirectoryDoesNotExist(KitPaths::themes().'/pk7-ocean-1');
        // 换回原样 → 可以装；主题出现在 S1 主题目录里
        file_put_contents(KitPaths::versionZip($vid), PackageReader::toZip(PackageReader::fromFileMap((array) KitPackage::find($id)->files, new \App\SitePartnerKit\Package\KitIssues)));
        $this->postJson('/api/v1/internal/site/kit/versions/'.$vid.'/status', ['status' => 'listed'], $this->internalHeaders())->assertOk();
        $t = (new ThemeRegistry([resource_path('themes'), KitPaths::themes()]))->get('pk7-ocean-1');
        $this->assertNotNull($t);
        $this->assertSame('partner:7', $t['owner']);
        $this->assertSame('#0A6EBD', $t['tokens']['--p']);
        $this->assertNotNull($t['layout']);
        $this->assertCount(4, $t['css']);
    }

    public function test_import_and_export_zip(): void
    {
        $h = $this->wb(80);
        $zip = PackageReader::toZip($this->example('section'));
        $r = $this->post('/api/v1/website/kit/import', ['file' => UploadedFile::fake()->createWithContent('kit.zip', $zip)], $h)->assertOk();
        $id = (int) $r->json('data.id');
        $this->assertSame('glow_banner', $r->json('data.key'));
        $out = $this->get('/api/v1/website/kit/packages/'.$id.'/export', $h)->assertOk();
        $this->assertSame('application/zip', $out->headers->get('Content-Type'));
        $this->assertSame($this->example('section'), PackageReader::fromZip($out->getContent(), new \App\SitePartnerKit\Package\KitIssues));
        // 坏 zip
        $this->post('/api/v1/website/kit/import', ['file' => UploadedFile::fake()->createWithContent('kit.zip', 'PK'.str_repeat('x', 100))], $h)->assertStatus(422);
    }
}
