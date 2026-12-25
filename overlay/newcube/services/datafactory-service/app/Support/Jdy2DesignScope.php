<?php

namespace App\Support;

use App\Models\DfDataSource;
use App\Models\DfExternalConnection;
use App\Models\DfFileImportJob;
use App\Models\DfFlow;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * jdy2 overlay（XL，RG-2）：当前这个人能管哪些系统，以及一条流、一个数据源、一个连接归谁管。
 *
 * 范围由网关算好放在 X-Jdy2-Design-Scope（all 或 1,2,3），客户端带的会被网关覆盖。没有这个头 = 不是从网关透传来的
 * （AI 搭建、应用安装、定时、看板取数直接调本服务，各自核对过权限），不限制。
 *
 * app_id 有两种用法：真的系统编号；页面和 AI 搭建固定用的 1（公共空间，不代表编号为 1 的系统）。所以：
 *   - 用了表单的：看表单所在的系统，每一个都要在范围内；
 *   - 放在某个系统下的（app_id 不是公共空间）：这个系统也要在范围内；
 *   - 放在公共空间、又没用到任何表单的（空白流、上传的文件、外部数据库连接和它的数据集）：开了 DF_SHARED_OWNER_GUARD 时
 *     只有建的人自己和企业超管能管；缺省不开，有数据工厂菜单的管理员都能管（老样子）。
 */
final class Jdy2DesignScope
{
    public const HEADER = 'X-Jdy2-Design-Scope';

    /** @param list<int> $systems */
    private function __construct(private readonly array $systems, private readonly int $userId, private readonly int $companyId) {}

    /** null = 不限制（企业超管，或不是网关透传来的请求） */
    public static function of(Request $request): ?self
    {
        $raw = $request->headers->get(self::HEADER);
        if ($raw === null || $raw === 'all') {
            return null;
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $raw)), static fn (int $id): bool => $id > 0)));

        return new self($ids, (int) $request->headers->get('X-Operator-Id', 0), (int) $request->headers->get('X-Company-Id', 0));
    }

    public static function sharedAppId(): int
    {
        return max(1, (int) config('jdy2_df.shared_app_id', 1));
    }

    public function allowsSystem(int $systemId): bool
    {
        return $systemId > 0 && in_array($systemId, $this->systems, true);
    }

    /** 请求里写的 app_id */
    public function allowsApp(int $appId): bool
    {
        return $appId === self::sharedAppId() || $this->allowsSystem($appId);
    }

    public function allowsFlow(int $flowId): bool
    {
        return $this->visibleFlowIds([$flowId]) !== [];
    }

    /**
     * @param  list<int>|null  $only
     * @return list<int>
     */
    public function visibleFlowIds(?array $only = null): array
    {
        $flows = DfFlow::query()->withoutGlobalScopes()->where('company_id', $this->companyId)
            ->when($only !== null, fn ($q) => $q->whereIn('id', $only))->get(['id', 'app_id', 'created_by']);
        $systems = [];
        $rows = DB::table('df_node_input_config as n')->join('df_flows as f', 'f.id', '=', 'n.flow_id')->join('df_data_sources as s', 's.id', '=', 'n.data_source_id')
            ->where('f.company_id', $this->companyId)->where('s.source_type', 'cube_menu')
            ->when($only !== null, fn ($q) => $q->whereIn('n.flow_id', $only))->get(['n.flow_id', 's.config_json']);
        foreach ($rows as $row) {
            $config = json_decode((string) $row->config_json, true);
            $systems[(int) $row->flow_id][] = (int) (is_array($config) ? $config['system_id'] ?? 0 : 0);
        }

        return $flows->filter(fn (DfFlow $f): bool => $this->allows((int) $f->app_id, $systems[(int) $f->id] ?? [], (int) $f->created_by))
            ->map(static fn (DfFlow $f): int => (int) $f->id)->values()->all();
    }

    public function allowsSource(DfDataSource $source): bool
    {
        $systems = [];
        if ((string) $source->source_type === 'cube_menu') {
            $systems[] = (int) (is_array($source->config_json) ? $source->config_json['system_id'] ?? 0 : 0);
        }

        return $this->allows((int) $source->app_id, $systems, $systems === [] ? self::sourceCreator($source) : 0);
    }

    /** @return list<int> */
    public function visibleSourceIds(): array
    {
        return DfDataSource::query()->withoutGlobalScopes()->where('company_id', $this->companyId)->get(['id', 'app_id', 'source_type', 'config_json', 'created_by'])
            ->filter(fn (DfDataSource $s): bool => $this->allowsSource($s))->map(static fn (DfDataSource $s): int => (int) $s->id)->values()->all();
    }

    /** 外部数据库连接里存着对方的账号口令：放在系统下的跟着系统走，放在公共空间的只给建的人和企业超管 */
    public function allowsConnection(DfExternalConnection $connection): bool
    {
        return $this->allows((int) $connection->app_id, [], (int) $connection->created_by);
    }

    /** @return list<int> */
    public function visibleConnectionIds(): array
    {
        return DfExternalConnection::query()->withoutGlobalScopes()->where('company_id', $this->companyId)->get(['id', 'app_id', 'created_by'])
            ->filter(fn (DfExternalConnection $c): bool => $this->allowsConnection($c))->map(static fn (DfExternalConnection $c): int => (int) $c->id)->values()->all();
    }

    public function allowsImportJob(DfFileImportJob $job): bool
    {
        $source = DfDataSource::query()->withoutGlobalScopes()->find((int) $job->data_source_id);

        return $source !== null && $this->allowsSource($source);
    }

    /**
     * 保存画布时引用的数据源：要在范围内，或者这条流原来就在用。
     *
     * @param  list<string>  $codes
     */
    public function allowsCodes(array $codes, int $appId, int $flowId): bool
    {
        if ($codes === []) {
            return true;
        }
        $used = $flowId > 0 ? DB::table('df_node_input_config')->where('flow_id', $flowId)->pluck('data_source_id')->map(static fn ($v): int => (int) $v)->all() : [];
        foreach (DfDataSource::query()->withoutGlobalScopes()->where('company_id', $this->companyId)->where('app_id', $appId)->whereIn('source_code', $codes)->get() as $source) {
            if (! $this->allowsSource($source) && ! in_array((int) $source->id, $used, true)) {
                return false;
            }
        }

        return true;
    }

    /** @param list<int> $systems 用到的表单所在的系统 */
    private function allows(int $appId, array $systems, int $creator): bool
    {
        $shared = $appId === self::sharedAppId();
        if (! $shared) {
            $systems[] = $appId;
        }
        if ($systems === []) {
            return ! (bool) config('jdy2_df.shared_owner_guard', false) || ($creator > 0 && $creator === $this->userId);
        }

        return array_filter($systems, fn (int $id): bool => ! $this->allowsSystem($id)) === [];
    }

    /** 上线前上传的文件没有记建的人，但确认导入时记过操作日志 */
    private static function sourceCreator(DfDataSource $source): int
    {
        if ((int) $source->created_by > 0) {
            return (int) $source->created_by;
        }
        if ((string) $source->source_type !== 'file') {
            return 0;
        }

        return (int) DB::table('df_data_factory_audit_logs')->where('action', 'file_import.submit')->where('entity_type', 'data_source')
            ->where('entity_id', (int) $source->id)->orderBy('id')->value('operator_id');
    }
}
