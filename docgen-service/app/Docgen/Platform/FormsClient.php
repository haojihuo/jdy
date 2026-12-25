<?php

namespace App\Docgen\Platform;

use App\Docgen\Tenancy\CompanyContext;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;

/**
 * 调平台 forms-service。企业号只从 CompanyContext 取；用户号、系统号不大于 0 直接拒绝。
 * 读记录时必须带数据权限（FormAccess）：范围由 forms-service 自己过滤，这里不自己判断「看不看得到」。
 */
class FormsClient
{
    public const CREATED = 'created';          // 建成了

    public const REPLAYED = 'replayed';        // 这个防重复键以前建成过，返回的是那一条

    public const IN_PROGRESS = 'in_progress';  // 同一个键的另一个请求还在进行，等一会儿再试

    public const UNCERTAIN = 'uncertain';      // 上一次用这个键的请求中途断了，建没建成不知道

    public const RETRY = 'retry';              // 连不上、5xx、占位被撤：可以原样重试

    public const INVALID = 'invalid';          // 值不合法（长度、数字、流程没配好）：重试也没用

    public const WRITTEN = 'written';          // 内部回写：写了（或者值本来就是这个）

    public const GONE = 'gone';                // 内部回写：记录不在这个栏目里，或者已经删了

    public function __construct(
        private readonly CompanyContext $context,
        private readonly string $baseUrl,
        private readonly string $internalToken,
        private readonly int $timeout,
    ) {}

    /**
     * 表单定义的字段清单（设计器存的 fieldSchema，平铺、带 parentId）。
     * 一个定义号的内容不会变（每次保存都是新的定义号），可以缓存。取不到返回 null。
     *
     * @param  int  $userId  用谁的身份问（点按钮的人，或者规则最后修改人）。forms-service 缺用户号时会记到固定的
     *                       用户号上（审计 Z-044），所以必须给；不大于 0 按「取不到」算，不发请求。
     * @return list<array<string, mixed>>|null
     */
    public function fieldSchema(int $userId, int $systemId, int $definitionId): ?array
    {
        $companyId = $this->context->id();
        if ($userId <= 0 || $systemId <= 0 || $definitionId <= 0) {
            return null;
        }
        $key = "docgen:schema:{$companyId}:{$systemId}:{$definitionId}";
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }
        $resp = $this->base($systemId, $userId)->get($this->baseUrl.'/api/v1/forms/designer/definitions', ['definition_id' => $definitionId]);
        if (! $resp->successful()) {
            return null;
        }
        $definition = $resp->json('definition');
        // 定义必须就是这个系统里的：别的系统的定义号不认
        if (is_array($definition) && isset($definition['system_id']) && (int) $definition['system_id'] !== $systemId) {
            return null;
        }
        $fields = $resp->json('schema.fieldSchema');
        if (! is_array($fields)) {
            return null;
        }
        $fields = array_values(array_filter($fields, 'is_array'));
        Cache::put($key, $fields, 600);

        return $fields;
    }

    /**
     * 定义属于哪个栏目：['system_id' => , 'column_id' => ]。取不到返回 null。
     *
     * @return array{system_id: int, column_id: int}|null
     */
    public function definitionScope(int $userId, int $systemId, int $definitionId): ?array
    {
        if ($userId <= 0 || $systemId <= 0 || $definitionId <= 0) {
            return null;
        }
        $resp = $this->base($systemId, $userId)->get($this->baseUrl.'/api/v1/forms/designer/definitions', ['definition_id' => $definitionId]);
        $definition = $resp->successful() ? $resp->json('definition') : null;
        if (! is_array($definition)) {
            return null;
        }

        return ['system_id' => (int) ($definition['system_id'] ?? 0), 'column_id' => (int) ($definition['column_id'] ?? 0)];
    }

    /** 这个栏目最新保存的表单定义号（和平台填单页同一个取法）。取不到、对不上栏目都返回 null */
    public function latestDefinitionId(int $userId, int $systemId, int $columnId): ?int
    {
        if ($userId <= 0 || $systemId <= 0 || $columnId <= 0) {
            return null;
        }
        $resp = $this->base($systemId, $userId)->get($this->baseUrl.'/api/v1/forms/designer/definitions', ['system_id' => $systemId, 'column_id' => $columnId]);
        if ($resp->serverError() || $resp->status() === 429) {
            throw new RuntimeException('forms-service latest definition failed: '.$resp->status());   // 问不到，不是没有
        }
        $definition = $resp->successful() ? $resp->json('definition') : null;
        if (! is_array($definition) || (int) ($definition['system_id'] ?? 0) !== $systemId || (int) ($definition['column_id'] ?? 0) !== $columnId) {
            return null;
        }
        $id = (int) ($definition['id'] ?? 0);

        return $id > 0 ? $id : null;
    }

    /** @var array<string, array<string, int>> 「企业:系统:定义」→ 归属参数（进程内缓存；定义的归属不会变） */
    private array $scopeParamsCache = [];

    /**
     * 带权限头（X-Form-Access-Enforce）直连 forms-service 时，要把 definition 真正所属的应用和栏目一并带上：
     * forms-service 的栏目核对（Jdy2FormAccessColumnGuard）拿这两个参数和 definition 的真实归属比对。
     * 网关转发时由网关补；本服务是直连，以前只带 definition_id，于是读来源单据、读规则表全部 403（复核 R3-01）。
     * 取不到归属（定义不存在、表单服务出错）就两个都不带，由后面的请求自己报错，不传半截。
     *
     * @return array<string, int>
     */
    private function scopeParams(int $userId, int $systemId, int $definitionId): array
    {
        // 本类是容器单例，worker 一个进程会轮着处理多家企业：键里必须带企业号
        $key = $this->context->id().':'.$systemId.':'.$definitionId;
        if (! isset($this->scopeParamsCache[$key])) {
            $scope = $this->definitionScope($userId, $systemId, $definitionId);
            if ($scope === null || $scope['system_id'] <= 0 || $scope['column_id'] <= 0) {
                return [];   // 不缓存失败：下一次再问
            }
            $this->scopeParamsCache[$key] = ['system_id' => $scope['system_id'], 'column_id' => $scope['column_id']];
        }

        return $this->scopeParamsCache[$key];
    }

    /**
     * 一条记录的详情（主表值 + 子表各行）。$access 是「谁在看」的数据权限，必须给。
     * 看不到、不存在、已删除都返回 null（不区分，免得透露「有这条但你没权限」）。
     *
     * @return array<string, mixed>|null
     */
    public function detail(int $userId, int $systemId, int $definitionId, string $recordId, FormAccess $access): ?array
    {
        if (! $access->canRead || ! $this->isRecordId($recordId)) {
            return null;
        }
        $resp = $this->base($systemId, $userId)
            ->withHeaders($access->toFormHeaders())
            ->get($this->baseUrl.'/api/v1/forms/instances/detail', [
                'definition_id' => $definitionId,
                'mongo_instance_id' => $recordId,
            ] + $this->scopeParams($userId, $systemId, $definitionId));
        if ($resp->status() >= 500) {
            throw new RuntimeException('forms-service detail failed: '.$resp->status());
        }
        if (! $resp->successful() || ! is_array($resp->json()) || ! is_array($resp->json('root_values'))) {
            return null;
        }

        return $resp->json();
    }

    /**
     * 一张表单里已提交的全部记录的主表值（按规则表匹配时读「规则表」用）。
     * 不按某个人的数据范围读（FormAccess::system）：读到的内容只按规则的设置写进目标单据，不回给浏览器；
     * 能不能拿这张表来匹配，在保存规则时查过配规则的人有它的设计权限（RuleValidator::lookups）。
     * 列表接口按栏目列（上游 FormInstanceService::listInstances），表单重新发布以前建的记录也在里面。
     *
     * 超过 $max 条返回 null（规则表不该这么大，不硬读）；表单服务出错抛 RuntimeException。
     *
     * @return list<array{id: string, created_at: string, root_values: array<string, mixed>}>|null
     */
    public function listRecords(int $userId, int $systemId, int $definitionId, int $max): ?array
    {
        $out = [];
        $perPage = 100;
        for ($page = 1; $page <= 50; $page++) {
            $resp = $this->base($systemId, $userId)
                ->withHeaders(FormAccess::system()->toFormHeaders())
                ->get($this->baseUrl.'/api/v1/forms/instances', [
                    'definition_id' => $this->positive($definitionId), 'page' => $page, 'per_page' => $perPage,
                ] + $this->scopeParams($userId, $systemId, $definitionId));
            $items = $resp->successful() ? $resp->json('items') : null;
            if (! is_array($items)) {
                throw new RuntimeException('forms-service list failed: '.$resp->status());
            }
            if ((int) ($resp->json('pagination.total') ?? 0) > $max) {
                return null;
            }
            foreach ($items as $item) {
                $id = is_array($item) ? (string) ($item['mongo_instance_id'] ?? '') : '';
                // 草稿不算数：规则还没写完
                if (! $this->isRecordId($id) || ($item['status'] ?? '') === 'draft' || ! is_array($item['root_values'] ?? null)) {
                    continue;
                }
                $out[] = ['id' => $id, 'created_at' => (string) ($item['created_at'] ?? ''), 'root_values' => $item['root_values']];
                if (count($out) > $max) {
                    return null;
                }
            }
            if (count($items) < $perPage) {
                break;
            }
        }

        return $out;
    }

    /**
     * 规则表很大时：按条件到库里找「可能对得上」的记录。只会多、不会漏，到底对不对得上仍由 LookupResolver 判断。
     * 读的范围和 listRecords 一样（本企业、这个栏目、已提交的）；限条数、限时间。
     *
     * @param  list<list<array{code: string, id: string, given: list<string>, blank_any: bool}>>  $queries  满足其中一组就要
     * @return array{state: string, items: list<array{id: string, created_at: string, root_values: array<string, mixed>}>}
     *                                                                                                                    state：ok；too_many 找到的太多；too_big 表太大；unsupported 表单服务不认（还是老版本）
     */
    public function lookupCandidates(int $systemId, int $definitionId, array $queries, int $max): array
    {
        $seconds = max(1, min(15, (int) config('docgen.lookup_seconds')));
        try {
            $resp = Http::acceptJson()->asJson()->connectTimeout(5)->timeout($seconds + 5)
                ->withHeaders(['X-Docgen-Internal-Token' => $this->internalToken])
                ->post($this->baseUrl.'/api/v1/internal/docgen/lookup-candidates', [
                    'company_id' => $this->context->id(), 'system_id' => $this->positive($systemId), 'definition_id' => $this->positive($definitionId),
                    'max' => $max, 'scan_max' => (int) config('docgen.lookup_scan_max'), 'seconds' => $seconds, 'queries' => $queries,
                ]);
        } catch (ConnectionException) {
            throw new PlatformUnavailable(PlatformUnavailable::MESSAGE);
        }
        // 老版本没有这个入口，或者参数它不认：再试也没用
        if (in_array($resp->status(), [403, 404, 422], true)) {
            return ['state' => 'unsupported', 'items' => []];
        }
        $state = $resp->json('state');
        if (! $resp->successful() || ! in_array($state, ['ok', 'too_many', 'too_big'], true)) {
            throw new PlatformUnavailable(PlatformUnavailable::MESSAGE);
        }

        return ['state' => $state, 'items' => array_values(array_filter((array) $resp->json('items'), 'is_array'))];
    }

    /**
     * 内部建单：按给定的创建人建一条记录，带防重复键。只读字段不剔除。
     *
     * @param  array<string, mixed>  $rootValues
     * @param  array<string, list<array<string, mixed>>>  $subformValues
     * @return array{outcome: string, record_id: string|null, approval: mixed, message: string}
     */
    public function internalCreate(
        int $createdBy,
        int $systemId,
        int $definitionId,
        string $submitMode,
        array $rootValues,
        array $subformValues,
        string $idemKey,
        string $note = '',
    ): array {
        if ($this->internalToken === '') {
            return $this->outcome(self::INVALID, null, null, '没有配置内部口令（DOCGEN_INTERNAL_TOKEN），不能生成');
        }
        try {
            $resp = Http::timeout(max($this->timeout, 40))->acceptJson()->asJson()
                // 内部建单入口认的是 X-Docgen-Internal-Token；身份头和平台内部口令一并带上：
                // forms-service 以后不接受缺身份头的请求（审计 Z-044），创建人就是这张单据「以谁的名义」的那个人
                ->withHeaders(['X-Docgen-Internal-Token' => $this->internalToken, 'X-System-Id' => (string) $this->positive($systemId)]
                    + ServiceAuth::identity($this->context->id(), $this->positive($createdBy)))
                ->post($this->baseUrl.'/api/v1/internal/docgen/instances', [
                    'company_id' => $this->context->id(),
                    'created_by' => $this->positive($createdBy),
                    'system_id' => $this->positive($systemId),
                    'definition_id' => $this->positive($definitionId),
                    'submit_mode' => $submitMode === 'draft' ? 'draft' : 'submit',
                    'root_values' => $rootValues === [] ? (object) [] : $rootValues,
                    'subform_values' => $subformValues === [] ? (object) [] : $subformValues,
                    'idem_key' => $idemKey,
                ] + ($note !== '' ? ['note' => $note] : []));
        } catch (ConnectionException $e) {
            // 超时也在这里：建没建成不知道，但防重复键没变，原样重试是安全的
            return $this->outcome(self::RETRY, null, null, '连不上表单服务或超时');
        }

        $status = $resp->status();
        $code = (string) ($resp->json('code') ?? '');
        $message = (string) ($resp->json('message') ?? '');
        if ($status === 200 || $status === 201) {
            $recordId = (string) ($resp->json('mongo_instance_id') ?? '');
            if (! $this->isRecordId($recordId)) {
                return $this->outcome(self::RETRY, null, null, '表单服务返回的记录号不对');
            }

            return $this->outcome($resp->json('replayed') ? self::REPLAYED : self::CREATED, $recordId, $resp->json('approval'), '');
        }
        if ($status === 409) {
            return match ($code) {
                'DOCGEN_IN_PROGRESS' => $this->outcome(self::IN_PROGRESS, null, null, '上一个相同的请求还在进行'),
                'DOCGEN_UNCERTAIN' => $this->outcome(self::UNCERTAIN, null, null, '上一次生成中途中断，是否已经建出单据不确定'),
                default => $this->outcome(self::RETRY, null, null, $message),
            };
        }
        if ($status === 422) {
            return $this->outcome(self::INVALID, null, null, $message !== '' ? $message : '表单服务拒绝了这份数据');
        }
        if ($status === 403) {
            return $this->outcome(self::INVALID, null, null, '内部口令不对（两边的 DOCGEN_INTERNAL_TOKEN 不一致）');
        }
        if ($status === 404) {
            return $this->outcome(self::INVALID, null, null, '表单服务没有内部建单入口（overlay 没叠上）');
        }

        return $this->outcome(self::RETRY, null, null, $code !== '' ? $code : ('表单服务返回 '.$status));
    }

    /**
     * 内部回写：改一条已有记录主表的只读字段（表单服务 overlay 的 DocgenWritebackController）。
     * 不判断锁定、不启流；字段是不是只读、类型在不在名单里，表单服务按 $definitionId 的定义再查一遍。
     * 同样的请求再发一遍结果一样，所以连不上、超时都可以原样重试。
     *
     * @param  array<string, mixed>  $set  字段 code => 值；null = 清空
     * @return array{outcome: string, changed: list<string>, message: string}
     *                                                                         outcome：written 写了（changed 是真的改了的字段）/ gone 记录不在了 / invalid 被拒绝 / retry 稍后再试
     */
    public function internalWrite(int $systemId, int $columnId, int $definitionId, string $recordId, array $set): array
    {
        $out = static fn (string $outcome, array $changed, string $message): array => [
            'outcome' => $outcome, 'changed' => $changed, 'message' => mb_substr($message, 0, 400),
        ];
        if ($this->internalToken === '') {
            return $out(self::INVALID, [], '没有配置内部口令（DOCGEN_INTERNAL_TOKEN），不能回写');
        }
        if ($set === [] || ! $this->isRecordId($recordId)) {
            return $out(self::INVALID, [], '回写的内容不对');
        }
        try {
            $resp = Http::timeout($this->timeout)->acceptJson()->asJson()
                ->withHeaders(['X-Docgen-Internal-Token' => $this->internalToken])
                ->patch($this->baseUrl.'/api/v1/internal/docgen/instances/fields', [
                    'company_id' => $this->context->id(),
                    'system_id' => $this->positive($systemId),
                    'column_id' => $this->positive($columnId),
                    'definition_id' => $this->positive($definitionId),
                    'record_id' => $recordId,
                    'set' => $set,
                ]);
        } catch (ConnectionException) {
            return $out(self::RETRY, [], '连不上表单服务或超时');
        }

        $status = $resp->status();
        $message = (string) ($resp->json('message') ?? '');
        if ($status === 200 && $resp->json('ok') === true) {
            $changed = array_values(array_filter(is_array($resp->json('changed')) ? $resp->json('changed') : [], 'is_string'));

            return $out(self::WRITTEN, $changed, '');
        }
        if ($status === 404 && $resp->json('code') === 'DOCGEN_NOT_FOUND') {
            return $out(self::GONE, [], $message !== '' ? $message : '记录不存在或已删除');
        }
        if ($status === 422) {
            return $out(self::INVALID, [], $message !== '' ? $message : '表单服务拒绝了这次回写');
        }
        if ($status === 403) {
            return $out(self::INVALID, [], '内部口令不对（两边的 DOCGEN_INTERNAL_TOKEN 不一致）');
        }
        if ($status === 404 || $status === 405) {
            return $out(self::INVALID, [], '表单服务没有内部回写入口（overlay 没叠上）');
        }

        return $out(self::RETRY, [], '表单服务返回 '.$status);
    }

    /**
     * 内部入口：按「来源标识列」认行，改一条已有记录某张子表里几行的几列；顺带把这张子表现在的每一行读回来
     * （表单服务 overlay 的 DocgenWritebackController::rows）。跟随来源用。
     * 不判断锁定、不启流、不推消息；只动点了名的列，没对上行的不算错（matched = 0，行被人删了）。
     * $rows 可以是空的：只读行，不改。同样的请求再发一遍结果一样，可以原样重试。
     *
     * @param  string  $keyCode  来源标识列的 code
     * @param  list<array{key: string, set: array<string, mixed>}>  $rows  key = 来源记录号；set = 列 code => 值（null = 清空）
     * @return array{outcome: string, rows: list<array{key: string, matched: int, changed: list<string>}>, lines: list<array<string, mixed>>, message: string}
     */
    public function internalRows(int $systemId, int $columnId, int $definitionId, string $recordId, string $subformId, string $keyCode, array $rows): array
    {
        $out = static fn (string $outcome, array $rows, array $lines, string $message): array => [
            'outcome' => $outcome, 'rows' => $rows, 'lines' => $lines, 'message' => mb_substr($message, 0, 400),
        ];
        if ($this->internalToken === '') {
            return $out(self::INVALID, [], [], '没有配置内部口令（DOCGEN_INTERNAL_TOKEN），不能更新');
        }
        if (! $this->isRecordId($recordId) || $subformId === '' || $keyCode === '') {
            return $out(self::INVALID, [], [], '要更新的内容不对');
        }
        try {
            $resp = Http::timeout($this->timeout)->acceptJson()->asJson()
                ->withHeaders(['X-Docgen-Internal-Token' => $this->internalToken])
                ->patch($this->baseUrl.'/api/v1/internal/docgen/instances/rows', [
                    'company_id' => $this->context->id(),
                    'system_id' => $this->positive($systemId),
                    'column_id' => $this->positive($columnId),
                    'definition_id' => $this->positive($definitionId),
                    'record_id' => $recordId,
                    'subform_id' => $subformId,
                    'key_code' => $keyCode,
                    // 空的 set 要发成 {}，不是 []
                    'rows' => array_map(static fn (array $r): array => ['key' => (string) $r['key'], 'set' => (object) $r['set']], array_values($rows)),
                ]);
        } catch (ConnectionException) {
            return $out(self::RETRY, [], [], '连不上表单服务或超时');
        }

        $status = $resp->status();
        $message = (string) ($resp->json('message') ?? '');
        if ($status === 200 && $resp->json('ok') === true) {
            $done = [];
            foreach (is_array($resp->json('rows')) ? $resp->json('rows') : [] as $r) {
                if (is_array($r) && is_string($r['key'] ?? null)) {
                    $done[] = [
                        'key' => $r['key'], 'matched' => (int) ($r['matched'] ?? 0),
                        'changed' => array_values(array_filter(is_array($r['changed'] ?? null) ? $r['changed'] : [], 'is_string')),
                    ];
                }
            }
            $lines = array_values(array_filter(is_array($resp->json('lines')) ? $resp->json('lines') : [], 'is_array'));

            return $out(self::WRITTEN, $done, $lines, '');
        }
        if ($status === 404 && $resp->json('code') === 'DOCGEN_NOT_FOUND') {
            return $out(self::GONE, [], [], $message !== '' ? $message : '记录不存在或已删除');
        }
        if ($status === 422) {
            return $out(self::INVALID, [], [], $message !== '' ? $message : '表单服务拒绝了这次更新');
        }
        if ($status === 403) {
            return $out(self::INVALID, [], [], '内部口令不对（两边的 DOCGEN_INTERNAL_TOKEN 不一致）');
        }
        if ($status === 404 || $status === 405) {
            return $out(self::INVALID, [], [], '表单服务没有「改子表的行」这个内部入口（overlay 没叠上）');
        }

        return $out(self::RETRY, [], [], '表单服务返回 '.$status);
    }

    /**
     * 自动化：哪些普通表单刚提交（表单服务 overlay 的 Jdy2RecordEventsController）。只有编号和时间，没有表单内容。
     * 问不到返回 null。
     *
     * @param  list<string>  $sources  「系统号:栏目号」
     * @return array{enabled: bool, now_ts: int, settled_id: int|null, items: list<array{id: int, system_id: int, column_id: int, record_id: string, source: string, actor_id: int, occurred_ts: int, created_ts: int}>}|null
     */
    public function recordEvents(array $sources, int $afterId, int $limit): ?array
    {
        if ($this->internalToken === '' || $sources === []) {
            return null;
        }
        try {
            $resp = Http::timeout($this->timeout)->acceptJson()
                ->withHeaders(['X-Docgen-Internal-Token' => $this->internalToken] + ServiceAuth::token())
                ->get($this->baseUrl.'/api/v1/internal/docgen/record-events', [
                    'company_id' => $this->context->id(), 'sources' => implode(',', $sources), 'after_id' => $afterId, 'limit' => $limit,
                ]);
        } catch (ConnectionException) {
            return null;
        }
        if (! $resp->successful() || ! is_array($resp->json('items'))) {
            return null;
        }
        $items = [];
        foreach ($resp->json('items') as $i) {
            if (is_array($i) && (int) ($i['id'] ?? 0) > 0 && $this->isRecordId((string) ($i['record_id'] ?? ''))) {
                $items[] = [
                    'id' => (int) $i['id'], 'system_id' => (int) $i['system_id'], 'column_id' => (int) $i['column_id'],
                    'record_id' => (string) $i['record_id'], 'source' => mb_substr((string) ($i['source'] ?? ''), 0, 16), 'actor_id' => max(0, (int) ($i['actor_id'] ?? 0)),
                    'occurred_ts' => (int) $i['occurred_ts'], 'created_ts' => (int) $i['created_ts'],
                ];
            }
        }

        return [
            'enabled' => $resp->json('enabled') !== false,
            'now_ts' => (int) $resp->json('now_ts'),
            // 这个编号以前（含）的都已经落定，不会再冒出更小的；老版本的表单服务不回，是 null
            'settled_id' => is_int($resp->json('settled_id')) ? $resp->json('settled_id') : null,
            'items' => $items,
        ];
    }

    public function isRecordId(string $id): bool
    {
        return strlen($id) === 24 && ctype_xdigit($id);
    }

    /** @return array{outcome: string, record_id: string|null, approval: mixed, message: string} */
    private function outcome(string $outcome, ?string $recordId, mixed $approval, string $message): array
    {
        return ['outcome' => $outcome, 'record_id' => $recordId, 'approval' => $approval, 'message' => mb_substr($message, 0, 400)];
    }

    private function base(int $systemId, int $userId): PendingRequest
    {
        // 每个请求都带身份头和平台内部口令：没有「不带用户号」的请求（ServiceAuth）
        return Http::timeout($this->timeout)->acceptJson()->withHeaders(
            ['X-System-Id' => (string) $this->positive($systemId)]
            + ServiceAuth::identity($this->context->id(), $this->positive($userId)),
        );
    }

    private function positive(int $value): int
    {
        if ($value <= 0) {
            throw new InvalidArgumentException('id must be positive');
        }

        return $value;
    }
}
