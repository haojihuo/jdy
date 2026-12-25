<?php

namespace App\Market\Tests;

use App\Market\Tests\Support\FreezingWriters;
use App\Market\Tests\Support\RealRuleWriters;
use App\Tenant\WriterFactory;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/** 真跑一遍：装 1.0.0 → 客户改 → 预览 → 升级到 2.0.0 → 撤回。看板保存走企业服务真正的统计范围规则 */
class UpgradeDashboardScopeTest extends MarketTestBase
{
    private const HOW = '请到「组织权限 → 内部组织」把他的账号状态改回「正常」；或者到「基础设置 → CUBE系统设置」选中这个栏目，点「发布表单」，在「内部权限」里把他移出名单。处理好以后，回「我的应用」点「管理 → 检查更新 / 升级」再升一次';

    private RealRuleWriters $real;

    private int $sys;

    private int $board;

    /** @return array<string, array<string, mixed>> */
    public static function cases(): array
    {
        // 客户改什么、厂商改什么、装的时候有没有规则 → 用谁的图表、最后存着的统计范围、多不多一个栏目
        $c = static fn (?array $customer, ?array $vendor, string $chart, ?string $scope, bool $extra, bool $ruleAtInstall = true): array => compact('customer', 'vendor', 'chart', 'scope', 'extra', 'ruleAtInstall');

        return [
            '客户没动过，厂商改了图表' => $c(null, ['w' => 8], '新版', 'viewer', false),
            '客户没动过，厂商没改看板' => $c(null, null, '原来', 'viewer', false),
            '客户只改了统计范围，厂商改了图表' => $c(['scope' => 'all'], ['w' => 8], '原来', 'all', true),
            '客户只改了统计范围，厂商没改看板' => $c(['scope' => 'all'], null, '原来', 'all', false),
            '客户改了图表，厂商没改看板' => $c(['w' => 6], null, '客户', 'viewer', false),
            '客户和厂商都改了图表' => $c(['w' => 6], ['w' => 8], '客户', 'viewer', true),
            '老安装没动过，厂商改了图表' => $c(null, ['w' => 8], '新版', null, false, false),
            '老安装选了按查看人，厂商改了图表' => $c(['scope' => 'viewer'], ['w' => 8], '新版', 'viewer', false, false),
            '老安装没动过，厂商只明写按查看人' => $c(null, ['scope' => 'viewer'], '原来', 'viewer', false, false),
            '按查看人的，厂商明写按全部数据' => $c(null, ['w' => 8, 'scope' => 'all'], '原来', 'viewer', true),
            '老安装没动过，厂商明写按全部数据' => $c(null, ['w' => 8, 'scope' => 'all'], '原来', null, true, false),
        ];
    }

    /**
     * 列全：客户动过 / 没动过 × 厂商没改 / 只改图表 / 改成按全部数据 × 原栏目全员可见 / 只给几个人看。预期逐种写死，不推算。
     * opens / sideOpens = 升级后能打开原栏目 / 新栏目的人：71 超级管理员、72 名单里的普通员工、73 普通管理员、75 不在名单里的普通员工。
     *
     * @return array<string, array<string, mixed>>
     */
    public static function matrix(): array
    {
        $r = static fn (?array $customer, ?array $vendor, bool $few, string $chart, bool $extra, bool $allData, array $opens, array $sideOpens): array => [
            'customer' => $customer, 'vendor' => $vendor, 'chart' => $chart, 'scope' => 'viewer', 'extra' => $extra, 'ruleAtInstall' => true,
            'few' => $few, 'allData' => $allData, 'opens' => $opens, 'sideOpens' => $sideOpens,
        ];
        $touched = ['w' => 6];
        $charts = ['w' => 8];
        $all = ['scope' => 'all'];

        return [
            // 客户、厂商、只给几个人 → 原栏目用谁的图表、多不多新栏目、提示里说不说全部数据、谁能开原栏目、谁能开新栏目
            '01 没动过·厂商没改·全员' => $r(null, null, false, '原来', false, false, [71, 72, 73, 75], []),
            '02 没动过·厂商没改·几个人' => $r(null, null, true, '原来', false, false, [71, 72], []),
            '03 没动过·厂商改图表·全员' => $r(null, $charts, false, '新版', false, false, [71, 72, 73, 75], []),
            '04 没动过·厂商改图表·几个人' => $r(null, $charts, true, '新版', false, false, [71, 72], []),
            '05 没动过·厂商改成全部数据·全员' => $r(null, $all, false, '原来', true, true, [71, 72, 73, 75], [71]),
            '06 没动过·厂商改成全部数据·几个人' => $r(null, $all, true, '原来', true, true, [71, 72], [71]),
            '07 动过·厂商没改·全员' => $r($touched, null, false, '客户', false, false, [71, 72, 73, 75], []),
            '08 动过·厂商没改·几个人' => $r($touched, null, true, '客户', false, false, [71, 72], []),
            '09 动过·厂商改图表·全员' => $r($touched, $charts, false, '客户', true, false, [71, 72, 73, 75], [71]),
            '10 动过·厂商改图表·几个人' => $r($touched, $charts, true, '客户', true, false, [71, 72], [71]),
            '11 动过·厂商改成全部数据·全员' => $r($touched, $all, false, '客户', true, true, [71, 72, 73, 75], [71]),
            '12 动过·厂商改成全部数据·几个人' => $r($touched, $all, true, '客户', true, true, [71, 72], [71]),
        ];
    }

    #[DataProvider('cases')]
    #[DataProvider('matrix')]
    public function test_upgrade(?array $customer, ?array $vendor, string $chart, ?string $scope, bool $extra, bool $ruleAtInstall, ?bool $few = null, bool $allData = false, array $opens = [], array $sideOpens = []): void
    {
        $this->real = new RealRuleWriters($this->tenants);
        $this->app->instance(WriterFactory::class, $this->real);
        $this->people();
        [, $v1] = $this->release('1.0.0');
        $this->real->realRule = $ruleAtInstall;
        $ins = $this->installSigned($v1);
        $this->real->realRule = true;
        $this->assertSame('SUCCEEDED', $ins->status, json_encode($ins->result, JSON_UNESCAPED_UNICODE));
        $id = (int) $ins->result['installation_id'];
        $this->sys = (int) DB::table('ins_installations')->find($id)->system_id;
        $boards = $this->boards();
        $this->assertCount(1, $boards);
        $this->board = (int) $boards[0]['id'];
        $this->assertSame($ruleAtInstall ? 'viewer' : null, $this->schema()['globalSettings']['dataScope'] ?? null, '装完的样子不对，后面等于没测');
        $w0 = $this->schema()['widgets'][0]['style']['w'];

        if ($customer !== null) {
            $this->edit($this->real->make(self::TGT, 0), $this->sys, $this->board, $this->schema(), $customer);
        }
        if ($few !== null) {
            $this->real->make(self::TGT, 0)->publishPage($this->sys, $this->board, $this->definition(), [$few
                ? ['data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => [71, 72]]
                : ['data_scope' => 'manage_all', 'member_scope' => 'all', 'sort_order' => 0]]);
        }
        $before = $this->schema();
        $versions = $this->versions();
        $see = $this->emu(self::TGT)->currentPublishScopes($this->sys, $this->board);
        $few === null || $this->assertSame($few ? 'custom' : 'all', $see[0]['member_scope'] ?? null, '原栏目给谁看没设上，后面等于没测');

        // 厂商出 2.0.0：总有一处别的改动，看板按用例改
        $src = $this->emu(self::SRC);
        $src->renameColumn($this->ids['app'], $this->ids['hazard'], '隐患排查登记');
        if ($vendor !== null) {
            $old = json_decode((string) $this->tenants->db(self::SRC)->first('SELECT schema_json FROM dashboard_definitions ORDER BY id DESC LIMIT 1')['schema_json'], true);
            $this->assertArrayNotHasKey('dataScope', $old['globalSettings'] ?? []);
            $this->edit($src, $this->ids['app'], $this->ids['board'], $old, $vendor);
        }
        [, $v2] = $this->release('2.0.0');

        $pv = $this->run_('upgrade', self::TGT, ['installation_id' => $id, 'preview' => true, 'package_sha256' => $v2]);
        $this->assertSame('SUCCEEDED', $pv->status, json_encode($pv->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame($extra, str_contains((string) json_encode($pv->result['buckets']['kept'], JSON_UNESCAPED_UNICODE), '看板（2.0.0）'), json_encode($pv->result['buckets'], JSON_UNESCAPED_UNICODE));
        $this->assertSame([$before, $versions], [$this->schema(), $this->versions()], '预览不写库');

        $tok = $this->market->issue('up-1', self::TGT, 5, $v2, 'COPY', 10);
        $up = $this->run_('upgrade', self::TGT, ['installation_id' => $id, 'install_token' => $tok], ['license_id' => 5, 'package_sha256' => $v2, 'version_id' => 10]);
        $this->assertSame('SUCCEEDED', $up->status, json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('2.0.0', DB::table('ins_installations')->find($id)->version);

        $after = $this->schema();
        $this->assertSame(['原来' => $w0, '客户' => 6, '新版' => 8][$chart], $after['widgets'][0]['style']['w'], '用错了图表');
        $this->assertSame($scope, $after['globalSettings']['dataScope'] ?? null, '统计范围不对');
        $this->assertSame($see, $this->emu(self::TGT)->currentPublishScopes($this->sys, $this->board), '原栏目给谁看，升级不该动');
        if ($chart === '客户' || ($chart === '原来' && $scope === ($before['globalSettings']['dataScope'] ?? null))) {
            $this->assertSame([$before, $versions], [$after, $this->versions()], '客户的看板一个字都不该动，也不该多存一版');
        }
        $boards = $this->boards();
        $this->assertSame($extra ? ['安全看板', '安全看板（2.0.0）'] : ['安全看板'], array_column($boards, 'name'));
        if ($extra) {
            $this->assertSame($vendor['w'] ?? $w0, $this->schema((int) $boards[1]['id'])['widgets'][0]['style']['w'], '新版放在多出来的栏目里');
            $this->onlyAdmins((int) $boards[1]['id'], $up->result, ($vendor['scope'] ?? '') === 'all');
        } else {
            $this->assertSame([], $up->result['notices']);
        }
        if ($few !== null) {
            $this->assertSame($allData, ($vendor['scope'] ?? '') === 'all' && $extra);
            $this->assertSame($extra ? ($allData ? 'all' : 'viewer') : null, $extra ? $this->schema((int) $boards[1]['id'])['globalSettings']['dataScope'] : null, '新栏目的统计范围');
            $this->dump((string) $this->dataName(), ['side' => $extra ? (int) $boards[1]['id'] : null, 'opens' => $opens, 'side_opens' => $sideOpens, 'scope' => $scope, 'side_scope' => $allData ? 'all' : 'viewer']);
        }

        $rb = $this->run_('upgrade_rollback', self::TGT, ['installation_id' => $id]);
        $this->assertSame('SUCCEEDED', $rb->status, json_encode($rb->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame($before, $this->schema(), '撤回后和升级前一样');
        $this->assertSame($see, $this->emu(self::TGT)->currentPublishScopes($this->sys, $this->board), '撤回后给谁看也一样');
        $this->assertSame(['安全看板'], array_column($this->boards(), 'name'));
    }

    /**
     * 新栏目发给系统管理员时有人发不到。71、76、77 是在职超级管理员，72 是普通员工，74 离职。
     * members = 升级前已经能进这个系统的人；gets = 新栏目最后发给谁（空 = 没有发布）；who = 升级结果里那句话。
     *
     * @return array<string, array<string, mixed>>
     */
    public static function admins(): array
    {
        $r = static fn (int $admins, array $frozen, array $members, array $gets, string $who, ?string $failOn = null): array => compact('admins', 'frozen', 'members', 'gets', 'who', 'failOn');
        $hold = '先存着，没有发布，现在谁都打不开。';
        $ice = '账号已冻结。请先解冻，再把这个栏目给他看';
        $list = '加不进这个系统的「已授权人员」，因为里面有已冻结的员工。请先到「组织权限 → 系统管理」移除已冻结的员工，再把这个栏目给他看；他自己被冻结的，要先解冻';
        $all = [71, 72, 76, 77];

        return [
            '都没冻结' => $r(3, [], $all, [71, 76, 77], '只给系统管理员看'),
            '一位冻结' => $r(3, [76], $all, [71, 77], '只给系统管理员看，其中有 1 位没发到：'.$ice),
            '第一位冻结' => $r(3, [71], $all, [76, 77], '只给系统管理员看，其中有 1 位没发到：'.$ice),
            '两位冻结' => $r(3, [71, 77], $all, [76], '只给系统管理员看，其中有 2 位没发到：'.$ice),
            '全部冻结' => $r(3, [71, 76, 77], $all, [], $hold.'系统管理员里有 3 位没发到：'.$ice),
            '只有一位，冻结了' => $r(1, [71], $all, [], $hold.'系统管理员里有 1 位没发到：'.$ice),
            '冻结的管理员本来就进不了系统' => $r(3, [76], [72], [71, 77], '只给系统管理员看，其中有 1 位没发到：'.$list),
            '能进系统的人里有冻结的员工，没进过系统的管理员补不进去' => $r(3, [72], [71, 72], [71], '只给系统管理员看，其中有 2 位没发到：'.$list),
            '两种原因都有' => $r(3, [72, 71], [71, 72, 76], [76], '只给系统管理员看，其中有 1 位没发到：'.$ice.'；1 位没发到：'.$list),
            '没有在职的超级管理员' => $r(0, [], $all, [], $hold.'没找到系统管理员，请先设一位，再把这个栏目给他看'),
            '发布一直报错' => $r(3, [], $all, [], $hold.'系统管理员里有 3 位没发到：没发成（注入的故障：publishPage）。请稍后再把这个栏目给他看', 'publishPage'),
        ];
    }

    /** 能发到的都发到，发不到的说清楚；一位都发不到就先不发布，不能变成人人可见，也不让整次升级失败 */
    #[DataProvider('admins')]
    public function test_side_board_goes_to_admins_who_can_get_it(int $admins, array $frozen, array $members, array $gets, string $who, ?string $failOn): void
    {
        [$id, $upgrade, $w] = $this->ready($admins, $members, null, ['w' => 8, 'scope' => 'all']);
        $w->frozen = $frozen;
        $this->real->failOn = $failOn;
        $up = $upgrade();
        $this->real->failOn = null;
        $this->assertSame('SUCCEEDED', $up->status, json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('succeeded', $up->result['outcome'], json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $boards = $this->boards();
        $this->assertCount(2, $boards);
        $side = (int) $boards[1]['id'];
        $scopes = $this->emu(self::TGT)->currentPublishScopes($this->sys, $side);
        if ($gets === []) {
            $this->assertNull($scopes, '不该发布');
        } else {
            $this->assertCount(1, $scopes);
            $this->assertSame(['manage_all', 'custom', $gets], [$scopes[0]['data_scope'], $scopes[0]['member_scope'], $scopes[0]['iam_user_ids']]);
        }
        $this->assertSame(['「安全看板（2.0.0）」'.$who.'。新看板能看到全部数据，要给谁看请自己设'], $up->result['notices']);
        $this->assertContains($up->result['notices'][0], DB::table('installer_task_logs')->pluck('msg')->all());
        $db = $this->tenants->db(self::TGT);
        $this->assertSame(8, json_decode((string) $db->first('SELECT schema_json FROM dashboard_definitions WHERE column_id = ?', [$side])['schema_json'], true)['widgets'][0]['style']['w'], '内容存下了，管理员自己发布就能用');
        $this->assertSame([], array_diff($members, array_column($db->select('SELECT iam_user_id FROM sys_app_access_member WHERE system_app_id = ? AND status = 1', [$this->sys]), 'iam_user_id')), '原来能进系统的人一个都不能少');
        $rb = $this->run_('upgrade_rollback', self::TGT, ['installation_id' => $id]);
        $this->assertSame('SUCCEEDED', $rb->status, json_encode($rb->result, JSON_UNESCAPED_UNICODE));
        $this->assertCount(1, $this->boards());
    }

    /** 原栏目只给几个人看、其中有人被冻结：先拦下，企业库一个字没变，名单一个人没少；解冻或移出后照常升 */
    #[DataProvider('ways')]
    public function test_original_board_list_has_a_frozen_member(string $way): void
    {
        [$id, $upgrade, $w] = $this->ready(1, [71, 72, 75], [71, 72], ['w' => 8]);
        $before = $this->everything();
        $w->frozen = [72, 75];
        $up = $upgrade();
        $this->assertSame('UPGRADE_FROZEN_MEMBER', $up->result['error'] ?? null);
        $this->assertArrayNotHasKey('operator_only', $up->result, '不知道是谁点的，就不带名字');
        $this->assertNoNames($up);
        $up = $upgrade(701);
        $ins = DB::table('ins_installations')->find($id);
        $diff = $this->changed($before, $this->everything());
        if ($way === '解冻' && ($f = (string) getenv('JDY2_FROZEN_OUT')) !== '') {
            file_put_contents($f, json_encode(['任务' => $up->status, '结果' => $up->result, '实例状态' => $ins->status, '实例版本' => $ins->version, '企业库里变了的' => $diff], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
        $this->assertSame(['FAILED', 'UPGRADE_FROZEN_MEMBER'], [$up->status, $up->result['error'] ?? null], json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('这次没有升级，什么都没改。「安全看板」的可见名单里有 1 位已冻结的员工。'.self::HOW, $up->result['message']);
        $this->assertSame('这次没有升级，什么都没改。「安全看板」的可见名单里有 1 位已冻结的员工（员工72）。'.self::HOW, $up->result['operator_only']['message']);
        $this->assertSame(701, $up->result['operator_only']['user_id'], '带名字的只给点升级的那位');
        $this->assertNoNames($up);
        $this->assertSame([], $diff, '企业库每张表每一行都没变');
        $this->assertSame(['ACTIVE', '1.0.0', 0], [$ins->status, $ins->version, DB::table('ins_snapshots')->where('installation_id', $id)->count()]);

        $few = [71, 72];
        if ($way === '解冻') {
            $w->frozen = [75];
        } else {
            $few = [71];
            $this->real->make(self::TGT, 0)->publishPage($this->sys, $this->board, $this->definition(), [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => $few]]);
        }
        $up = $upgrade();
        $this->assertSame('SUCCEEDED/succeeded', $up->status.'/'.($up->result['outcome'] ?? ''), json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame($few, $this->emu(self::TGT)->currentPublishScopes($this->sys, $this->board)[0]['iam_user_ids']);
        $this->assertSame(8, $this->schema()['widgets'][0]['style']['w'] ?? null, '看板更新到了');
    }

    /** 员工名字只在给操作人的那句里：发给市场的、日志、步骤、列表上的失败代码都没有 */
    private function assertNoNames(object $up): void
    {
        $out = ['发件箱' => DB::table('ins_task_events')->where('task_id', $up->id)->pluck('payload_json')->all(), '市场收到的' => $this->market->ofType('installation.failed'),
            '日志' => DB::table('installer_task_logs')->where('task_id', $up->id)->pluck('msg')->all(), '步骤' => DB::table('ins_task_steps')->where('task_id', $up->id)->pluck('detail_json')->all(),
            '失败代码' => $up->error, '其它结果' => array_diff_key($up->result, ['operator_only' => 1])];
        $this->assertNotEmpty($out['日志']);
        $this->assertNotEmpty($out['市场收到的']);
        foreach ($out as $k => $v) {
            $this->assertStringNotContainsString('员工7', json_encode($v, JSON_UNESCAPED_UNICODE), $k.'里带了员工名字');
        }
    }

    /** @return array<string, array{string}> */
    public static function ways(): array
    {
        return ['解冻后再升' => ['解冻'], '移出名单后再升' => ['移出']];
    }

    /** 这次没动这个看板的，名单里有冻结的人也不耽误升级 */
    public function test_frozen_member_does_not_block_when_the_board_is_not_updated(): void
    {
        [, $upgrade, $w] = $this->ready(1, [71, 72], [71, 72], []);
        $w->frozen = [72];
        $up = $upgrade();
        $this->assertSame('SUCCEEDED/succeeded', $up->status.'/'.($up->result['outcome'] ?? ''), json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame([71, 72], $this->emu(self::TGT)->currentPublishScopes($this->sys, $this->board)[0]['iam_user_ids']);
    }

    /** 事先没问到（或查完才冻结）：企业服务在写的时候拦。整次撤回，显示失败、还是老版本，客户看得见的东西跟升级前一样；处理好再升一次就成 */
    #[DataProvider('ways')]
    public function test_frozen_member_found_only_while_writing(string $way): void
    {
        [$id, $upgrade, $w] = $this->ready(1, [71, 72], [71, 72], ['w' => 8]);
        $before = $this->everything();
        $seen = $this->seen();
        $w->frozen = [72];
        $w->known = false;
        $up = $upgrade();
        $ins = DB::table('ins_installations')->find($id);
        if ($way === '解冻' && ($f = (string) getenv('JDY2_FROZEN_OUT')) !== '') {
            file_put_contents($f.'.半路', json_encode(['任务' => $up->status, '结果' => $up->result, '实例状态' => $ins->status, '实例版本' => $ins->version, '企业库里变了的' => $this->changed($before, $this->everything())], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        }
        $this->assertSame(['FAILED', 'failed', 'ACTIVE', '1.0.0'], [$up->status, $up->result['outcome'] ?? null, $ins->status, $ins->version], json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertTrue($up->result['rollback']['ok'], json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame('升级没有成功，还是原来的 1.0.0 版，这次的改动已经全部撤回。没升上去的是「安全看板」：成员已冻结，不能授予权限。'.self::HOW, $up->result['message']);
        $this->assertNoNames($up);
        $this->assertSame([[], 1], [$this->market->ofType('installation.upgraded'), count($this->market->ofType('installation.failed'))], '应用市场那边收到的是失败，不是升好了');
        $this->assertSame($seen, $this->seen(), '栏目、最新表单、最新看板稿、正在用的看板、名单都跟升级前一样');

        $few = [71, 72];
        $w->known = true;
        if ($way === '解冻') {
            $w->frozen = [];
        } else {
            $few = [71];
            $this->real->make(self::TGT, 0)->publishPage($this->sys, $this->board, $this->definition(), [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => $few]]);
        }
        $up = $upgrade();
        $this->assertSame('SUCCEEDED/succeeded', $up->status.'/'.($up->result['outcome'] ?? ''), json_encode($up->result, JSON_UNESCAPED_UNICODE));
        $this->assertSame(['ACTIVE', '2.0.0'], [($ins = DB::table('ins_installations')->find($id))->status, $ins->version]);
        $this->assertSame($few, $this->emu(self::TGT)->currentPublishScopes($this->sys, $this->board)[0]['iam_user_ids']);
        $this->assertSame(8, $this->schema()['widgets'][0]['style']['w'] ?? null, '看板更新到了');
        $this->assertSame(1, count($this->boards()), '再升一次没有多出栏目');
    }

    /** 客户看得见的：系统现状（读法和升级同一个）+ 设计器里打开的最新看板稿 */
    private function seen(): array
    {
        $db = $this->tenants->db(self::TGT);
        $tree = array_map(static fn (array $o): array => [$o['type'], $o['name'], $o['parent'] ?? null, $o['data'] ?? null], $this->read(self::TGT, $this->sys)->objects);
        ksort($tree);

        return [json_encode($tree, JSON_UNESCAPED_UNICODE), $db->first('SELECT schema_json FROM dashboard_definitions WHERE column_id = ? ORDER BY version DESC, id DESC LIMIT 1', [$this->board])['schema_json'], $this->schema()];
    }

    private function changed(array $before, array $after): array
    {
        $diff = [];
        foreach ($before + $after as $t => $_) {
            if (($before[$t] ?? null) !== ($after[$t] ?? null)) {
                $diff[$t] = ['少了' => array_values(array_diff($before[$t] ?? [], $after[$t] ?? [])), '多了' => array_values(array_diff($after[$t] ?? [], $before[$t] ?? []))];
            }
        }

        return $diff;
    }

    /**
     * 装好 1.0.0、设好原栏目给谁看（null = 不动）、备好 2.0.0，返回 [安装号, 真升级, 冻结规矩]。
     *
     * @param  list<int>  $members  能进这个系统的人
     * @param  list<int>|null  $few  原栏目只给谁看
     * @return array{0: int, 1: callable(): object, 2: FreezingWriters}
     */
    private function ready(int $admins, array $members, ?array $few, array $vendor): array
    {
        $this->real = new RealRuleWriters($this->tenants);
        $w = new FreezingWriters($this->tenants, $this->real);
        $this->app->instance(WriterFactory::class, $w);
        $this->people($admins);
        [, $v1] = $this->release('1.0.0');
        $ins = $this->installSigned($v1);
        $this->assertSame('SUCCEEDED', $ins->status, json_encode($ins->result, JSON_UNESCAPED_UNICODE));
        $id = (int) $ins->result['installation_id'];
        $this->sys = (int) DB::table('ins_installations')->find($id)->system_id;
        $this->board = (int) $this->boards()[0]['id'];
        $db = $this->tenants->db(self::TGT);
        $db->exec('DELETE FROM sys_app_access_member');
        foreach ($members as $m) {
            $db->insert('sys_app_access_member', ['company_id' => self::TGT, 'system_app_id' => $this->sys, 'iam_user_id' => $m, 'status' => 1]);
        }
        if ($few !== null) {
            $this->real->make(self::TGT, 0)->publishPage($this->sys, $this->board, $this->definition(), [['data_scope' => 'manage_all', 'member_scope' => 'custom', 'sort_order' => 0, 'iam_user_ids' => $few]]);
        }
        $src = $this->emu(self::SRC);
        $src->renameColumn($this->ids['app'], $this->ids['hazard'], '隐患排查登记');
        $old = json_decode((string) $this->tenants->db(self::SRC)->first('SELECT schema_json FROM dashboard_definitions ORDER BY id DESC LIMIT 1')['schema_json'], true);
        $this->edit($src, $this->ids['app'], $this->ids['board'], $old, $vendor);
        [, $v2] = $this->release('2.0.0');
        $n = 0;

        // 令牌只能用一次，页面上每点一次升级都会换一张
        return [$id, function (int $op = 0) use ($id, $v2, &$n): object {
            $tok = $this->market->issue('up-'.(++$n), self::TGT, 5, $v2, 'COPY', 10);

            return $this->run_('upgrade', self::TGT, ['installation_id' => $id, 'install_token' => $tok, 'operator_id' => $op], ['license_id' => 5, 'package_sha256' => $v2, 'version_id' => 10]);
        }, $w];
    }

    /** 企业库里每张表的每一行（时间列不比），另外拎出正在用的看板正文 */
    private function everything(): array
    {
        $db = $this->tenants->db(self::TGT);
        $out = ['看板正文' => [(string) json_encode($this->schema(), JSON_UNESCAPED_UNICODE)]];
        foreach (array_column($db->select("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name"), 'name') as $t) {
            $out[$t] = array_map(static fn (array $r): string => (string) json_encode(array_diff_key($r, ['created_at' => 1, 'updated_at' => 1, 'published_at' => 1]), JSON_UNESCAPED_UNICODE), $db->select('SELECT * FROM "'.$t.'"'));
            sort($out[$t]);
        }

        return $out;
    }

    /** 企业 22 的人：71 超级管理员、72 普通员工、73 普通管理员、74 离职的超级管理员、75 另一个普通员工。$admins = 要几位在职超级管理员（多的是 76、77；0 = 71 也只是普通管理员） */
    private function people(int $admins = 1): void
    {
        $db = $this->tenants->db(self::TGT);
        // 测试底座自己也建了 iam_user（列少，还放了三位管理员）：换成这里要的，不然重名，人也对不上
        $db->exec('DROP TABLE IF EXISTS iam_user');
        $db->exec('DROP TABLE IF EXISTS sys_app_access_member');
        $db->exec('CREATE TABLE iam_user (id INTEGER PRIMARY KEY, company_id INTEGER, user_id INTEGER, display_name TEXT, permission_level TEXT, employment_status INTEGER, primary_dept_id INTEGER, deleted_at TEXT, created_at TEXT, updated_at TEXT)');
        $db->exec('CREATE TABLE sys_app_access_member (id INTEGER PRIMARY KEY AUTOINCREMENT, company_id INTEGER, system_app_id INTEGER, iam_user_id INTEGER, status INTEGER, granted_by INTEGER, created_at TEXT, updated_at TEXT)');
        foreach ([[71, 701, $admins > 0 ? 'super_admin' : 'admin', 1], [72, 702, 'employee', 1], [73, 703, 'admin', 1], [74, 704, 'super_admin', 2], [75, 705, 'employee', 1], ...array_slice([[76, 706, 'super_admin', 1], [77, 707, 'super_admin', 1]], 0, max(0, $admins - 1))] as [$i, $u, $level, $on]) {
            $db->insert('iam_user', ['id' => $i, 'company_id' => self::TGT, 'user_id' => $u, 'display_name' => '人'.$i, 'permission_level' => $level, 'employment_status' => $on]);
        }
    }

    /** 新栏目只发给系统管理员，升级结果和处理日志里都说清楚 */
    private function onlyAdmins(int $side, array $result, bool $allData): void
    {
        $this->assertSame([['data_scope' => 'manage_all', 'member_scope' => 'custom', 'iam_user_ids' => [71]]], array_map(
            static fn (array $s): array => array_intersect_key($s, ['data_scope' => 1, 'member_scope' => 1, 'iam_user_ids' => 1]), $this->emu(self::TGT)->currentPublishScopes($this->sys, $side)));
        $this->assertSame(['「安全看板（2.0.0）」只给系统管理员看。'.($allData ? '新看板能看到全部数据，' : '').'要给谁看请自己设'], $result['notices']);
        $this->assertContains($result['notices'][0], DB::table('installer_task_logs')->pluck('msg')->all());
    }

    /** 给了 JDY2_BOARD_DUMP 就把升级后的企业库和预期存出来，拿企业服务真程序、按不同的人再查一遍 */
    private function dump(string $name, array $expect): void
    {
        if (($dir = (string) getenv('JDY2_BOARD_DUMP')) === '') {
            return;
        }
        $no = substr($name, 0, 2);
        $this->assertMatchesRegularExpression('/^\d\d$/', $no);
        $db = $this->tenants->db(self::TGT);
        foreach ([71, 72, 73, 75] as $i) {
            $db->insert('sys_app_access_member', ['company_id' => self::TGT, 'system_app_id' => $this->sys, 'iam_user_id' => $i, 'status' => 1]);
        }
        $this->real->off(self::TGT);
        mkdir($dir.'/'.$no);
        $db->exec("VACUUM INTO '".$dir.'/'.$no."/company.sqlite'");
        file_put_contents($dir.'/'.$no.'/ids.json', json_encode(['name' => $name, 'company' => self::TGT, 'sys' => $this->sys, 'board' => $this->board] + $expect, JSON_UNESCAPED_UNICODE));
    }

    private function edit(object $w, int $app, int $col, array $schema, array $change): void
    {
        if (isset($change['w'])) {
            $schema['widgets'][0]['style']['w'] = $change['w'];
        }
        if (isset($change['scope'])) {
            $schema['globalSettings'] = ['dataScope' => $change['scope']] + ($schema['globalSettings'] ?? []);
        }
        $w->publishPage($app, $col, $w->createPageDefinition($app, $col, 'dashboard', $schema), null);
    }

    private function definition(int $col = 0): int
    {
        return (int) $this->tenants->db(self::TGT)->first('SELECT definition_id FROM form_publish WHERE system_app_id = ? AND column_id = ?', [$this->sys, $col ?: $this->board])['definition_id'];
    }

    /** 客户那边正在用的看板内容 */
    private function schema(int $col = 0): array
    {
        return json_decode((string) $this->tenants->db(self::TGT)->first('SELECT schema_json FROM dashboard_definitions WHERE id = ?', [$this->definition($col)])['schema_json'], true);
    }

    /** 原栏目存过几版（另放的新栏目不算） */
    private function versions(): int
    {
        return (int) $this->tenants->db(self::TGT)->first('SELECT COUNT(*) AS n FROM dashboard_definitions WHERE column_id = ?', [$this->board])['n'];
    }

    private function boards(): array
    {
        $cols = [];
        foreach ($this->read(self::TGT, $this->sys)->objects as $k => $o) {
            if ($o['type'] === 'column' && ($o['data']['node_type'] ?? '') === 'dashboard') {
                $cols[] = ['id' => (int) substr((string) $k, 4), 'name' => $o['name']];
            }
        }
        usort($cols, static fn ($a, $b) => $a['id'] <=> $b['id']);

        return $cols;
    }
}
