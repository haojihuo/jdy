<?php

namespace App\Domain\SystemApps\Jdy2Close;

use App\Domain\SystemApps\CompanyCubeSystemQuotaService;
use App\Domain\SystemApps\CubeSystemQuotaExceededException;
use App\Domain\SystemColumns\SystemColumnService;
use App\Jdy2Billing\BillingClient;
use App\Jdy2Billing\BillingGate;
use App\Models\Tenant\IamUser;
use App\Models\Tenant\SysAppAccessMember;
use App\Models\Tenant\SystemApp;
use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use App\Support\PlatformCompany;
use Closure;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * jdy2 overlay 新增文件：系统的关闭 / 恢复 / 删除（留底）/ 找回 / 延长（契约 product/60）。
 *
 * 已关闭 = system_apps.closed_at 非空。删除先把系统行、栏目、访问成员整份存进 jdy2_system_trash，再物理删这三样（和原来的删除一样），
 * 都在同一个事务里；单据、表单设计、审批留在原处。调用方先切好企业连接、跑过迁移。
 */
final class SystemLifecycle
{
    public const CONFIRM_TEXT = '我已确认删除，知悉无法恢复的后果';

    /** 这几种状态 = 系统已删除，不占额度；RECOVERED 的不算 */
    public const GONE = ['KEPT', 'PURGING', 'PURGED'];

    private const FORMS = ['form', 'flow_form'];

    private const CONN = TenantConnectionManager::MYSQL_CONNECTION;

    public function __construct(
        private readonly SystemColumnService $columns,
        private readonly AppObjectNames $names,
        private readonly CompanyCubeSystemQuotaService $systemQuota,
        private readonly TrashIndex $index,
        private readonly OssTrash $oss,
    ) {}

    public static function confirmed(?string $text): bool
    {
        $text = preg_replace('/^[\s\x{3000}]+|[\s\x{3000}]+$/u', '', (string) $text);

        return str_replace(',', '，', (string) $text) === self::CONFIRM_TEXT;
    }

    /**
     * 按状态挑系统：active 使用中、closed 已关闭，其余原样返回（没有 closed_at 这一列时全部算使用中）。
     *
     * @template T of iterable<int, SystemApp>
     *
     * @param  iterable<int, SystemApp>  $apps
     * @return list<SystemApp>
     */
    public static function pick(iterable $apps, ?string $state): array
    {
        $out = [];
        $by = [];
        foreach ($apps as $app) {
            $closed = ($app->getAttributes()['closed_at'] ?? null) !== null;
            $closed && $app->mergeCasts(['closed_at' => 'datetime']); // 和 created_at 一样带时区返回
            if ($state === 'active' ? ! $closed : ($state !== 'closed' || $closed)) {
                $out[] = $app;
                $closed && $by[(int) $app->closed_by][] = $app;
            }
        }
        foreach ($by === [] ? [] : IamUser::query()->whereIn('user_id', array_keys($by))->pluck('display_name', 'user_id') as $user => $name) {
            foreach ($by[(int) $user] as $app) {
                $app->setAttribute('closed_by_name', $name);
            }
        }

        return $out;
    }

    /**
     * 「能搭建的系统」平时不含已关闭的；系统配置页筛选、网关核对谁能恢复和删除时带 state=closed / all。
     *
     * 只有一个例外：安装服务在卸载、收回和放回填写权限时，看和改「发布范围」，而且在请求头里点了这个系统的编号（安装服务 GoneSystems::undoing，
     * 只点这次安装碰过的），关着的也认，不然关了再退款的系统卸不掉。系统还是关着；能不能搭建照样核；人走网关进来的，在网关就被 409 拦了。
     * 头谁都能填，所以还要核安装服务专用的撤销口令（和 Jdy2SandboxUndoToken 同一把，不看 INTERNAL_TOKEN_ENFORCE 开没开）；没配这把口令就不放。约定见 product/60 §7b。
     */
    public static function designableState(): ?string
    {
        $r = request();
        if ($r->is('api/v1/system-apps/*/columns/*/publish') && $r->headers->get('X-Service-Name') === 'installer-service'
            && in_array((string) $r->route('systemAppId'), explode(',', (string) $r->headers->get('X-Jdy2-Undo-Systems', '')), true)) {
            $want = (string) config('jdy2.installer_undo_token', '');
            if ($want !== '' && hash_equals($want, (string) $r->headers->get('X-Installer-Undo-Token', ''))) {
                return null;
            }
            Log::warning('jdy2.system_close.undo_denied', ['company_id' => (int) $r->headers->get('X-Company-Id', 0), 'system_id' => (int) $r->route('systemAppId'), 'reason' => $want === '' ? 'not_configured' : 'token']);
        }
        $state = request()->is('api/v1/system-apps/designable') ? request()->query('state') : null;

        return $state === 'closed' ? 'closed' : ($state === 'all' ? null : 'active');
    }

    /**
     * 关闭、删除前给人看：正在办的审批、开着的提醒任务，有多少栏目、表单、记录。
     *
     * @return array{approvals: array{count: int, items: list<string>}, push_tasks: array{count: int, items: list<string>}, summary: array<string, mixed>}
     */
    public function activity(int $id): array
    {
        $schema = Schema::connection(self::CONN);
        $approvals = config('tenant.app_table_prefix', 'system_').$id.'_approval_instances';
        $push = $schema->hasTable('taskmessage')
            ? $this->db()->table('taskmessage')->where('systemid', (string) $id)->where(static fn ($q) => $q->where('isdel', '0')->orWhereNull('isdel'))
                ->where(static fn ($q) => $q->where('status', '!=', '停用')->orWhereNull('status'))->orderBy('id')->pluck('title')->all()
            : [];

        $app = $this->db()->table('system_apps')->where('id', $id)->first() ?? throw CloseException::notFound();
        $types = $this->db()->table($this->names->columns($id))->where('system_app_id', $id)->whereNull('deleted_at')->pluck('node_type');

        return [
            'summary' => ['name' => (string) $app->name, 'closed' => ($app->closed_at ?? null) !== null, 'column_count' => $types->count(),
                'form_count' => $types->filter(static fn ($t): bool => in_array($t, self::FORMS, true))->count(), 'record_count' => $this->recordsOf($id), 'keep_months' => $this->index->months()],
            'approvals' => ['count' => $schema->hasTable($approvals) ? (int) $this->db()->table($approvals)->where('status', 'running')->count() : 0, 'items' => []],
            'push_tasks' => ['count' => count($push), 'items' => array_slice(array_map('strval', $push), 0, 20)],
        ];
    }

    /** @return array{closed: list<int>, gone: list<int>, names: array<int, string>} */
    public function states(): array
    {
        $closed = $this->db()->table('system_apps')->whereNotNull('closed_at')->orderBy('id')->pluck('name', 'id')->all();
        $gone = $this->db()->table('jdy2_system_trash')->whereIn('status', self::GONE)->orderBy('id')->pluck('name', 'system_id')->all();

        return ['closed' => array_keys($closed), 'gone' => array_keys($gone), 'names' => $closed + $gone];
    }

    /** @return array{id: int, closed_at: string|null, already: bool} */
    public function close(int $id, int $userId): array
    {
        return $this->locked($id, function (object $app) use ($id, $userId): array {
            if ($app->closed_at !== null) {
                return ['id' => $id, 'closed_at' => self::iso((string) $app->closed_at), 'already' => true];
            }
            $now = now()->format('Y-m-d H:i:s');
            $this->db()->table('system_apps')->where('id', $id)->update(['closed_at' => $now, 'closed_by' => $userId]);
            $this->db()->table('jdy2_system_closures')->insert(['system_id' => $id, 'closed_at' => $now, 'closed_by' => $userId]);

            return ['id' => $id, 'closed_at' => self::iso($now), 'already' => false];
        });
    }

    /** @return array{id: int, closed_at: string|null, already: bool} */
    public function reopen(int $id, int $userId): array
    {
        return $this->locked($id, function (object $app) use ($id, $userId): array {
            if ($app->closed_at === null) {
                return ['id' => $id, 'closed_at' => null, 'already' => true];
            }
            $this->db()->table('system_apps')->where('id', $id)->update(['closed_at' => null, 'closed_by' => null]);
            $this->db()->table('jdy2_system_closures')->where('system_id', $id)->whereNull('reopened_at')
                ->update(['reopened_at' => now()->format('Y-m-d H:i:s'), 'reopened_by' => $userId]);

            return ['id' => $id, 'closed_at' => null, 'already' => false];
        });
    }

    /**
     * 删除已关闭的系统。确认语和「只有企业超级管理员」由调用方先核。
     *
     * @return array{id: int, name: string, deleted: true, trash_id: int, expires_at: string, record_count: int, deleted_form_column_ids: list<int>}
     */
    public function destroy(int $companyId, int $id, int $userId): array
    {
        $months = $this->index->months();
        $out = $this->locked($id, function (object $app) use ($id, $userId, $months): array {
            if ($app->closed_at === null) {
                throw new CloseException(409, 'SYSTEM_NOT_CLOSED', '这个系统还在使用中，请先关闭，再到「已关闭」里删除');
            }
            $columns = $this->db()->table($this->names->columns($id))->where('system_app_id', $id)->orderBy('id')->get();
            $members = $this->db()->table('sys_app_access_member')->where('system_app_id', $id)->orderBy('id')->get();
            $forms = $this->columns->formColumnIdsForApp($id);
            $live = $columns->filter(static fn (object $c): bool => $c->deleted_at === null);
            $now = now();
            $row = [
                'system_id' => $id,
                'name' => (string) $app->name,
                'snapshot' => json_encode(['v' => 1, 'app' => $app, 'columns' => $columns, 'members' => $members], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'deleted_by' => $userId,
                'deleted_by_name' => $this->userName($userId),
                'deleted_at' => $now->format('Y-m-d H:i:s'),
                'expires_at' => $now->copy()->addMonthsNoOverflow($months)->format('Y-m-d H:i:s'),
                'column_count' => $live->count(),
                'form_count' => $live->whereIn('node_type', self::FORMS)->count(),
                'record_count' => $this->recordsOf($id),
                'status' => 'KEPT',
                'created_at' => $now, 'updated_at' => $now,
            ];
            $trashId = (int) $this->db()->table('jdy2_system_trash')->insertGetId($row);
            $this->columns->forceDeleteAllForApp($id);
            SysAppAccessMember::query()->where('system_app_id', $id)->delete();
            SystemApp::query()->whereKey($id)->delete();

            return ['id' => $id, 'name' => $row['name'], 'deleted' => true, 'trash_id' => $trashId, 'expires_at' => self::iso($row['expires_at']),
                'record_count' => $row['record_count'], 'deleted_form_column_ids' => $forms];
        });
        $this->index->push($companyId, $out['trash_id']);

        return $out;
    }

    /**
     * 平台找回：回来是「已关闭」。先核额度，放不下就拒绝（不能靠删了再找回绕过上限）。
     *
     * @return array{trash_id: int, system_id: int, status: string, already: bool}
     */
    public function recover(int $companyId, int $trashId, ?int $operatorId): array
    {
        $trash = $this->trashRow($trashId);
        if ($trash->status === 'RECOVERED') {
            return ['trash_id' => $trashId, 'system_id' => (int) $trash->system_id, 'status' => 'RECOVERED', 'already' => true];
        }
        $this->assertNotFrozen($companyId);
        $this->assertRoom($companyId, $trash);

        $this->db()->transaction(function () use ($companyId, $trashId, $operatorId): void {
            $trash = $this->trashRow($trashId, true);
            if ($trash->status !== 'KEPT') {
                throw new CloseException(409, 'SYSTEM_TRASH_STATE', $trash->status === 'RECOVERED' ? '这个系统刚刚已经找回了' : '这个系统已经开始清理，找不回来了');
            }
            $id = (int) $trash->system_id;
            $snap = json_decode((string) $trash->snapshot, true, 512, JSON_THROW_ON_ERROR);
            $app = (array) ($snap['app'] ?? []);
            if ((int) ($app['id'] ?? 0) !== $id) {
                throw new CloseException(500, 'SYSTEM_TRASH_BROKEN', '留底内容不完整，请联系技术人员');
            }
            if ($this->db()->table('system_apps')->where('id', $id)->orWhere('code', $app['code'] ?? '')->lockForUpdate()->exists()) {
                throw new CloseException(409, 'SYSTEM_TRASH_CONFLICT', '同编号的系统已经存在，不能找回');
            }
            // 额度在锁里再核一次：两张找回单同时执行时只放得下一张
            $this->systemRoom($companyId);
            $now = now()->format('Y-m-d H:i:s');
            $app['closed_at'] ??= $now;
            $this->put('system_apps', [$app]);
            $this->put($this->names->columns($id), (array) ($snap['columns'] ?? []));
            $this->put('sys_app_access_member', (array) ($snap['members'] ?? []));
            $this->db()->table('jdy2_system_trash')->where('id', $trashId)
                ->update(['status' => 'RECOVERED', 'recovered_at' => $now, 'recovered_by' => $operatorId, 'updated_at' => $now]);
        });
        $this->index->push($companyId, $trashId);

        return ['trash_id' => $trashId, 'system_id' => (int) $trash->system_id, 'status' => 'RECOVERED', 'already' => false];
    }

    /**
     * 延长保留。同一张运维单重试（op_key 相同）只算一次。
     *
     * @return array{trash_id: int, system_id: int, status: string, expires_at: string, already: bool}
     */
    public function extend(int $companyId, int $trashId, int $months, string $opKey): array
    {
        $out = $this->db()->transaction(function () use ($trashId, $months, $opKey): array {
            $trash = $this->trashRow($trashId, true);
            $done = $opKey !== '' && $trash->last_op_key === $opKey;
            if (! $done && $trash->status !== 'KEPT') {
                throw new CloseException(409, 'SYSTEM_TRASH_STATE', '这个系统不在留底中，不能延长');
            }
            $expires = (string) $trash->expires_at;
            if (! $done) {
                $from = Carbon::parse($expires);
                $expires = ($from->isPast() ? now() : $from)->addMonthsNoOverflow($months)->format('Y-m-d H:i:s');
                $this->db()->table('jdy2_system_trash')->where('id', $trashId)
                    ->update(['expires_at' => $expires, 'last_op_key' => $opKey === '' ? null : $opKey, 'updated_at' => now()]);
            }

            return ['trash_id' => $trashId, 'system_id' => (int) $trash->system_id, 'status' => (string) $trash->status, 'expires_at' => $expires, 'already' => $done];
        });
        $this->index->push($companyId, $trashId);

        return $out;
    }

    /** 企业现在占的记录数：已删除（有留底登记）的系统不算，和表单服务的 FormsQuota 同一个口径 */
    public function recordsInUse(): int
    {
        $gone = $this->states()['gone'];
        $n = 0;
        foreach ($this->indexTables() as $table) {
            $n += (int) $this->db()->table($table)->when($gone !== [], static fn ($q) => $q->whereNotIn('system_id', $gone))->count();
        }

        return $n;
    }

    /** 到期冻结的企业（契约 67）不能单独找回一个系统；字段不存在 = 没有冻结 */
    private function assertNotFrozen(int $companyId): void
    {
        BillingClient::forget($companyId); // 要最新的，不用一分钟内的旧结论
        $ent = BillingClient::entitlements($companyId);
        if ($ent === null) {
            throw new CloseException(503, 'RECOVER_HOLD_UNKNOWN', '暂时查不到企业是否已到期冻结，请稍后重试');
        }
        if (($ent['data_hold'] ?? null) !== null) {
            throw new CloseException(409, 'COMPANY_FROZEN', '企业已到期冻结，请先恢复企业');
        }
    }

    private function assertRoom(int $companyId, object $trash): void
    {
        if (PlatformCompany::matches($companyId)) {
            return;
        }
        $this->db()->transaction(fn () => $this->systemRoom($companyId));

        $limit = BillingGate::effectiveLimit($companyId, 'max_records');
        if ($limit !== null && $limit >= 0) {
            $used = $this->recordsInUse();
            $need = $this->recordsOf((int) $trash->system_id);
            if ($used + $need > $limit) {
                throw new CloseException(409, 'RECOVER_QUOTA_RECORDS', "记录数放不下：上限 {$limit} 条，已用 {$used} 条，这个系统有 {$need} 条，还差 ".($used + $need - $limit).' 条');
            }
        }
        $limit = BillingGate::effectiveLimit($companyId, 'storage_mb');
        if ($limit !== null && $limit >= 0) {
            $u = $this->oss->usage($companyId, (int) $trash->system_id);
            if ($u === null) {
                throw new CloseException(503, 'RECOVER_QUOTA_UNKNOWN', '暂时查不到附件占用，没法核对空间够不够，请稍后重试');
            }
            $over = $u['used_bytes'] + $u['system_bytes'] - $limit * 1048576;
            if ($u['system_bytes'] > 0 && $over > 0) {
                throw new CloseException(409, 'RECOVER_QUOTA_STORAGE', '附件空间放不下，还差 '.max(1, (int) ceil($over / 1048576)).' MB');
            }
        }
    }

    /** 应用数还放不放得下；套餐服务查不到时说「稍后重试」，不当成放得下 */
    private function systemRoom(int $companyId): void
    {
        try {
            $this->systemQuota->assertCanCreateSystemApp($companyId);
        } catch (CubeSystemQuotaExceededException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new CloseException(503, 'RECOVER_QUOTA_UNKNOWN', $e->getMessage());
        }
    }

    /** @return list<string> 单据索引表：共用一张，或每个系统一张 */
    private function indexTables(): array
    {
        $out = [];
        foreach (Schema::connection(self::CONN)->getTableListing(null, false) as $t) {
            if (preg_match('/^(system_\d+_)?form_instances_index$/', (string) $t) === 1) {
                $out[] = (string) $t;
            }
        }

        return $out;
    }

    private function recordsOf(int $systemId): int
    {
        $table = $this->names->formInstancesIndex($systemId);

        return Schema::connection(self::CONN)->hasTable($table) ? (int) $this->db()->table($table)->where('system_id', $systemId)->count() : 0;
    }

    /** 原样插回；表后来少了的列不插，免得老留底找不回来 @param list<array<string, mixed>> $rows */
    private function put(string $table, array $rows): void
    {
        $have = array_flip(Schema::connection(self::CONN)->getColumnListing($table));
        foreach (array_chunk($rows, 200) as $chunk) {
            $this->db()->table($table)->insert(array_map(static fn ($r): array => array_intersect_key((array) $r, $have), $chunk));
        }
    }

    private function trashRow(int $id, bool $lock = false): object
    {
        $row = $this->db()->table('jdy2_system_trash')->where('id', $id)->when($lock, static fn ($q) => $q->lockForUpdate())->first();
        if ($row === null) {
            throw new CloseException(404, 'SYSTEM_TRASH_NOT_FOUND', '没有找到这条留底记录');
        }

        return $row;
    }

    /** 库里存 UTC，返回时带上时区 */
    private static function iso(string $utc): string
    {
        return Carbon::parse($utc)->toJSON();
    }

    private function userName(int $userId): ?string
    {
        $name = IamUser::query()->where('user_id', $userId)->value('display_name');

        return is_string($name) && $name !== '' ? mb_substr($name, 0, 100) : null;
    }

    /** 锁住系统这一行再做：同时点关闭、恢复、删除的，一个一个来 */
    private function locked(int $id, Closure $fn): array
    {
        return $this->db()->transaction(function () use ($id, $fn): array {
            $app = $this->db()->table('system_apps')->where('id', $id)->lockForUpdate()->first();
            if ($app === null) {
                throw CloseException::notFound();
            }

            return $fn($app);
        });
    }

    private function db(): ConnectionInterface
    {
        return DB::connection(self::CONN);
    }
}
