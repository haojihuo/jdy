<?php

namespace Tests\Modules\Promo;

use App\Modules\Promo\Ports\ReferralPort;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Modules\Core\CoreTestCase;
use Tests\Modules\Promo\Fakes\FakeReferral;
use Tests\Modules\Promo\Fakes\MockZhenyin;

/**
 * PV 测试基类：真实的 Core 身份 / Coop 主页表（DirectoryPartnerSource 不替换），帧印用 MockZhenyin（Http::fake），
 * PR 的邀请链接用 FakeReferral（PR 未交付），oss 用 CoreTestCase 的假文件。成片存到临时目录。
 */
abstract class PromoTestCase extends CoreTestCase
{
    protected MockZhenyin $zy;

    protected FakeReferral $referral;

    protected string $storeDir = '';

    /** 标准测试模板的变量：6 个约定 key + 1 个不认识的 key（需要手动映射） */
    protected const VARS = [
        ['key' => 'partner_name', 'label' => '品牌名', 'type' => 'text', 'required' => true, 'max_len' => 20],
        ['key' => 'partner_logo', 'label' => 'Logo', 'type' => 'image', 'required' => true],
        ['key' => 'partner_slogan', 'label' => 'slogan', 'type' => 'text', 'required' => false, 'max_len' => 30],
        ['key' => 'partner_phone', 'label' => '电话', 'type' => 'text', 'required' => true, 'max_len' => 20],
        ['key' => 'promo_url', 'label' => '二维码链接', 'type' => 'text', 'required' => true, 'max_len' => 200],
        ['key' => 'partner_city', 'label' => '地区', 'type' => 'text', 'required' => false, 'max_len' => 10],
        ['key' => 'headline', 'label' => '主标题', 'type' => 'text', 'required' => true, 'max_len' => 20],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->storeDir = sys_get_temp_dir().'/pv-test-'.bin2hex(random_bytes(4));
        config([
            'promo.enabled' => true,
            'promo.zhenyin.base_url' => MockZhenyin::BASE,
            'promo.zhenyin.api_key' => MockZhenyin::KEY,
            'promo.zhenyin.webhook_secret' => MockZhenyin::SECRET,
            'promo.callback_base' => 'https://jdy.test',
            'promo.editor_return_url' => 'https://jdy.test/platform-manage/partner-promo-templates',
            'promo.local_root' => $this->storeDir,
            'promo.storage' => 'local',
            'promo.daily_limit' => 10,
        ]);
        $this->app->forgetInstance(\App\Modules\Promo\Storage\PromoStorage::class);
        $this->app->singleton(\App\Modules\Promo\Storage\PromoStorage::class, fn () => new \App\Modules\Promo\Storage\LocalPromoStorage($this->storeDir));
        $this->referral = new FakeReferral();
        $this->app->instance(ReferralPort::class, $this->referral);
    }

    protected function tearDown(): void
    {
        if ($this->storeDir !== '' && is_dir($this->storeDir)) {
            exec('rm -rf '.escapeshellarg($this->storeDir));
        }
        parent::tearDown();
    }

    /** 帧印 mock 必须排在 CoreTestCase 的 '*' 兜底之前注册 */
    protected function fakeBilling(): void
    {
        $this->zy = new MockZhenyin();
        Http::fake(['zy.test/*' => fn (HttpRequest $r) => $this->zy->handle($r)]);
        parent::fakeBilling();
    }

    /**
     * 一个可以生成视频的服务商：有效身份 + 已审核主页（品牌名、Logo、slogan）+ 推广设置 + 邀请码。
     *
     * @return int subject_id
     */
    protected function partner(int $companyId, array $opt = []): int
    {
        $mid = $this->activeMembership($companyId, $opt['role'] ?? 'SW_SP', 'SW_STD');
        $sid = $this->subjectId($mid);
        $logo = $opt['logo'] ?? (8000 + $companyId);
        if ($logo) {
            $this->ossFiles[$logo] = [$companyId, 'image/png', "\x89PNG-logo-".$companyId];
        }
        $vid = DB::table('pd_profile_versions')->insertGetId(['subject_id' => $sid, 'status' => 'approved', 'brand_name' => $opt['brand'] ?? '云帆'.$companyId,
            'logo_file_id' => $logo ? (string) $logo : null, 'slogan' => '专业实施', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pd_profiles')->insert(['subject_id' => $sid, 'company_id' => $companyId, 'live_version_id' => $vid, 'created_at' => now(), 'updated_at' => now()]);
        if ($opt['phone'] ?? true) {
            DB::table('pv_partner_settings')->insert(['subject_id' => $sid, 'phone' => '13800001234', 'city' => '杭州', 'created_at' => now(), 'updated_at' => now()]);
        }
        if ($opt['code'] ?? true) {
            $this->referral->codes[$sid] = 'AB'.$companyId.'XY';
        }

        return $sid;
    }

    /** 平台建一个模板并走完：传底片 → 编辑器发布 → 同步 → 映射 → 预览 → 上架。返回 pv_templates.id */
    protected function listedTemplate(string $title = '开业宣传', array $vars = self::VARS, bool $precompute = false): int
    {
        $res = $this->withHeaders($this->admin())->post('/api/v1/partner/admin/promo/templates', [
            'title' => $title, 'aspect' => '9:16', 'category' => 'opening',
            'video' => UploadedFile::fake()->createWithContent('base.mp4', str_repeat('MP4', 100)),
        ])->assertOk();
        $id = (int) $res->json('data.template.id');
        $zyId = (string) $res->json('data.template.zy_template_id');
        $this->zy->publish($zyId, $vars);
        $this->postJson("/api/v1/partner/admin/promo/templates/{$id}/sync", [], $this->admin())->assertOk();
        $map = [];
        foreach ($vars as $v) {
            $map[$v['key']] = $v['key'] === 'headline' ? ['source' => 'fixed', 'value' => '开业大吉'] : ['source' => $v['key']];
        }
        $this->putJson("/api/v1/partner/admin/promo/templates/{$id}", ['var_map' => $map], $this->admin())->assertOk();
        $this->postJson("/api/v1/partner/admin/promo/templates/{$id}/preview", [], $this->admin())->assertOk();
        $this->deliver($this->zy->complete($this->zy->lastRenderId())['id']);
        $this->postJson("/api/v1/partner/admin/promo/templates/{$id}/list", ['precompute' => $precompute], $this->admin())->assertOk();

        return $id;
    }

    /** 把帧印回调投给我们（默认正确签名） */
    protected function deliver(string $zyRenderId, ?string $secret = null, ?int $t = null, ?string $delivery = null): \Illuminate\Testing\TestResponse
    {
        [$h, $body] = $this->zy->webhook($zyRenderId, $secret, $t, $delivery);

        return $this->call('POST', '/api/v1/partner-public/promo/zhenyin/webhook', [], [], [], $this->server($h), $body);
    }

    protected function server(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $k = strtoupper(str_replace('-', '_', $k));
            $out[$k === 'CONTENT_TYPE' ? $k : 'HTTP_'.$k] = $v;
        }

        return $out;
    }

    protected function generate(int $companyId, int $templateId): \Illuminate\Testing\TestResponse
    {
        return $this->postJson("/api/v1/partner/promo/templates/{$templateId}/generate", [], $this->gw($companyId, $companyId * 10 + 1));
    }
}
