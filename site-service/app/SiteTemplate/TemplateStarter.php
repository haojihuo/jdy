<?php

namespace App\SiteTemplate;

use App\Site\Config\ConfigValidator;
use App\Site\Models\Site;
use App\Site\SiteService;
use App\Site\Support\SiteActor;
use App\Site\Support\SiteAudit;
use Illuminate\Support\Facades\DB;

/** 还没有官网的企业：挑一套现成模板开通（带示例内容）；AI 方案选定前的真实预览 */
class TemplateStarter
{
    public function __construct(
        private readonly SiteService $sites,
        private readonly ConfigValidator $validator,
        private readonly TemplateCatalog $catalog,
        private readonly DemoSite $demo,
    ) {}

    public function start(SiteActor $actor, int $companyId, string $key, string $name, ?string $slug): Site
    {
        $this->catalog->pick($key);
        $config = self::unbrand($this->demo->config($key, $this->catalog->demoOf($key)), $name);

        return DB::transaction(function () use ($actor, $companyId, $key, $config, $slug): Site {
            $site = $this->sites->create($actor, $companyId, array_filter(['slug' => $slug, 'config' => $config]));
            DB::table('site_template_switches')->insert(['site_id' => $site->id, 'company_id' => $companyId, 'from_theme' => '', 'to_theme' => $key,
                'before' => null, 'actor_type' => $actor->type, 'created_by' => $actor->userId, 'created_at' => now(), 'updated_at' => now()]);
            SiteAudit::record($actor, 'template_start', $site, ['to' => $key]);

            return $site;
        });
    }

    /** 示例里的假公司名、电话、地址、搜索描述不带给客户 */
    private static function unbrand(array $config, string $name): array
    {
        $sample = (string) ($config['brand']['name'] ?? '');
        $facts = array_values(array_filter(array_map(fn ($k) => trim((string) (is_scalar($config['info'][$k] ?? null) ? $config['info'][$k] : '')), ['phone', 'email', 'address', 'wechat', 'icp']), fn ($v) => mb_strlen($v) >= 5));
        $config['brand'] = ['name' => mb_substr($name, 0, 40)];
        $config['info'] = [];
        $config['seo'] = [];
        $contact = in_array('about', array_column($config['pages'], 'key'), true) ? 'page:about' : 'page:home';
        array_walk_recursive($config, function (&$v) use ($sample, $name, $contact, $facts): void {
            if (! is_string($v)) {
                return;
            }
            if (in_array(trim($v), $facts, true)) {
                $v = '联系我们';   // 按钮上直接写着示例电话

                return;
            }
            $v = $facts === [] ? $v : str_replace($facts, '', $v);
            if (preg_match('/^(tel|mailto):/', $v) === 1) {
                $v = $contact;
            } elseif ($sample !== '' && $name !== '' && str_contains($v, $sample) && ! str_contains($v, 'lib:')) {
                $v = str_replace($sample, mb_substr($name, 0, mb_strlen($sample) + 4), $v);
            }
        });

        return $config;
    }

    /** AI 方案没有导航和页脚，补上再给看，和开通后一样 */
    public function complete(array $config): array
    {
        $skel = $this->sites->skeleton((string) ($config['theme'] ?? ''), '');
        $opt = $this->sites->validateOptions(null, SiteActor::system());
        $try = $config + array_intersect_key($skel, ['header' => 1, 'footer' => 1]);
        foreach ([$try, array_replace($try, array_map(fn ($s) => ['props' => []] + $s, array_intersect_key($skel, ['header' => 1, 'footer' => 1]))), $config] as $c) {
            if ($this->validator->errors($c, $opt) === []) {
                return $this->validator->validate($c, $opt);
            }
        }

        return $this->validator->validate($config, $opt);
    }
}
