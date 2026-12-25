<?php

namespace Tests;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

/**
 * S1 测试基类（S1-接口 §7）：内存 sqlite + RefreshDatabase；发布根放系统临时目录（绝不碰 /var/www）；
 * 区块目录 = S2 的 resources/sections + tests/Fixtures/sections（S1 自测区块 s1_probe）。
 * 口令都是 phpunit.xml 里的测试假值。
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected string $publishRoot = '';

    /** fakePlatform 记下的表单写入 */
    protected array $formWrites = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->publishRoot = sys_get_temp_dir().'/jdy2-s1-pub-'.bin2hex(random_bytes(5));
        @mkdir($this->publishRoot, 0755, true);
        $this->ownPublishRoot = $this->publishRoot; // 子类（S5 等）会换成自己的目录：这里记住自己建的，收尾一并删
        config([
            'site.publish_root' => $this->publishRoot,
            'site.section_paths' => [resource_path('sections'), base_path('tests/Fixtures/sections')],
            'site.level_cache_seconds' => 0,
        ]);
        app(\App\Site\Catalog\SectionRegistry::class)->usePaths(config('site.section_paths'));
        \Illuminate\Support\Facades\View::addNamespace('sections', config('site.section_paths'));
    }

    private string $ownPublishRoot = '';

    protected function tearDown(): void
    {
        foreach (array_unique([$this->publishRoot, $this->ownPublishRoot]) as $dir) {
            if ($dir !== '' && is_dir($dir) && str_starts_with($dir, sys_get_temp_dir().'/jdy2-')) {
                exec('rm -rf '.escapeshellarg($dir));
            }
        }
        parent::tearDown();
    }

    /** 网关转发的企业端请求头（S1-接口 §1.2） */
    protected function gatewayHeaders(int $companyId = 101, int $userId = 11, array $extra = []): array
    {
        return $extra + [
            'X-Site-Gateway-Token' => (string) config('site.gateway_token'),
            'X-Company-Id' => (string) $companyId,
            'X-User-Id' => (string) $userId,
            'X-Request-Id' => 'req-s1-test',
            'Accept' => 'application/json',
        ];
    }

    /** 平台管理员（平台企业 1） */
    protected function platformHeaders(int $userId = 1, array $extra = []): array
    {
        return $this->gatewayHeaders(1, $userId, $extra + ['X-Platform-Admin' => '1', 'X-Company-Role' => 'super_admin']);
    }

    /** @var array{rows: array, companyStatus: array, formsDown: bool, features: ?array} */
    protected array $fp = ['rows' => [], 'companyStatus' => [], 'formsDown' => false, 'features' => null];

    protected bool $fpInstalled = false;

    /** @var array<int, array<string, mixed>>  某个人的 effective-access */
    protected array $formAccess = [];

    /** @var list<int>  不能搭建 / 维护表单的人 */
    protected array $noManage = [];

    /** @var list<string> */
    protected array $hiddenFields = [];

    /**
     * 假 company / forms / billing / log。
     *   - 等级：user_id ≥ 200 当 employee，其余 super_admin
     *   - 栏目发布：definition_id = 900 + column
     *   - 企业状态：$companyStatus[company] ?? active
     *   - 表单记录：$rows（query 回这些）；写入记进 $this->formWrites；$formsDown = true 时 503
     *   - billing：$features 为 null = 不接计费；否则快照 features
     */
    protected function fakePlatform(array $rows = [], array $companyStatus = [], bool $formsDown = false, ?array $features = null): void
    {
        $this->formWrites = [];
        if ($features !== null) {
            config(['billing.enabled' => true, 'billing.url' => 'http://billing.test', 'billing.token' => 'tok-billing']);
        }
        // Http::fake 是追加的（先登记的先匹配）：同一个测试里再调本方法只换数据，不重复登记
        $this->fp = compact('rows', 'companyStatus', 'formsDown', 'features');
        if ($this->fpInstalled) {
            return;
        }
        $this->fpInstalled = true;
        Http::fake([
            'company.test/api/v1/internal/admin-perm/*' => function (HttpRequest $r) {
                parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $q);

                return Http::response(['permission_level' => (int) ($q['user_id'] ?? 0) >= 200 ? 'employee' : 'super_admin']);
            },
            // XK：表单的数据权限、维护权限、字段清单。缺省都有权限、没有隐藏字段；测试里改 $this->formAccess / $this->noManage / $this->hiddenFields
            'company.test/api/v1/system-apps/*/effective-access' => fn (HttpRequest $r) => Http::response(
                $this->formAccess[(int) ($r->header('X-User-Id')[0] ?? 0)] ?? ['can_read' => true, 'is_super_admin' => true, 'data_scope' => 'manage_all', 'created_by_user_ids' => null]),
            'company.test/api/v1/form-designer/maintain-access' => fn (HttpRequest $r) => Http::response(['access' => in_array((int) ($r->header('X-User-Id')[0] ?? 0), $this->noManage, true) ? 'none' : 'edit']),
            'forms.test/api/v1/forms/designer/definitions*' => fn () => Http::response(['definition' => ['id' => 908], 'schema' => ['fieldSchema' => array_map(
                fn (string $c): array => ['id' => $c, 'code' => $c, 'label' => '字段'.$c, 'visible' => ! in_array($c, $this->hiddenFields, true)], ['f_t', 'f_b', 'f_s', 'f_h'])]]),
            'company.test/api/v1/system-apps/*' => function (HttpRequest $r) {
                if (in_array((int) ($r->header('X-User-Id')[0] ?? 0), $this->noManage, true)) {
                    return Http::response(['message' => '该应用不在表单设计器可用范围内'], 403);
                }
                preg_match('#/columns/(\d+)/publish#', $r->url(), $m);

                return Http::response(['definition_id' => 900 + (int) ($m[1] ?? 0)]);
            },
            'company.test/api/v1/internal/companies/*' => function (HttpRequest $r) {
                $companyStatus = $this->fp['companyStatus'];
                preg_match('#/companies/(\d+)/summary#', $r->url(), $m);

                return Http::response(['status' => $companyStatus[(int) ($m[1] ?? 0)] ?? 'active']);
            },
            'forms.test/api/v1/forms/instances/query' => function (HttpRequest $r) {
                ['rows' => $rows, 'formsDown' => $formsDown] = $this->fp;
                if ($formsDown) {
                    return Http::response(['message' => 'down'], 503);
                }
                $page = (int) ($r['page'] ?? 1);
                $per = (int) ($r['per_page'] ?? 20);

                return Http::response(['items' => array_slice($rows, ($page - 1) * $per, $per), 'pagination' => ['total' => count($rows)]]);
            },
            'forms.test/api/v1/forms/instances' => function (HttpRequest $r) {
                $formsDown = $this->fp['formsDown'];
                if ($formsDown) {
                    return Http::response(['message' => 'down'], 503);
                }
                if ($this->fp['formsReject'] ?? false) {   // G4：表单拒收（字段对不上 / 必填没填）
                    return Http::response(['message' => 'invalid'], 422);
                }
                $need = $this->fp['formsRequire'] ?? null;   // G4：表单把某字段设成必填（Z2 规则的回包形状）
                if (is_string($need) && trim((string) (((array) ($r->data()['root_values'] ?? []))[$need] ?? '')) === '') {
                    return Http::response(['code' => 'FORM_RULE_VIOLATION', 'message' => '必填', 'data' => ['errors' => [['field' => $need, 'rule_id' => 1, 'message' => '必填']]]], 422);
                }
                $this->formWrites[] = ['headers' => $r->headers(), 'body' => $r->data()];

                return Http::response(['mongo_instance_id' => 'm'.count($this->formWrites)], 201);
            },
            'billing.test/*' => function (HttpRequest $r) {
                $features = $this->fp['features'];
                if (str_contains($r->url(), '/entitlements/')) {
                    return Http::response(['code' => 'OK', 'data' => ['status' => $this->fp['billingStatus'] ?? 'ACTIVE', 'enforce' => true, 'exempt' => false, 'features' => $features ?? [], 'meters' => []]]);
                }
                if (str_contains($r->url(), '/check')) {
                    $f = (string) ($r['meter'] ?? '');

                    return ((int) (($features ?? [])[$f] ?? 1)) === 1
                        ? Http::response(['code' => 'OK', 'data' => ['allowed' => true]])
                        : Http::response(['code' => 'FEATURE_NOT_IN_PLAN', 'message' => '当前套餐不包含这个功能', 'data' => ['feature' => $f]], 403);
                }

                return Http::response(['code' => 'OK', 'data' => []]);
            },
            '*' => Http::response(['ok' => true]),
        ]);
    }
}
