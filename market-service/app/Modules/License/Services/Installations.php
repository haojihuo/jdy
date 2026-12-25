<?php

namespace App\Modules\License\Services;

use App\Modules\Catalog\Services\Catalog;
use App\Modules\Catalog\Services\InstallGate;
use App\Modules\Core\Services\InstallerClient;
use App\Modules\Core\Services\Notifier;
use App\Modules\Core\Services\Outbox;
use App\Modules\Trade\Services\OrderLines;
use App\Modules\Refund\Services\FirstInstalls;
use App\Modules\Refund\Services\RefundPrep;
use App\Support\Clock;
use App\Support\MarketException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 安装与运维编排（契约 §5.3 §7.1-4，MZ14）：market 发安装令牌 → 调 MI 建任务 → installer-events 回来改授权实例与订单行。
 * 安装、升级、发授权 fail-closed：installer 不可用直接 503 UPSTREAM_UNAVAILABLE，不留半截状态。
 *   install($license, $body)            {target, bindings?, field_map?, option_overrides?, name?}；组合父授权 → bundle_install
 *   operate($installation, $op, $body)  upgrade_preview / upgrade / upgrade_rollback / repair / uninstall / bindings
 *   task($companyId, $taskId, $afterSeq) 进度代理：先校验任务属于本企业（网关不直通 installer）
 *   onInstallerEvent($type, $payload)    installer → market 事件（MarketEvents 'installer.*'，event_uid 幂等）
 */
final class Installations
{
    public const LIVE = ['INSTALLING', 'ACTIVE', 'PARTIAL'];

    public function __construct(
        private readonly InstallerClient $installer,
        private readonly Catalog $catalog,
        private readonly OrderLines $lines,
        private readonly Licenses $licenses,
        private readonly Notifier $notifier,
        private readonly Outbox $outbox,
        private readonly InstallGate $gate,
    ) {}

    public function install(object $l, int $userId, array $body): array
    {
        RefundPrep::assertNotHolding(DB::table('lic_licenses')->where('id', $l->id)->orWhere('parent_license_id', $l->id)->pluck('id')->all());
        if (! in_array($l->state, Licenses::RUNNABLE, true)) {
            throw MarketException::stateConflict((string) $l->state, Licenses::RUNNABLE, '授权不是生效状态，不能安装（请先续费）');
        }
        if ($l->parent_license_id !== null) {
            throw MarketException::validation(['license_id' => ['组合子项请从组合整体安装']]);
        }
        $family = DB::table('lic_licenses')->where('id', $l->id)->orWhere('parent_license_id', $l->id)->pluck('id')->all();
        $running = DB::table('lic_tasks')->where('license_id', $l->id)->whereIn('task_type', ['install', 'bundle_install'])->where('status', 'RUNNING')->value('task_id')
            ?? $this->installingTask($family);
        if ($running) {
            throw MarketException::installInProgress($running);
        }
        $live = DB::table('lic_installations')->where('license_id', $l->id)->whereIn('state', self::LIVE)->count();
        if ($live > 0) { // jdy2-close: count —— 系统已关闭的先恢复，已删除的不占名额
            $live = ShutSystems::countLive(DB::table('lic_installations')->where('license_id', $l->id)->whereIn('state', self::LIVE)->get(['system_ids']));
        }
        ShutSystems::assertTarget((int) request()->input('target.system_id', 0));
        if ($live >= max(1, (int) $l->max_instances)) {
            throw MarketException::stateConflict('INSTANCE_LIMIT', [], '这份授权已有在用的安装实例（一份授权同时只能装 '.$l->max_instances.' 个），要换装请先卸载');
        }
        foreach (DB::table('mkt_order_lines')->whereIn('license_id', $family)->where('status', 'INSTALL_FAILED')->get() as $line) {
            if (InstallRecovery::refunding($line)) {
                throw MarketException::stateConflict('REFUNDING', [], '这个应用正在退款，不能再安装');
            }
        }
        $children = DB::table('lic_licenses')->where('parent_license_id', $l->id)->whereIn('state', Licenses::RUNNABLE)->orderBy('id')->get();
        $kind = $children->isEmpty() ? 'install' : 'bundle_install';
        $items = [];
        foreach ($children->isEmpty() ? [$l] : $children->all() as $c) {
            $v = $this->versionFor($c);
            if ($v === null && ($line = DB::table('mkt_order_lines')->where('license_id', $c->id)->where('fulfill_type', 'INSTALL')->orderByDesc('id')->first()) !== null
                && ($why = app(\App\Modules\Refund\Services\Unavailable::class)->own($line)) !== null) {
                throw MarketException::stateConflict('NO_PACKAGE', [], '「'.$line->title.'」'.$why['text'].((int) $line->pay_cents > (int) $line->refunded_cents ? '。没装成功过的，可以在订单里申请全额退款' : ''));
            }
            if ($v === null || empty($v['package_sha256'])) {
                throw MarketException::stateConflict('NO_PACKAGE', [], '「'.($this->catalog->product((int) $c->product_id)['title'] ?? '').'」'.($this->boughtRecalled($c) ? '的这个版本已召回，暂时没有可安装的版本' : '还没有可安装的版本'));
            }
            $items[] = ['license_id' => (int) $c->id, 'product_id' => (int) $c->product_id, 'product_code' => $this->catalog->product((int) $c->product_id)['code'] ?? null,
                'version_id' => (int) $v['id'], 'package_sha256' => $v['package_sha256'], 'mode' => $c->mode,
                'install_token' => $this->issueToken($c, (int) $v['id'], (string) $v['package_sha256']), 'depends_on' => $this->dependsOn($c)];
        }
        $first = $items[0];
        // 键里带「第几次装」：同一次点击重复提交仍是同一个键；上次已经结束再装就是新键，否则 installer 会把旧的失败任务原样还回来，不会真装
        $attempt = DB::table('lic_tasks')->where('license_id', $l->id)->whereIn('task_type', InstallRecovery::TYPES)->where('status', '<>', 'RUNNING')->count();
        $idem = 'ins:'.$l->id.':'.($l->cas).':'.substr(hash('sha256', json_encode($body)), 0, 12).':a'.$attempt;
        $res = $this->installer->createTask([
            'task_type' => $kind, 'company_id' => (int) $l->company_id, 'license_id' => (int) $l->id,
            'version_id' => $kind === 'install' ? $first['version_id'] : null, 'package_sha256' => $kind === 'install' ? $first['package_sha256'] : null,
            'payload' => [
                'install_token' => $kind === 'install' ? $first['install_token'] : null, 'mode' => $l->mode, 'target' => (array) ($body['target'] ?? []),
                'bindings' => self::bindings($body['bindings'] ?? null), 'field_map' => (array) ($body['field_map'] ?? []), 'option_overrides' => (array) ($body['option_overrides'] ?? []),
                'name' => $body['name'] ?? null, 'children' => $kind === 'bundle_install' ? $items : null, 'operator_id' => $userId,
            ],
            'idempotency_key' => $idem,
        ]);
        $taskId = (string) ($res['task_id'] ?? '');
        if ($taskId === '') {
            throw MarketException::upstream('installer', 'installer 没有返回任务号');
        }
        $this->registerTask($taskId, $kind, (int) $l->company_id, (int) $l->id, $idem, $userId);
        foreach ($items as $it) {
            foreach (DB::table('mkt_order_lines')->where('license_id', $it['license_id'])->whereIn('status', ['TO_INSTALL', 'INSTALL_FAILED', 'BLOCKED'])->get() as $line) {
                $this->lines->mark((int) $line->id, 'INSTALLING', ['task_id' => $taskId, 'next_retry_at' => null, 'reason' => '开始安装']);
            }
        }
        if (DB::table('lic_tasks')->where('task_id', $taskId)->value('status') !== 'RUNNING' || (! empty($res['replayed']) && ! in_array(strtoupper((string) ($res['status'] ?? '')), ['PENDING', 'RUNNING', ''], true))) {
            // 拿回来的是已经结束的任务（上次请求超时过、或装得比登记快）：不会再有事件来，马上按它的结果收尾
            try {
                app(InstallRecovery::class)->reconcile($taskId);
            } catch (MarketException $e) {
                Log::warning('market.install_reconcile_failed', ['task_id' => $taskId, 'code' => $e->errorCode]); // 留给 sweep
            }
        }

        return ['task_id' => $taskId, 'task_type' => $kind];
    }

    /**
     * 安装绑定：角色键原样；部门占位 "dept:<key>" => [部门 id…] 原样透传给 installer（MI.md §4，install / bundle_install / repair 都认）。
     * 部门值只收正整数 id 列表，空列表 = 不绑（installer 会出 kind=department 的待办）。
     */
    public static function bindings(mixed $b): array
    {
        $out = [];
        foreach ((array) $b as $k => $v) {
            $k = (string) $k;
            if (str_starts_with($k, 'dept:')) {
                if (! preg_match('/^dept:[A-Za-z0-9_-]{1,32}$/', $k) || ! is_array($v)) {
                    throw MarketException::validation(['bindings' => ['部门绑定格式应为 "dept:<key>": [部门 id…]']]);
                }
                $out[$k] = array_values(array_unique(array_filter(array_map('intval', $v), fn ($x) => $x > 0)));

                continue;
            }
            $out[$k] = $v;
        }

        return $out;
    }

    public function operate(object $inst, object $l, int $userId, string $op, array $body): array
    {
        RefundPrep::assertNotHolding([(int) $l->id]);
        $map = ['upgrade-preview' => 'upgrade', 'upgrade' => 'upgrade', 'rollback' => 'upgrade_rollback', 'repair' => 'repair', 'uninstall' => 'uninstall', 'bindings' => 'repair'];
        $type = $map[$op] ?? throw MarketException::validation(['op' => ['不支持的操作']]);
        ShutSystems::assertOperable($inst, $op); // jdy2-close: operate
        if ($op === 'upgrade' || $op === 'upgrade-preview') {
            if (! in_array($l->state, Licenses::RUNNABLE, true)) {
                throw MarketException::stateConflict((string) $l->state, Licenses::RUNNABLE, '授权不是生效状态，不能升级');
            }
            if ($l->update_until !== null && $l->update_until < Clock::ts() && $l->type !== 'SUBSCRIPTION') {
                throw MarketException::stateConflict('UPDATE_EXPIRED', [], '更新支持期已过，可购买更新服务后再升级');
            }
            if ($l->mode === 'COPY' && ! app(\App\Modules\Core\Services\Features::class)->on('upgrade_merge') && $op === 'upgrade' && empty($body['as_new_copy'])) {
                throw MarketException::featureDisabled('upgrade_merge'); // T10：开关关时副本只能「重装成新副本」
            }
        }
        $running = DB::table('lic_tasks')->where('installation_id', $inst->installation_id)->where('status', 'RUNNING')->value('task_id');
        if ($running && $op !== 'upgrade-preview') {
            throw MarketException::installInProgress($running);
        }
        $v = in_array($op, ['upgrade', 'upgrade-preview'], true) ? $this->gate->current((int) $l->product_id) : null;
        if (in_array($op, ['upgrade', 'upgrade-preview'], true) && $v === null && ! empty($body['as_new_copy'])) {
            throw MarketException::stateConflict('NO_PACKAGE', [], '暂时没有可安装的版本'); // 另装一份也是新装：没有能装的版本就不派任务
        }
        if (in_array($op, ['upgrade', 'upgrade-preview'], true) && empty($body['as_new_copy']) && $inst->version_id
            && ($v === null || (int) $v['version_no'] < (int) ($this->catalog->version((int) $inst->version_id)['version_no'] ?? 0))) {
            throw new MarketException('NO_NEWER_VERSION', '没有更新的版本', 409); // 新版召回后当前版本退回旧版：不能把「升级」变成装回旧版
        }
        $idem = 'op:'.$inst->installation_id.':'.$op.':'.substr(hash('sha256', json_encode($body).($v['id'] ?? '')), 0, 12).':'.DB::table('lic_tasks')->where('installation_id', $inst->installation_id)->count();
        $res = $this->installer->createTask([
            'task_type' => $type, 'company_id' => (int) $l->company_id, 'license_id' => (int) $l->id, 'version_id' => $v['id'] ?? null, 'package_sha256' => $v['package_sha256'] ?? null,
            'payload' => ['installation_id' => $inst->installation_id, 'preview' => $op === 'upgrade-preview', 'mode' => $l->mode, 'bindings' => isset($body['bindings']) ? self::bindings($body['bindings']) : null,
                'decisions' => $body['decisions'] ?? null, 'uninstall_mode' => $body['mode'] ?? null, 'as_new_copy' => (bool) ($body['as_new_copy'] ?? false), 'operator_id' => $userId,
                'install_token' => $v ? $this->issueToken($l, (int) $v['id'], (string) $v['package_sha256']) : null],
            'idempotency_key' => $idem,
        ]);
        $taskId = (string) ($res['task_id'] ?? '');
        if ($op !== 'upgrade-preview' && $taskId !== '') {
            DB::table('lic_tasks')->insertOrIgnore(['task_id' => $taskId, 'task_type' => $type, 'company_id' => (int) $l->company_id, 'license_id' => (int) $l->id,
                'installation_id' => $inst->installation_id, 'idempotency_key' => $idem, 'status' => 'RUNNING', 'created_by' => $userId, 'created_at' => now(), 'updated_at' => now()]);
        }

        return $res + ['task_id' => $taskId, 'task_type' => $type];
    }

    /** 订单行停在「安装中」的任务号；任务行已经结束的先对一次账（结果没带到行上），对完不在装了就放行 */
    private function installingTask(array $licenseIds): ?string
    {
        $find = static fn () => DB::table('mkt_order_lines')->whereIn('license_id', $licenseIds)->where('status', 'INSTALLING')->whereNotNull('task_id')->value('task_id');
        $task = $find();
        if ($task === null) {
            return null;
        }
        app(InstallRecovery::class)->reconcile((string) $task);

        return $find();
    }

    /**
     * 登记一个刚建的 installer 任务。返回 true = 还在跑；false = 它的结束事件比登记先到（行已由事件建好，保持结束状态）。
     */
    public function registerTask(string $taskId, string $type, int $companyId, int $licenseId, string $idem, int $userId, ?string $installationId = null): bool
    {
        $row = ['task_type' => mb_substr($type, 0, 24), 'company_id' => $companyId, 'license_id' => $licenseId, 'installation_id' => $installationId,
            'idempotency_key' => mb_substr($idem, 0, 128), 'created_by' => $userId, 'updated_at' => now()];
        if (DB::table('lic_tasks')->insertOrIgnore($row + ['task_id' => $taskId, 'status' => 'RUNNING', 'created_at' => now()]) === 0) {
            DB::table('lic_tasks')->where('task_id', $taskId)->where('idempotency_key', 'ext:'.$taskId)->update($row);
        }

        return DB::table('lic_tasks')->where('task_id', $taskId)->value('status') === 'RUNNING';
    }

    public function endTask(string $taskId, string $status): void
    {
        DB::table('lic_tasks')->where('task_id', $taskId)->where('status', 'RUNNING')->update(['status' => $status, 'updated_at' => now()]);
    }

    /** 进度代理（MZ14）：只允许看本企业的任务 */
    public function task(int $companyId, string $taskId, int $afterSeq): array
    {
        $t = DB::table('lic_tasks')->where('task_id', $taskId)->first();
        if ($t === null || (int) $t->company_id !== $companyId) {
            throw MarketException::notFound('任务不存在');
        }

        return $this->installer->task($taskId, $afterSeq);
    }

    /** 管理员确认交付（M1 §1.4：安装成功且管理员进入过一次 = 交付完成，售后期从此起算） */
    public function confirm(object $inst): void
    {
        if ($inst->confirmed_at !== null || $inst->state !== 'ACTIVE') {
            return;
        }
        DB::table('lic_installations')->where('id', $inst->id)->update(['confirmed_at' => Clock::ts(), 'updated_at' => now()]);
        DB::table('mkt_order_lines')->where('license_id', $inst->license_id)->where('status', 'DELIVERED')->where('delivered_at', '>', Clock::ts())
            ->update(['delivered_at' => Clock::ts(), 'updated_at' => now()]);
    }

    public function issueToken(object $l, int $versionId, string $sha): string
    {
        $token = bin2hex(random_bytes(24));
        DB::table('lic_install_tokens')->insert(['token_hash' => hash('sha256', $token), 'company_id' => (int) $l->company_id, 'license_id' => (int) $l->id,
            'version_id' => $versionId, 'package_sha256' => $sha, 'mode' => $l->mode,
            'expires_at' => Clock::now()->addMinutes((int) config('market.license.install_token_minutes', 30))->format('Y-m-d H:i:s'), 'created_at' => now()]);

        return $token;
    }

    /** 一次性校验（installer 安装前调）：返回 {company_id, license_id, version_id, package_sha256, mode}；用过 / 过期 / 授权失效 → 拒绝 */
    public function verifyToken(string $token): array
    {
        $row = DB::table('lic_install_tokens')->where('token_hash', hash('sha256', $token))->first();
        if ($row === null) {
            throw MarketException::notFound('安装令牌无效');
        }
        if ($row->expires_at <= Clock::ts()) {
            throw MarketException::stateConflict('EXPIRED', [], '安装令牌已过期');
        }
        InstallGate::assertUsable($row->version_id);
        $won = DB::table('lic_install_tokens')->where('id', $row->id)->whereNull('used_at')->update(['used_at' => now()]);
        if ($won !== 1) {
            throw MarketException::duplicate('安装令牌已使用');
        }
        $l = DB::table('lic_licenses')->where('id', $row->license_id)->first();
        if ($l === null || ! in_array($l->state, Licenses::RUNNABLE, true) || (int) $l->company_id !== (int) $row->company_id) {
            throw MarketException::stateConflict((string) ($l->state ?? 'NONE'), Licenses::RUNNABLE, '授权已失效');
        }

        return ['company_id' => (int) $row->company_id, 'license_id' => (int) $row->license_id, 'version_id' => (int) $row->version_id, 'package_sha256' => $row->package_sha256, 'mode' => $row->mode];
    }

    /** installer-events（type 去掉 installer. 前缀后的值） */
    public function onInstallerEvent(string $type, array $p): void
    {
        $data = (array) ($p['data'] ?? []);
        $taskId = isset($p['task_id']) ? (string) $p['task_id'] : null;
        $companyId = (int) ($p['company_id'] ?? 0);
        $results = [];
        if (! empty($data['children']) && is_array($data['children'])) {
            foreach ($data['children'] as $c) {
                $results[] = ['license_id' => (int) ($c['license_id'] ?? 0), 'installation_id' => (string) ($c['installation_id'] ?? ''), 'status' => strtolower((string) ($c['status'] ?? '')), 'data' => $c];
            }
        } else {
            $status = substr($type, strlen('installation.'));
            $results[] = ['license_id' => (int) ($p['license_id'] ?? 0), 'installation_id' => (string) ($p['installation_id'] ?? ''), 'status' => $status, 'data' => $data];
        }
        foreach ($results as $r) {
            $l = DB::table('lic_licenses')->where('id', $r['license_id'])->first();
            if ($l === null || ($companyId > 0 && (int) $l->company_id !== $companyId)) {
                continue; // 跨企业的事件一律丢弃
            }
            $this->applyResult($l, $r['installation_id'], $r['status'], $r['data'], $taskId);
        }
        if ($taskId !== null && in_array($type, ['installation.succeeded', 'installation.failed', 'installation.partial', 'installation.rolled_back', 'installation.upgraded', 'installation.uninstalled', 'installation.rollback_incomplete'], true)) {
            $ended = in_array($type, ['installation.failed', 'installation.rolled_back', 'installation.rollback_incomplete'], true) ? 'FAILED' : 'DONE';
            $lid = (int) ($p['license_id'] ?? 0);
            $owner = $lid > 0 ? DB::table('lic_licenses')->where('id', $lid)->value('company_id') : null;
            if ($owner !== null && (int) $owner === $companyId) {
                // 没登记过的任务号（事件比登记先到、或在 installer 那边直接重试的）：先建一行，登记的人会看到它已经结束
                DB::table('lic_tasks')->insertOrIgnore(['task_id' => $taskId, 'task_type' => match ($type) { 'installation.upgraded' => 'upgrade', 'installation.uninstalled' => 'uninstall', default => 'install' },
                    'company_id' => $companyId, 'license_id' => $lid, 'installation_id' => ($p['installation_id'] ?? '') !== '' ? (string) $p['installation_id'] : null,
                    'idempotency_key' => 'ext:'.$taskId, 'status' => $ended, 'created_by' => 0, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('lic_tasks')->where('task_id', $taskId)->update(['status' => $ended, 'updated_at' => now()]);
        }
        if ($type === 'installation.rollback_incomplete') {
            $this->notifier->notify('market.install.residual', [['company_id' => 0, 'role' => 'PLATFORM_ADMIN']], ['title' => '安装回滚不干净，需要清理残留', 'content' => '任务 '.$taskId, 'link' => '/platform-manage/market-installs', 'ref' => 'residual:'.$taskId]);
        }
    }

    private function applyResult(object $l, string $installationId, string $status, array $data, ?string $taskId): void
    {
        $now = Clock::ts();
        if (in_array($status, ['succeeded', 'upgraded'], true)) {
            FirstInstalls::record((int) $l->id, 'EVENT', $installationId, $taskId);
        }
        if ($installationId !== '') {
            $state = match ($status) {
                'created' => 'INSTALLING', 'succeeded', 'upgraded' => 'ACTIVE', 'partial' => 'PARTIAL', 'failed' => 'FAILED',
                'rolled_back' => 'ROLLED_BACK', 'uninstalled' => 'UNINSTALLED', default => null,
            };
            $exists = DB::table('lic_installations')->where('installation_id', $installationId)->first();
            if ($state === 'FAILED' && in_array($exists->state ?? '', ['ACTIVE', 'PARTIAL'], true)) {
                $state = null; // 已装好的实例做修复 / 升级失败：实例还在用，不能记成「安装失败」
            }
            if ($state !== null) {
                $row = ['license_id' => (int) $l->id, 'company_id' => (int) $l->company_id, 'product_id' => (int) $l->product_id, 'state' => $state, 'mode' => $l->mode, 'updated_at' => now()];
                foreach (['version_id', 'target_kind'] as $k) {
                    if (isset($data[$k])) {
                        $row[$k] = $data[$k];
                    }
                }
                if (isset($data['system_ids'])) {
                    $row['system_ids'] = json_encode(array_values((array) $data['system_ids']));
                }
                if (isset($data['tool_ids'])) {
                    $row['tool_ids'] = json_encode(array_values((array) $data['tool_ids']));
                }
                if ($taskId !== null) {
                    $row['task_id'] = $taskId;
                }
                if ($state === 'ACTIVE' && ($exists->installed_at ?? null) === null) {
                    $row['installed_at'] = $now;
                }
                if ($exists === null) {
                    DB::table('lic_installations')->insert($row + ['installation_id' => $installationId, 'created_at' => now()]);
                } elseif (! ($exists->state === 'UNINSTALLED' && $state !== 'UNINSTALLED')) {
                    DB::table('lic_installations')->where('id', $exists->id)->update($row);
                }
                $this->licenses->bust((int) $l->company_id);
            }
        }
        $lines = DB::table('mkt_order_lines')->where('license_id', $l->id)->whereIn('status', ['INSTALLING', 'TO_INSTALL', 'INSTALL_FAILED', 'BLOCKED'])->get();
        foreach ($lines as $line) {
            if (in_array($status, ['succeeded'], true)) {
                $confirmAt = Clock::now()->addHours((int) config('market.trade.auto_confirm_hours', 72))->format('Y-m-d H:i:s');
                $this->lines->mark((int) $line->id, 'DELIVERED', ['installation_id' => $installationId ?: null, 'installed_at' => $now, 'delivered_at' => $confirmAt, 'reason' => '安装成功']);
                app(\App\Modules\Reports\Services\Reports::class)->track('INSTALLED', (int) $l->company_id, (int) $l->product_id, 'inst:'.$line->id);
                app(\App\Modules\Core\Services\Notifier::class)->resolveTodo('install:'.$l->id);
            } elseif (in_array($status, ['failed', 'rolled_back', 'rollback_incomplete', 'partial'], true) && $line->status === 'INSTALLING'
                && ($taskId === null || $line->task_id === null || (string) $line->task_id === $taskId)) { // 已经换了新任务在装，旧任务迟到的失败不算
                $error = $data['error'] ?? null;
                $this->failLine($line, (string) ($error ?: ($status === 'partial' ? '只装上了一部分内容，重试会补装缺的部分' : '安装失败')), $installationId ?: null);
            }
        }
    }

    /** 安装中 → 安装失败：排下一次自动重试；次数用完，或原因要客户自己先处理（额度、权限）时，通知客户 */
    public function failLine(object $line, string $reason, ?string $installationId = null): void
    {
        $retries = (int) $line->retry_count;
        $wait = (array) config('market.trade.install_retry_minutes', [1, 5, 30]);
        $next = $retries < count($wait) ? Clock::now()->addMinutes((int) $wait[$retries])->format('Y-m-d H:i:s') : null;
        $this->lines->mark((int) $line->id, 'INSTALL_FAILED', ['next_retry_at' => $next, 'reason' => $reason] + ($installationId !== null ? ['installation_id' => $installationId] : []));
        if ($next === null || ($retries === 0 && InstallFailure::needsCustomer($reason))) {
            $this->notifyFailed(DB::table('mkt_order_lines')->where('id', $line->id)->first(), $reason, $next === null);
        }
    }

    /** $final：自动重试已用完，等人处理 */
    public function notifyFailed(object $line, string $reason, bool $final): void
    {
        $hours = (int) config('market.trade.install_fail_refund_hours', 48);
        $users = array_unique(array_filter([(int) DB::table('mkt_orders')->where('id', $line->order_id)->value('user_id'),
            (int) DB::table('lic_tasks')->where('task_id', $line->task_id)->value('created_by')]));
        $end = (int) $line->pay_cents > 0 ? $hours.' 小时内没装好会自动退款' : $hours.' 小时内没装好，订单会自动取消（没有费用），可以重新领取';
        $this->notifier->notify('market.install.customer_failed', array_map(static fn ($u) => ['company_id' => (int) $line->company_id, 'user_id' => $u], array_values($users)), [
            'title' => '「'.$line->title.'」没有'.($line->task_id ? '装' : '开通').'成功', 'content' => '原因：'.InstallFailure::explain($reason).'。可以到订单里点「重试'.($line->task_id ? '安装' : '开通').'」。'.($final ? $end.'。' : '系统也会自动再试几次。'),
            'link' => '/app-market/orders?no='.$line->order_no, 'ref' => 'insfailc:'.$line->id.':'.$line->cas]);
        if ($final) {
            $this->notifyOwnerFailed($line);
            $this->notifier->notify('market.install.failed', $this->platform(), ['title' => '「'.$line->title.'」'.($line->task_id ? '安装' : '开通').'失败，自动重试已用完', 'content' => '企业 '.$line->company_id.' 订单 '.$line->order_no.' 第 '.$line->line_no.' 行：'.mb_substr($reason, 0, 300).'。'.$hours.' 小时内没处理会自动退款或取消',
                'link' => '/platform-manage/market-orders?no='.$line->order_no, 'ref' => 'insfailp:'.$line->id.':'.$line->cas]);
        }
    }

    /** 平台收件人：站内信接口只收到人（不认角色），配了系统操作人就发给他 */
    public function platform(): array
    {
        $uid = (int) config('market.system_operator_id', 0);
        $cid = (int) (((array) config('market.platform_company_ids', []))[0] ?? 0);

        return $uid > 0 && $cid > 0 ? [['company_id' => $cid, 'user_id' => $uid]] : [['company_id' => 0, 'role' => 'PLATFORM_ADMIN']];
    }

    /** 发给平台，同一个 $ref 只发一次 */
    public function platformOnce(string $event, string $title, string $content, string $link, string $ref): void
    {
        if (! DB::table('mkt_notifications')->where('event', $event)->where('ref', $ref)->exists()) {
            $this->notifier->notify($event, $this->platform(), ['title' => $title, 'content' => $content, 'link' => $link, 'ref' => $ref]);
        }
    }

    private function notifyOwnerFailed(object $line): void
    {
        if ((int) $line->owner_partner_id <= 0) {
            return; // 自营商品归平台，平台那条另发
        }
        $owner = (int) DB::table('mkt_products')->where('id', $line->product_id)->value('owner_company_id');
        $to = $owner > 0 ? [['company_id' => $owner, 'role' => 'SUPER_ADMIN']] : [['company_id' => 0, 'role' => 'PLATFORM_ADMIN']];
        $this->notifier->notify('market.install.failed', $to, ['title' => '「'.$line->title.'」安装失败，需要 48 小时内处理', 'content' => '订单 '.$line->order_no.' 第 '.$line->line_no.' 行自动重试 3 次仍失败，48 小时内未恢复将自动退款',
            'link' => '/partner-center/market-sales', 'ref' => 'insfail:'.$line->id]);
    }

    private function versionFor(object $l): ?array
    {
        $line = $l->order_line_id ? DB::table('mkt_order_lines')->where('id', $l->order_line_id)->first() : null;
        $current = $this->gate->current((int) $l->product_id);
        $bought = $line !== null && $line->version_id ? $this->gate->version((int) $line->version_id) : null;
        // 买断过了更新支持期：只能装购买时的版本（它被召回了才装当前版本）；否则装当前在售版本
        if ($bought !== null && $l->update_until !== null && $l->update_until < Clock::ts()) {
            return $bought;
        }

        return $current ?? $bought;
    }

    private function boughtRecalled(object $l): bool
    {
        return $l->order_line_id && InstallGate::recalled(DB::table('mkt_order_lines')->where('id', $l->order_line_id)->value('version_id'));
    }

    private function dependsOn(object $c): array
    {
        if (! $c->order_line_id) {
            return [];
        }
        $line = DB::table('mkt_order_lines')->where('id', $c->order_line_id)->first();
        if ($line === null || $line->depends_on_line_no === null) {
            return [];
        }
        $dep = DB::table('mkt_order_lines')->where('order_id', $line->order_id)->where('line_no', $line->depends_on_line_no)->value('license_id');

        return $dep ? [(int) $dep] : [];
    }

    /** 退款后卸载（M1 §5.3 退即卸载；导出包保留 30 天由 installer 做） */
    public function uninstallForRefund(int $licenseId, string $reason): void
    {
        $l = DB::table('lic_licenses')->where('id', $licenseId)->first();
        if ($l === null) {
            return;
        }
        foreach (DB::table('lic_installations')->where('license_id', $licenseId)->whereIn('state', self::LIVE)->get() as $inst) {
            $this->outbox->enqueue('INSTALLER_TASK', ['task_type' => 'uninstall', 'company_id' => (int) $l->company_id, 'license_id' => $licenseId,
                'payload' => ['installation_id' => $inst->installation_id, 'uninstall_mode' => 'export_keep_30d', 'reason' => $reason],
                'idempotency_key' => 'refund-uninstall:'.$inst->installation_id], 'refund-uninstall:'.$inst->installation_id);
        }
    }
}
