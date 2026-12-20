<?php

namespace Tests\E2E;

/**
 * 链路①（自营）：上架 → 购买 → 安装 → 到期 → 续费 → 升级 → 回滚。全部经真实的 market / billing / installer / company / forms / workflow / print。
 *   上架：平台建商品（订阅 + 托管 SKU）→ 从平台企业 1 的「安全管理」系统打包（installer package_export，真读租户库）→ 提审 → 机审（package_verify）
 *        → 审核沙箱冒烟（smoke_install：company-service 真建沙箱企业 → 真装 → G5 回环 → 撤销 → 销毁）→ 双人人审 → 签名（Ed25519）→ 上架。
 *   购买：买家 22 确认订单（服务端定价）→ 下单（market → billing 建单）→ billing 余额付款 → billing 外发回调 → market 反查已付 → 发订阅授权。
 *   安装：安装令牌 → installer install 任务（验签、安装令牌回查 market）→ HttpProductionWriter 写进 22 的租户库 → 事件回投 market。
 *   到期：改临时库里的到期时间模拟时间流逝 → license:sweep：ACTIVE → GRACE → READONLY（派 license_enforce）→ SUSPENDED。
 *   续费：renew 下单 → billing 付款回调 → 授权恢复 ACTIVE（派 license_enforce restore）。
 *   升级：平台再打 1.1.0（加一个字段）→ 审核 → 上架 → 买家 upgrade（托管覆盖）→ 字段到了 22 的表单定义。
 *   回滚：rollback → 回到 1.0.0 的定义。
 */
final class SelfOperatedChainTest extends E2ETestCase
{
    private const BUYER = 22;

    /** 买家 22 的超管（seed_tenants：iam 7 = 平台用户 2207，super_admin）；上游写表单要求操作人是本企业超管 */
    private const OP = 2207;

    public function test_self_operated_chain(): void
    {
        $sys = (int) $this->seedInfo()['systems']['1']['app'];

        // ---------- 上架 ----------
        $cat = $this->ok($this->adm('POST', 'categories', ['kind' => 'BACK', 'code' => 'e2e-safety', 'name' => '安全生产']), '建后台类目');
        $prod = $this->ok($this->adm('POST', 'products', ['product_type' => 'APP_SYSTEM', 'code' => 'com.platform.e2e.safety', 'title' => '安全隐患管理（E2E）', 'subtitle' => '隐患登记、审批、看板',
            'description' => '<p>端到端测试商品</p>', 'media' => ['a.png', 'b.png', 'c.png'], 'back_category_id' => (int) $cat['id'], 'install_mode' => 'MANAGED']), '建自营商品');
        $pid = (int) $prod['id'];
        $sku = $this->ok($this->adm('POST', "products/{$pid}/skus", ['name' => '年订阅', 'pricing_mode' => 'SUBSCRIPTION', 'install_mode' => 'MANAGED', 'period_months' => 12, 'list_price_cents' => 36000]), '建订阅 SKU');
        $skuId = (int) $sku['id'];
        // 部门占位：平台源系统「区域负责人」字段的可选范围限定到本企业部门 501（安环部）→ 上架包里清空成占位，安装向导绑买家自己的部门
        $this->setDeptScope(1, $sys, 'area', 'area_manager', [501]);
        $vid = $this->release($pid, $sys, '1.0.0');
        $this->assertSame('ON_SALE', $this->val('market', 'SELECT status FROM mkt_products WHERE id = ?', [$pid]));
        $signed = (string) $this->val('market', 'SELECT package_sha256 FROM mkt_product_versions WHERE id = ?', [$vid]);
        $this->assertSame(64, strlen($signed));
        $this->assertNotEmpty($this->val('installer', 'SELECT key_id FROM pkg_signatures WHERE blob_sha256 = ?', [$signed]), '上架的是 installer 签过名的包（Ed25519）');

        // 部门占位（manifest.departments，安装向导要绑的清单）：本源系统没有部门引用时为空，部门占位 + 向导绑定这一项由 DeptWizard 段落另验
        $deptKeys = array_column((array) (json_decode((string) $this->val('market', 'SELECT manifest_json FROM mkt_product_versions WHERE id = ?', [$vid]), true)['departments'] ?? []), 'key');

        // ---------- 购买 ----------
        $this->fund(self::BUYER, 100000);
        $o = $this->order(self::BUYER, [['sku_id' => $skuId, 'qty' => 1, 'pay_cents' => 1]]);
        $this->assertSame(36000, (int) $o['_quote']['totals']['pay_cents'], '价格只信服务端（前端塞的 pay_cents 被忽略）');
        $mno = (string) $o['order_no'];
        $bno = (string) $this->val('market', 'SELECT billing_order_no FROM mkt_orders WHERE order_no = ?', [$mno]);
        $this->assertNotSame('', $bno, 'market 在 billing 建了单');
        $this->assertSame(0, (int) $this->val('market', 'SELECT COUNT(*) FROM lic_licenses WHERE company_id = ?', [self::BUYER]), '未付款不发授权');
        $this->payInBilling(self::BUYER, $bno);
        $this->artisan('billing', 'billing:market-outbox');
        $lic = $this->one('market', 'SELECT * FROM lic_licenses WHERE company_id = ? AND product_id = ?', [self::BUYER, $pid]);
        $this->assertNotNull($lic, 'billing 回调 → market 反查已付 → 发授权');
        $this->assertSame('SUBSCRIPTION', $lic['type']);
        $this->assertSame('MANAGED', $lic['mode']);
        $this->assertSame('ACTIVE', $lic['state']);
        $lid = (int) $lic['id'];
        $this->assertSame('PAID', $this->val('billing', 'SELECT status FROM orders WHERE order_no = ?', [$bno]));
        // 跨企业：23 看不到 22 的订单、授权
        $this->assertSame(404, $this->mkt('GET', "orders/{$mno}", null, 23)[0]);
        $this->assertSame(404, $this->mkt('GET', "licenses/{$lid}", null, 23)[0]);
        // 委托会话不能买、装、退（MZ15）
        $this->assertSame(403, $this->http('POST', self::env('E2E_MARKET_URL').'/api/v1/market/licenses/'.$lid.'/install', [], $this->gwHeaders(self::BUYER, 10, 'super_admin', false, 77))[0]);

        // ---------- 安装 ----------
        $bindings = ['role:director' => [['id' => 7, 'name' => '王五']], 'role:safety' => [['id' => 8, 'name' => '赵六']]];
        $this->assertNotEmpty($deptKeys, '部门引用变成了占位（manifest.departments）');
        foreach ($deptKeys as $k) {
            $bindings[$k] = [502]; // 买家 22 的「生产部」
        }
        $inst = $this->ok($this->mkt('POST', "licenses/{$lid}/install", ['target' => ['kind' => 'new_system'], 'bindings' => $bindings], self::BUYER, self::OP), '发起安装');
        $taskId = (string) ($inst['task_id'] ?? '');
        $this->assertNotSame('', $taskId);
        $this->pump();
        $t = $this->ok($this->mkt('GET', "tasks/{$taskId}"), '查进度（market 代理 installer，MZ14）');
        $this->assertSame('SUCCEEDED', strtoupper((string) $t['status']), json_encode($t, JSON_UNESCAPED_UNICODE));
        $installation = $this->one('market', 'SELECT * FROM lic_installations WHERE license_id = ? ORDER BY id DESC LIMIT 1', [$lid]);
        $this->assertNotNull($installation, 'installation.succeeded 事件回投到 market');
        $iid = (string) $installation['installation_id'];
        $sys22 = (int) $this->val('t22', 'SELECT MAX(id) FROM system_apps');
        $this->assertGreaterThan(0, $sys22, '22 的租户库里有了新系统（真 company-service 写的）');
        $this->assertSame('ACTIVE', $this->val('installer', 'SELECT status FROM ins_installations WHERE id = ?', [(int) $iid]));
        $this->assertTrue($this->formHas(self::BUYER, '"customScopeDepts":[502]'), '向导绑定的部门 502 写回了 22 的表单定义（部门占位 → 本企业部门）');
        $this->assertFalse($this->formHas(self::BUYER, '"customScopeDepts":[501]'), '源企业部门 id 不进客户企业');
        $this->assertNotEmpty($this->stubCalls('/cache-bust'), '授权 / 安装变化后 market 作废网关快照');

        // MANAGED 无理由退款的「数据量」口：market → installer data-volume → forms 市场实例口（真 forms-service、真 Mongo 租户库）
        $vol = $this->http('GET', self::env('E2E_INSTALLER_URL').'/api/v1/internal/installer/market/installations/'.$iid.'/data-volume', ['company_id' => self::BUYER, 'limit' => 21],
            ['X-Installer-Internal-Token' => self::env('E2E_INSTALLER_MARKET_TOKEN'), 'X-Service-Name' => 'market-service']);
        $this->assertSame(200, $vol[0], '数据量：'.json_encode($vol[1], JSON_UNESCAPED_UNICODE));
        $this->assertSame(0, (int) ($vol[1]['data']['total_rows'] ?? -1), '刚装好的系统业务数据 0 行（≤20 行可无理由退）：'.json_encode($vol[1], JSON_UNESCAPED_UNICODE));
        $this->assertNotEmpty($vol[1]['data']['forms'] ?? [], '按表单逐张数过（forms 市场实例口真查了 Mongo）');
        $this->assertSame(404, $this->http('GET', self::env('E2E_INSTALLER_URL').'/api/v1/internal/installer/market/installations/'.$iid.'/data-volume', ['company_id' => 23],
            ['X-Installer-Internal-Token' => self::env('E2E_INSTALLER_MARKET_TOKEN'), 'X-Service-Name' => 'market-service'])[0], '别的企业查不到这次安装的数据量');

        // ---------- 到期 ----------
        $past = date('Y-m-d H:i:s', time() - 60);
        $this->exec('market', 'UPDATE lic_licenses SET expires_at = ? WHERE id = ?', [$past, $lid]);
        $this->artisan('market', 'license:sweep');
        $this->assertSame('GRACE', $this->val('market', 'SELECT state FROM lic_licenses WHERE id = ?', [$lid]));
        $this->exec('market', 'UPDATE lic_licenses SET grace_ends_at = ? WHERE id = ?', [$past, $lid]);
        $this->artisan('market', 'license:sweep');
        $this->assertSame('READONLY', $this->val('market', 'SELECT state FROM lic_licenses WHERE id = ?', [$lid]));
        $this->pump();
        $enf = $this->one('installer', "SELECT status, payload FROM installer_tasks WHERE kind = 'license_enforce' ORDER BY id DESC LIMIT 1");
        $this->assertNotNull($enf, 'READONLY 派了 license_enforce');
        $this->assertSame('SUCCEEDED', $enf['status'], (string) json_encode($enf, JSON_UNESCAPED_UNICODE));
        $snap = $this->http('GET', self::env('E2E_MARKET_URL').'/api/v1/internal/market/runtime-snapshot', ['company_id' => self::BUYER], ['X-Market-Internal-Token' => self::env('E2E_MARKET_INTERNAL_TOKEN'), 'X-Service-Name' => 'gateway']);
        $this->assertSame(200, $snap[0]);
        $this->assertStringContainsString('READONLY', json_encode($snap[1]), '运行时快照给网关的状态是只读');
        $this->exec('market', 'UPDATE lic_licenses SET readonly_ends_at = ? WHERE id = ?', [$past, $lid]);
        $this->artisan('market', 'license:sweep');
        $this->assertSame('SUSPENDED', $this->val('market', 'SELECT state FROM lic_licenses WHERE id = ?', [$lid]));
        $this->pump();

        // ---------- 续费 ----------
        $rq = $this->ok($this->mkt('POST', "licenses/{$lid}/renew", ['qty' => 1]), '续费确认');
        $this->assertNotEmpty($rq['submit_token'] ?? null, '续费可以提交：'.json_encode($rq, JSON_UNESCAPED_UNICODE));
        $rn = $this->ok($this->mkt('POST', 'orders', ['submit_token' => $rq['submit_token']]), '续费下单');
        $rno = (string) ($rn['order_no'] ?? '');
        $rbno = (string) $this->val('market', 'SELECT billing_order_no FROM mkt_orders WHERE order_no = ?', [$rno]);
        $this->assertNotSame('', $rbno, '续费单在 billing 建了 MARKET_RENEW 单：'.json_encode($rn, JSON_UNESCAPED_UNICODE));
        $this->assertSame('MARKET_RENEW', $this->val('billing', 'SELECT type FROM orders WHERE order_no = ?', [$rbno]));
        $this->payInBilling(self::BUYER, $rbno);
        $this->artisan('billing', 'billing:market-outbox');
        $this->pump();
        $l2 = $this->one('market', 'SELECT state, expires_at FROM lic_licenses WHERE id = ?', [$lid]);
        $this->assertSame('ACTIVE', $l2['state'], '续费后恢复');
        $this->assertGreaterThan(date('Y-m-d H:i:s', time() + 300 * 86400), (string) $l2['expires_at']);
        $restore = $this->one('installer', "SELECT status FROM installer_tasks WHERE kind = 'license_enforce' ORDER BY id DESC LIMIT 1");
        $this->assertSame('SUCCEEDED', $restore['status']);

        // ---------- 升级 ----------
        $this->addField(1, $sys, 'area', 'fld_4', 'area_risk', '风险等级');
        $vid2 = $this->release($pid, $sys, '1.1.0');
        $prev = $this->ok($this->mkt('POST', "installations/{$iid}/upgrade-preview", ['version_id' => $vid2], self::BUYER, self::OP), '升级预览');
        $up = $this->ok($this->mkt('POST', "installations/{$iid}/upgrade", ['version_id' => $vid2], self::BUYER, self::OP), '升级');
        $this->pump();
        $ut = $this->ok($this->mkt('GET', 'tasks/'.(string) $up['task_id']), '升级进度');
        $this->assertSame('SUCCEEDED', strtoupper((string) $ut['status']), json_encode($ut, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($this->formHasField(self::BUYER, 'area_risk'), '新字段装进了 22 的表单定义（托管覆盖）：'.json_encode($prev, JSON_UNESCAPED_UNICODE));

        // ---------- 回滚 ----------
        $rb = $this->ok($this->mkt('POST', "installations/{$iid}/rollback", [], self::BUYER, self::OP), '回滚');
        $this->pump();
        $rt = $this->ok($this->mkt('GET', 'tasks/'.(string) $rb['task_id']), '回滚进度');
        $this->assertSame('SUCCEEDED', strtoupper((string) $rt['status']), json_encode($rt, JSON_UNESCAPED_UNICODE));
        $this->assertFalse($this->formHasField(self::BUYER, 'area_risk'), '回滚后最新定义里没有升级加的字段');

        // ---------- 托管无理由退（数据量口 ≤20 行 → 直接进退款审核，billing 建待审退款单，按行拆）----------
        $as = $this->mkt('POST', 'after-sales', ['order_no' => $mno, 'kind' => 'MANAGED_NO_REASON', 'line_nos' => [1], 'reason' => '端到端：不需要了']);
        $this->assertSame(200, $as[0], '托管无理由退：'.json_encode($as[1], JSON_UNESCAPED_UNICODE));
        $this->assertSame('REFUND_REVIEW', $as[1]['data']['status'] ?? null, json_encode($as[1], JSON_UNESCAPED_UNICODE));
        $this->artisan('market', 'market:outbox');
        $ref = $this->one('billing', 'SELECT status, amount_cents, `lines`, reason_kind FROM market_refunds WHERE order_no = ? ORDER BY id DESC LIMIT 1', [$bno]);
        $this->assertNotNull($ref, 'billing 收到退款申请（待双人审）');
        $this->assertSame('PENDING', $ref['status']);
        $this->assertNotEmpty(json_decode((string) $ref['lines'], true), '退款按行拆');
    }

    /** 平台：打包 → 提审 → 机审 + 冒烟 → 双人人审 → 签名 → 上架。返回版本 id */
    private function release(int $pid, int $sys, string $version): int
    {
        $b = $this->ok($this->adm('POST', "listing/products/{$pid}/build", ['version' => $version, 'system_id' => $sys,
            'roles' => [['key' => 'role:director', 'name' => '安全总监', 'members' => [2]], ['key' => 'role:safety', 'name' => '安全员', 'members' => [3]]]]), '打包 '.$version);
        $this->pump();
        $vid = (int) $this->val('market', 'SELECT id FROM mkt_product_versions WHERE product_id = ? AND version = ?', [$pid, $version]);
        $build = $this->one('market', 'SELECT status, error, package_sha256 FROM mkl_builds WHERE version_id = ?', [$vid]);
        $this->assertSame('DONE', $build['status'], '打包 '.$version.'：'.json_encode([$build, $b], JSON_UNESCAPED_UNICODE));
        $this->ok($this->adm('POST', "listing/products/{$pid}/submit", ['version_id' => $vid]), '提审 '.$version);
        $this->pump();
        $rv = $this->one('market', 'SELECT id, status, flags, reason_code FROM mkl_reviews WHERE version_id = ? ORDER BY id DESC LIMIT 1', [$vid]);
        $this->assertSame('MANUAL', $rv['status'], '机审 + 冒烟通过后等人审：'.json_encode($rv, JSON_UNESCAPED_UNICODE));
        $rid = (int) $rv['id'];
        $r1 = $this->adm('POST', "reviews/{$rid}/approve", ['note' => 'e2e'], 900);
        $this->assertSame(409, $r1[0], '平台自营的审核要第二个人：'.json_encode($r1[1], JSON_UNESCAPED_UNICODE));
        $this->ok($this->adm('POST', "reviews/{$rid}/approve", ['note' => 'e2e'], 901), '第二人审核通过');
        $this->pump();
        $v = $this->one('market', 'SELECT review_status, package_sha256 FROM mkt_product_versions WHERE id = ?', [$vid]);
        $this->assertSame('RELEASED', $v['review_status'], '签名完成后版本发布：'.json_encode([$this->one('market', 'SELECT stage, status, sign_task_id FROM mkl_reviews WHERE id = ?', [$rid]),
            $this->one('installer', "SELECT task_id, status, tries, last_error FROM ins_task_events WHERE type = 'sign.done' ORDER BY id DESC LIMIT 1")], JSON_UNESCAPED_UNICODE));
        $st = (string) $this->val('market', 'SELECT status FROM mkt_products WHERE id = ?', [$pid]);
        if ($st !== 'ON_SALE') {
            $this->ok($this->adm('POST', "products/{$pid}/status", ['to' => 'ON_SALE', 'reason' => 'e2e 上架']), '上架');
        }

        return $vid;
    }

    /** 在平台源系统的某张表单上加一个字段（模拟平台改了系统、要出新版本；直写 1 号企业的定义 = 「平台在设计器里改了」） */
    private function addField(int $company, int $sys, string $col, string $after, string $code, string $label): void
    {
        $this->tinker('installer', '
            require_once getenv("E2E_KIT_DIR")."/tests/Support/EmulatedWriter.php"; require_once getenv("E2E_KIT_DIR")."/tests/Support/Fixture.php";
            $tc = app(App\Tenant\TenantConnections::class); $db = $tc->db('.$company.'); $docs = $tc->docs('.$company.');
            $seed = json_decode(file_get_contents(getenv("E2E_WORK")."/run/seed.json"), true)["systems"]["'.$company.'"];
            $w = new Jdy2\TenantKit\Tests\Support\EmulatedWriter($db, $docs, '.$company.', new Jdy2\TenantKit\Store\TableNames(false, true), templateApp: 1);
            $colId = (int) $seed["'.$col.'"];
            $names = new Jdy2\TenantKit\Store\TableNames(false, true);
            $row = $db->select("SELECT mongo_object_id FROM ".$names->definitions('.$sys.')." WHERE system_id = ? AND column_id = ? ORDER BY id DESC LIMIT 1", ['.$sys.', $colId])[0];
            $schema = $docs->findByIds($names->schemaCollection('.$sys.'), [(string) $row["mongo_object_id"]])[(string) $row["mongo_object_id"]]["schema"];
            $schema["fieldSchema"][] = Jdy2\TenantKit\Tests\Support\Fixture::field("fld_".(count($schema["fieldSchema"]) + 1), "'.$code.'", "input_text", "'.$label.'");
            $schema["formSchema"]["fieldCodeSeq"] = count($schema["fieldSchema"]);
            $w->createDefinition('.$sys.', $colId, $schema);
            echo "OK";');
    }

    private function setDeptScope(int $company, int $sys, string $col, string $fieldCode, array $depts): void
    {
        $this->tinker('installer', '
            require_once getenv("E2E_KIT_DIR")."/tests/Support/EmulatedWriter.php";
            $tc = app(App\Tenant\TenantConnections::class); $db = $tc->db('.$company.'); $docs = $tc->docs('.$company.');
            $colId = (int) json_decode(file_get_contents(getenv("E2E_WORK")."/run/seed.json"), true)["systems"]["'.$company.'"]["'.$col.'"];
            $names = new Jdy2\TenantKit\Store\TableNames(false, true);
            $row = $db->select("SELECT mongo_object_id FROM ".$names->definitions('.$sys.')." WHERE system_id = ? AND column_id = ? ORDER BY id DESC LIMIT 1", ['.$sys.', $colId])[0];
            $schema = $docs->findByIds($names->schemaCollection('.$sys.'), [(string) $row["mongo_object_id"]])[(string) $row["mongo_object_id"]]["schema"];
            foreach ($schema["fieldSchema"] as $i => $f) { if (($f["code"] ?? "") === "'.$fieldCode.'") { $ss = (array) ($f["specialSettings"] ?? []); $ss["scope"] = "custom"; $ss["customScopeDepts"] = '.json_encode($depts).'; $schema["fieldSchema"][$i]["specialSettings"] = $ss; } }
            (new Jdy2\TenantKit\Tests\Support\EmulatedWriter($db, $docs, '.$company.', $names, templateApp: 1))->createDefinition('.$sys.', $colId, $schema);
            echo "OK";');
    }

    private function formHas(int $company, string $needle): bool
    {
        $out = $this->tinker('installer', '
            $tc = app(App\Tenant\TenantConnections::class); $db = $tc->db('.$company.'); $docs = $tc->docs('.$company.');
            $apps = array_map(fn ($r) => (int) $r["id"], $db->select("SELECT id FROM system_apps"));
            $pkg = (new Jdy2\TenantKit\Reader\TenantReader($db, $docs))->read($apps);
            echo str_contains(json_encode($pkg->objects, JSON_UNESCAPED_UNICODE), '.var_export($needle, true).') ? "YES" : "NO";');

        return str_ends_with($out, 'YES');
    }

    private function formHasField(int $company, string $code): bool
    {
        $out = $this->tinker('installer', '
            $tc = app(App\Tenant\TenantConnections::class); $db = $tc->db('.$company.'); $docs = $tc->docs('.$company.');
            $apps = array_map(fn ($r) => (int) $r["id"], $db->select("SELECT id FROM system_apps"));
            $pkg = (new Jdy2\TenantKit\Reader\TenantReader($db, $docs))->read($apps);
            echo str_contains(json_encode($pkg->objects, JSON_UNESCAPED_UNICODE), "\"'.$code.'\"") ? "YES" : "NO";');

        return str_ends_with($out, 'YES');
    }
}
