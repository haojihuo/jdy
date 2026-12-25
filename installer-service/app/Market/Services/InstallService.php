<?php

namespace App\Market\Services;

use App\Market\Support\AccessMembersWriter;
use App\Market\Support\DesignAccess;
use App\Market\Support\Operator;
use App\Market\Ports\PortContext;
use App\Market\Ports\PortFactory;
use App\Market\Support\DeptPlaceholders;
use App\Market\Support\PackageRepository;
use App\Market\Support\UndoScope;
use App\Market\Support\UsageCheck;
use App\Support\InstallerException;
use App\Tasks\TaskContext;
use App\Tenant\TenantConnections;
use App\Tenant\WriterFactory;
use Jdy2\TenantKit\Mapping\FieldMapper;
use Jdy2\TenantKit\Portable\PackageInstaller;
use Jdy2\TenantKit\Portable\PortablePackage;
use Jdy2\TenantKit\Portable\TemplateInstaller;
use Jdy2\TenantKit\Reader\TenantReader;

/**
 * 一次安装（M3 §4.3 四种形态里的单包部分；组合安装由 BundleInstallHandler 逐个调本类）。
 *
 * 规格 $s：
 *   company_id, operator_id, package_sha256, version_id?, license_id?, mode (COPY|MANAGED), sandbox (审核沙箱 / 试装),
 *   require_signed（默认 true：安装前必验签；只有审核通道的冒烟可装草稿包）,
 *   target {kind: new_system|into_system|onto_form|tool, system_id?, parent_column_id?, as_group?, column_id?（onto_form 的目标表单栏目）, enable?, add_missing?},
 *   bindings {role:x: [{id,name}], dept:dN: [部门 id…]}, dept_bindings（同 dept:* 的另一种写法）, field_map {需求键: 目标字段 id}, option_overrides, name, gray_release?
 * 返回 {status: succeeded|partial|failed, installation_id, installed_keys, system_id, tool_ids, errors, todo, rollback?, journal}
 *
 * 补偿日志逐条落库（TaskContext::saveJournal + ins_installations.journal_json）：worker 被杀时 recover() 按它回滚，生产不会停在半装状态。
 */
class InstallService
{
    public function __construct(
        private readonly TenantConnections $tenants,
        private readonly WriterFactory $writers,
        private readonly PackageRepository $repo,
        private readonly PortFactory $ports,
        private readonly Installations $installations,
    ) {}

    public function install(TaskContext $ctx, array $s, ?int $installationId = null): array
    {
        $company = (int) $s['company_id'];
        $operator = (int) ($s['operator_id'] ?? 0);
        $read = $this->repo->read((string) $s['package_sha256'], (bool) ($s['require_signed'] ?? true));
        /** @var PortablePackage $pkg */
        $pkg = $read['package'];
        $kind = $pkg->kind();
        $target = (array) ($s['target'] ?? []);
        $tk = $this->targetKind($kind, (string) ($target['kind'] ?? ''));
        if ($kind === 'bundle') {
            throw new InstallerException('VALIDATION_FAILED', '组合包要用 bundle_install', 422);
        }
        $this->guardTarget($company, $tk, $target, $operator, (bool) ($s['sandbox'] ?? false));
        if (empty($s['sandbox'])) {
            // 已经拿着企业锁：这里数的就是准数，两个安装不会一起挤进来
            $usage = app(UsageCheck::class);
            $usage->guard($company, $usage->demand($pkg, $tk), in_array($tk, ['into_system', 'onto_form'], true) ? (int) ($target['system_id'] ?? 0) : 0);
        }

        [$roleBindings, $deptBindings] = DeptPlaceholders::splitBindings((array) ($s['bindings'] ?? []));
        $deptBindings += (array) ($s['dept_bindings'] ?? []);
        $db = $this->tenants->db($company);
        $iamOperator = $this->iamUserId($db, $operator);
        $roleBindings = $this->defaultRoles($pkg, $roleBindings, $iamOperator);
        if (! empty($s['demo'])) {
            // MS2 试装：沙箱里没有真实成员，未绑定的角色按审核沙箱的占位成员补齐（只读演示，不发通知）
            foreach (array_values((array) ($pkg->manifest['roles'] ?? [])) as $i => $r) {
                $k = (string) ($r['key'] ?? '');
                if ($k !== '' && ($roleBindings[$k] ?? []) === []) {
                    $roleBindings[$k] = [['id' => ReviewSandbox::MEMBER_FLOOR + $i, 'name' => '演示成员 '.($i + 1)]];
                }
            }
        }
        $dept = DeptPlaceholders::apply($pkg, $deptBindings, DeptPlaceholders::companyDepartments($db));
        if (! empty($s['name']) && $pkg->has('sys') && $tk === 'new_system') {
            $pkg->objects['sys']['data']['name'] = mb_substr((string) $s['name'], 0, 50);
            $pkg->objects['sys']['name'] = mb_substr((string) $s['name'], 0, 50);
        }

        $instId = $installationId ?? $this->installations->create([
            'company_id' => $company, 'product_code' => (string) ($pkg->manifest['package']['id'] ?? ''), 'version' => (string) ($pkg->manifest['package']['version'] ?? ''),
            'version_id' => $s['version_id'] ?? null, 'package_sha256' => (string) $s['package_sha256'], 'license_id' => $s['license_id'] ?? null, 'target_kind' => $tk,
            'system_id' => in_array($tk, ['into_system', 'onto_form'], true) ? (int) ($target['system_id'] ?? 0) : 0,
            'anchor_ids_json' => json_encode(array_filter(['column_id' => $target['column_id'] ?? null, 'parent_column_id' => $target['parent_column_id'] ?? null])),
            'bindings_json' => json_encode($roleBindings, JSON_UNESCAPED_UNICODE), 'dept_bindings_json' => json_encode($deptBindings, JSON_UNESCAPED_UNICODE),
            'field_map_json' => json_encode((array) ($s['field_map'] ?? []), JSON_UNESCAPED_UNICODE), 'option_overrides_json' => json_encode((array) ($s['option_overrides'] ?? []), JSON_UNESCAPED_UNICODE),
            'mode' => strtoupper((string) ($s['mode'] ?? 'COPY')) === 'MANAGED' ? 'MANAGED' : 'COPY', 'sandbox' => (bool) ($s['sandbox'] ?? false),
            'demo' => (bool) ($s['demo'] ?? false), 'readonly' => (bool) ($s['readonly'] ?? false), 'trial_no' => isset($s['trial_no']) ? mb_substr((string) $s['trial_no'], 0, 40) : null,
            'created_by' => $operator, 'task_id' => (int) $ctx->task->id,
        ]);
        $pc = new PortContext($company, $operator, (int) $ctx->task->id, $instId, (bool) ($s['sandbox'] ?? false));
        $writer = AccessMembersWriter::wrap($this->writers->make($company, Operator::id($operator)), $company, Operator::id($operator));
        $registry = $this->ports->registry($pc);
        $assets = $this->ports->assets($pc);
        $journal = [];
        $log = function (string $msg, string $op, array $entry = []) use ($ctx, &$journal, $instId): void {
            $journal[] = $entry;
            $ctx->saveJournal($journal);
            $this->installations->update($instId, ['journal_json' => json_encode($journal, JSON_UNESCAPED_UNICODE)]);
            $ctx->log($msg, 'info', mb_substr($op, 0, 40));
        };
        $common = ['bindings' => $roleBindings, 'license_id' => $s['license_id'] ?? null, 'sandbox' => (bool) ($s['sandbox'] ?? false),
            'min_schedule_minutes' => (int) ($s['min_schedule_minutes'] ?? app(\App\Market\Support\PlanLimits::class)->scheduleMinutes($company)), 'installer_iam_user_id' => $iamOperator];

        $ctx->progress(20, '开始安装「'.($pkg->manifest['package']['name'] ?? $kind).'」（'.$tk.'）');
        if (in_array($kind, ['system', 'template.form'], true)) {
            $opt = $common + ['target' => $tk, 'tag' => 'mk'.$instId, 'option_overrides' => self::normalizeOptionOverrides($pkg, (array) ($s['option_overrides'] ?? []))];
            if ($tk === 'into_system') {
                $sys = (int) $target['system_id'];
                $opt += ['system_id' => $sys, 'parent_column_id' => (int) ($target['parent_column_id'] ?? 0), 'as_group' => (bool) ($target['as_group'] ?? ($kind === 'system')),
                    'existing' => $this->reader($company)->read([$sys]), 'gray_release' => (bool) ($s['gray_release'] ?? true)];
            } elseif (isset($s['gray_release'])) {
                $opt['gray_release'] = (bool) $s['gray_release'];
            }
            $res = (new PackageInstaller($registry, $assets))->install($pkg, $writer, $opt, $log);
        } else {
            $opt = $common;
            if ($kind !== 'ai_tool' || $tk === 'onto_form') {
                $sys = (int) ($target['system_id'] ?? 0);
                $col = (int) ($target['column_id'] ?? 0);
                $mapped = $this->fieldMap($company, $pkg, $sys, $col, (array) ($s['field_map'] ?? []), (bool) ($target['add_missing'] ?? false));
                $opt += ['system_id' => $sys, 'column_id' => $col, 'field_map' => $mapped['scope'], 'enable' => (bool) ($target['enable'] ?? false)] + $mapped['add'];
            }
            $res = (new TemplateInstaller($registry, $assets))->install($pkg, $writer, $opt, $log);
            $res += ['system_id' => (int) ($opt['system_id'] ?? 0), 'pending_publish' => []];
        }

        if (($res['status'] ?? '') === 'partial' && empty($s['sandbox']) && UsageCheck::refusedByQuota((array) ($res['errors'] ?? []))) {
            // 检查之后数量又被别处占掉：装了一半的全部撤掉，不留占着额度的半成品
            $rb = (new PackageInstaller($registry, $assets))->rollback((array) $res['journal'], UndoScope::limit($writer, (array) $res['journal']));
            $res = ['status' => 'failed', 'rollback' => $rb, 'installed_keys' => []] + $res;
        }

        $todo = [];
        foreach ($dept['unbound'] as $u) {
            $todo[] = ['kind' => 'department', 'key' => $u['key'], 'title' => '部门「'.$u['name'].'」没有绑定，相关设置为空，请在设计里补上', 'used_by' => $u['used_by']];
        }
        foreach ((array) ($res['errors'] ?? []) as $e) {
            if (($res['status'] ?? '') === 'partial') {
                $todo[] = ['kind' => 'retry', 'key' => (string) ($e['object_key'] ?? ''), 'title' => '「'.($e['object_key'] ?? '').'」没装上（'.mb_substr((string) ($e['message'] ?? ''), 0, 120).'），可在「我的应用」里点「修复」补装'];
            }
        }
        if (! empty($res['pending_publish'])) {
            $todo[] = ['kind' => 'go_live', 'key' => 'publish', 'title' => '新栏目目前只对安装人可见（灰度），确认无误后点「全员上线」'];
        }

        if (($res['status'] ?? '') === 'failed') {
            $rb = (array) ($res['rollback'] ?? []);
            $incomplete = (array) ($rb['incomplete_entries'] ?? []);
            $this->installations->residuals($instId, (int) $ctx->task->id, $company, $incomplete);
            $this->installations->update($instId, ['status' => $incomplete === [] ? 'ROLLED_BACK' : 'FAILED', 'todo_json' => json_encode($todo, JSON_UNESCAPED_UNICODE)]);
            $ctx->log('安装失败，已回滚'.($incomplete === [] ? '' : '（'.count($incomplete).' 项撤不掉，已进残留清理队列）'), 'error', 'rollback');

            return ['status' => 'failed', 'installation_id' => $instId, 'installed_keys' => [], 'system_id' => 0, 'tool_ids' => [], 'errors' => $res['errors'] ?? [],
                'todo' => $todo, 'rollback' => ['ok' => $incomplete === [], 'incomplete' => (array) ($rb['incomplete'] ?? [])], 'journal' => $journal];
        }

        $installed = (array) $res['installed_keys'];
        $sysId = (int) ($res['system_id'] ?? 0);
        $this->installations->saveObjects($instId, $installed, $pkg);
        $this->installations->update($instId, ['status' => $res['status'] === 'succeeded' ? 'ACTIVE' : 'PARTIAL', 'system_id' => $sysId,
            'journal_json' => json_encode($res['journal'], JSON_UNESCAPED_UNICODE), 'pending_publish_json' => json_encode(array_values((array) ($res['pending_publish'] ?? []))),
            'todo_json' => json_encode($todo, JSON_UNESCAPED_UNICODE)]);
        $tools = [];
        foreach ($installed as $logical) {
            if (str_starts_with((string) $logical, 'tool:')) {
                $tools[] = (int) substr((string) $logical, 5);
            }
        }
        $ctx->progress(95, '安装完成：'.$res['status'].'，'.count($installed).' 个对象'.($dept['applied'] > 0 ? '，回填部门 '.$dept['applied'].' 处' : ''));

        return ['status' => $res['status'], 'installation_id' => $instId, 'installed_keys' => $installed, 'system_id' => $sysId, 'tool_ids' => array_values(array_unique($tools)),
            'errors' => $res['errors'] ?? [], 'todo' => $todo, 'journal' => $res['journal'], 'package' => $pkg, 'departments_applied' => $dept['applied']];
    }

    /** 包种类 → 允许的安装形态（M3 §4.3） */
    public function targetKind(string $kind, string $want): string
    {
        $allowed = match ($kind) {
            'system' => ['new_system', 'into_system'],
            'template.form' => ['new_system', 'into_system'],
            'template.approval', 'template.print', 'template.dataflow' => ['onto_form'],
            'ai_tool' => ['tool', 'onto_form'],
            'bundle' => ['bundle'],
            default => [],
        };
        if ($allowed === []) {
            throw new InstallerException('PACKAGE_INVALID', '不认识的包种类 '.$kind, 422);
        }
        if ($want === '') {
            return $allowed[0];
        }
        if (! in_array($want, $allowed, true)) {
            throw new InstallerException('VALIDATION_FAILED', $kind.' 包不能按 '.$want.' 安装（可选：'.implode(' / ', $allowed).'）', 422, ['errors' => ['target.kind' => $allowed]]);
        }

        return $want;
    }

    /** 目标系统 / 表单存在（租户库只读）；托管系统不让装别人的东西（M3 §4.2） */
    /**
     * $operator / $sandbox：ME（S3）往已有系统里装时核操作人的设计权（沙箱 = 审核 / 试装，不核）。
     * $operator = null 表示调用方拿不到操作人（预检没带 user_id），只做结构检查，正式安装时再核。
     */
    public function guardTarget(int $company, string $tk, array $target, ?int $operator = null, bool $sandbox = false): void
    {
        if (! in_array($tk, ['into_system', 'onto_form'], true)) {
            return;
        }
        $sys = (int) ($target['system_id'] ?? 0);
        $db = $this->tenants->db($company);
        $ok = $sys > 0 && $db->select('SELECT id FROM '.$db->q('system_apps').' WHERE id = '.$sys) !== [];
        if (! $ok) {
            throw new InstallerException('INSTALL_PRECHECK_FAILED', '目标系统不存在', 412, ['items' => [['key' => 'target.system', 'level' => 'error', 'msg' => '目标系统不存在', 'fix_url' => null]]]);
        }
        if (\Illuminate\Support\Facades\DB::table('ins_installations')->where('company_id', $company)->where('system_id', $sys)->where('mode', 'MANAGED')->whereIn('status', Installations::LIVE)->exists()) {
            throw new InstallerException('INSTALL_PRECHECK_FAILED', '目标是托管系统，不能往里装别的模板', 412, ['items' => [['key' => 'target.managed', 'level' => 'error', 'msg' => '目标是托管系统，不能往里装别的模板', 'fix_url' => null]]]);
        }
        if (! $sandbox && $operator !== null && ! app(DesignAccess::class)->canDesign($company, $operator, $sys)) {
            throw new InstallerException('STAFF_FORBIDDEN', '你没有这个系统的设计权限，不能往里装', 403, ['items' => [['key' => 'target.design', 'level' => 'error', 'msg' => '你没有目标系统的设计权限（请超管或该系统的设计管理员安装）', 'fix_url' => null]]]);
        }
        if ($tk === 'onto_form') {
            $col = (int) ($target['column_id'] ?? 0);
            if ($col <= 0 || $db->select('SELECT id FROM '.$db->q('system_columns').' WHERE id = '.$col.' AND system_app_id = '.$sys) === []) {
                throw new InstallerException('INSTALL_PRECHECK_FAILED', '目标表单不存在', 412, ['items' => [['key' => 'target.form', 'level' => 'error', 'msg' => '目标表单不在这个系统里', 'fix_url' => null]]]);
            }
        }
    }

    /**
     * 字段映射（模板类）：FieldMapper 自动匹配 + 向导改选；缺必填字段时要么阻断，要么「自动补字段」。
     *
     * @return array{scope: array, add: array, map: array}
     */
    public function fieldMap(int $company, PortablePackage $pkg, int $sys, int $col, array $overrides, bool $addMissing): array
    {
        $requires = (array) ($pkg->manifest['requires']['fields'] ?? []);
        $form = $this->targetForm($company, $sys, $col);
        $m = (new FieldMapper())->map($requires, (array) ($form['fieldSchema'] ?? []), array_map('strval', $overrides));
        $add = [];
        if ($m['missing_required'] !== []) {
            if (! $addMissing) {
                throw new InstallerException('INSTALL_PRECHECK_FAILED', '目标表单缺少必填字段：'.implode('、', $m['missing_required']), 412,
                    ['items' => array_map(static fn ($k) => ['key' => 'field:'.$k, 'level' => 'error', 'msg' => '缺少字段 '.$k.'（可选「自动补字段」）', 'fix_url' => null], $m['missing_required'])]);
            }
            $seq = (int) ($form['formSchema']['fieldCodeSeq'] ?? 0);
            $add = ['add_fields' => (new FieldMapper())->addFields($requires, $m['missing_required'], $seq), 'target_schema' => $form];
        }

        return ['scope' => FieldMapper::scopeMap($m['map']), 'add' => $add, 'map' => $m];
    }

    public function targetForm(int $company, int $sys, int $col): array
    {
        $logical = $this->reader($company)->read([$sys]);
        $f = $logical->get('form:'.$col);

        return is_array($f) ? (array) $f['data'] : [];
    }

    public function reader(int $company): TenantReader
    {
        return new TenantReader($this->tenants->db($company), $this->tenants->docs($company), $this->tenants->names());
    }

    /** 没绑定的角色默认绑给安装人（M3 §4.2「未绑定的默认绑给安装人」）；成员 id 用 iam_user_id */
    public function defaultRoles(PortablePackage $pkg, array $bindings, int $iamOperator): array
    {
        foreach ((array) ($pkg->manifest['roles'] ?? []) as $r) {
            $k = (string) ($r['key'] ?? '');
            if ($k !== '' && (($bindings[$k] ?? []) === []) && $iamOperator > 0) {
                $bindings[$k] = [['id' => $iamOperator, 'name' => '安装人']];
            }
        }

        return $bindings;
    }

    /** 平台用户 id → 本企业成员 iam_user.id（查不到就原样用） */
    public function iamUserId(\Jdy2\TenantKit\Store\Db $db, int $userId): int
    {
        if ($userId <= 0 || ! $db->hasTable('iam_user')) {
            return $userId;
        }
        try {
            $r = $db->select('SELECT id FROM '.$db->q('iam_user').' WHERE user_id = '.$userId.' LIMIT 1');
        } catch (\Throwable) {
            return $userId;
        }

        return (int) ($r[0]['id'] ?? $userId);
    }

    /**
     * MKI：选项本地化入参两种写法都收（MF1 §4 与 kit Localizer 对齐）：
     *   kit 原生   {'form:x/code': [新标题…按原顺序]}                       —— 原样透传
     *   企业端向导 {'form:x' | 'x': {'code.原选项标题': '新标题'}}          —— 这里按包里字段的原选项顺序展开成上一种，没改的选项保留原标题
     * 包里找不到的表单 / 字段 / 选项直接忽略（Localizer 还会再校验 localizable 白名单）。
     */
    public static function normalizeOptionOverrides(PortablePackage $pkg, array $in): array
    {
        $out = [];
        foreach ($in as $k => $v) {
            $k = (string) $k;
            if (preg_match('#^form:[^/]+/.+$#', $k)) {
                $out[$k] = array_values((array) $v);

                continue;
            }
            if (! is_array($v)) {
                continue;
            }
            $formKey = str_starts_with($k, 'form:') ? $k : 'form:'.$k;
            $form = $pkg->has($formKey) ? $pkg->get($formKey) : null;
            if (! is_array($form)) {
                continue;
            }
            $byCode = [];
            foreach ($v as $ck => $label) {
                $pos = strpos((string) $ck, '.');
                if ($pos === false || trim((string) $label) === '') {
                    continue;
                }
                $byCode[substr((string) $ck, 0, $pos)][substr((string) $ck, $pos + 1)] = trim((string) $label);
            }
            foreach ((array) ($form['data']['fieldSchema'] ?? []) as $f) {
                $code = (string) ($f['code'] ?? '');
                if ($code === '' || ! isset($byCode[$code])) {
                    continue;
                }
                $old = array_values(array_map(static fn ($o) => is_array($o) ? (string) ($o['label'] ?? '') : (string) $o, (array) ($f['specialSettings']['options'] ?? [])));
                $out[$formKey.'/'.$code] = array_map(static fn ($l) => $byCode[$code][$l] ?? $l, $old);
            }
        }

        return $out;
    }
}
