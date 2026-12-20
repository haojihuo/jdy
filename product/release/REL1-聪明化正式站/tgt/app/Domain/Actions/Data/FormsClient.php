<?php

namespace App\Domain\Actions\Data;

use App\Domain\Actions\ActionRefused;
use App\Domain\Actions\AiFlowGuard;
use App\Insight\Access\FormAccess;
use App\Support\ServiceAuth;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * 以操作人本人的身份、按他在这张表单上的数据权限，读写表单服务里的记录。
 *
 * 每个请求都带 FormAccess 的强制头（X-Form-*），表单服务按它过滤可见范围、判断能不能新增和修改；
 * 同时带上表单所属的应用和栏目，让表单服务核对「权限头算的是不是这张表」。不提供不带权限头的调用方式。
 * 写方法都先过 AiFlowGuard：AI 对话过程中调不动。
 */
class FormsClient
{
    private const TIMEOUT = 30;

    public function __construct(
        private readonly int $companyId,
        private readonly int $userId,
        private readonly int $systemId,
        private readonly int $columnId,
        private readonly FormAccess $access,
    ) {}

    /** @return array{id: int, schema: FormSchema} */
    public function definition(): array
    {
        $r = $this->call(fn (PendingRequest $c): Response => $c->get($this->url('/api/v1/forms/designer/definitions'), $this->scope()));
        if ($r->status() === 404) {
            throw new ActionRefused('这张表单还没有发布到正式系统，没有数据可以操作。');
        }
        $this->readable($r);
        // 表单服务的返回是 {definition: {id, title, …}, schema, …}
        $id = (int) ($r->json('definition.id') ?? 0);
        $schema = $r->json('schema');
        $fields = is_array($schema['fieldSchema'] ?? null) ? $schema['fieldSchema'] : [];
        if ($id <= 0 || $fields === []) {
            throw new ActionRefused('暂时读不到这张表单的字段，请稍后再试。');
        }
        $title = trim((string) ($schema['formSchema']['title'] ?? '')) ?: trim((string) $r->json('definition.title')) ?: '这张表单';

        return ['id' => $id, 'schema' => new FormSchema($title, $fields)];
    }

    /**
     * @param  list<array{fieldId: string, operator: string, value: mixed}>  $filters
     * @param  array<string, string>  $fieldTypes
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function query(int $definitionId, array $filters, string $matchMode, array $fieldTypes, int $perPage): array
    {
        $r = $this->call(fn (PendingRequest $c): Response => $c->post($this->url('/api/v1/forms/instances/query'), $this->scope() + [
            'definition_id' => $definitionId,
            'filters' => $filters,
            'filter_match_mode' => $matchMode,
            'field_types' => $fieldTypes === [] ? (object) [] : $fieldTypes,
            'page' => 1,
            'per_page' => $perPage,
        ]));
        $this->readable($r);
        $items = $r->json('items');
        $total = $r->json('pagination.total');
        if (! is_array($items) || ! is_numeric($total)) {
            throw new ActionRefused('暂时查不到数据，请稍后再试。');
        }

        return ['items' => array_values(array_filter($items, 'is_array')), 'total' => (int) $total];
    }

    /** @return array<string, mixed>|null null = 没有了，或者不在他的可见范围里 */
    public function detail(int $definitionId, string $recordId): ?array
    {
        $r = $this->call(fn (PendingRequest $c): Response => $c->get($this->url('/api/v1/forms/instances/detail'), $this->scope() + [
            'definition_id' => $definitionId, 'mongo_instance_id' => $recordId,
        ]));
        if (in_array($r->status(), [403, 404], true)) {
            return null;
        }
        $this->readable($r);
        $data = $r->json();

        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $values */
    public function create(int $definitionId, array $values, bool $draft, string $idempotencyKey): void
    {
        AiFlowGuard::assertHumanTriggered('写业务数据');
        $this->written($this->call(fn (PendingRequest $c): Response => $c->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post($this->url('/api/v1/forms/instances'), $this->scope() + [
                'definition_id' => $definitionId,
                'submit_mode' => $draft ? 'draft' : 'submit',
                'root_values' => $values === [] ? (object) [] : $values,
                'subform_values' => (object) [],
            ]), true), '新增');
    }

    /** @param array<string, mixed> $values 只传要改的字段，其余保持不变 */
    public function update(int $definitionId, string $recordId, array $values, string $expectedUpdatedAt): void
    {
        AiFlowGuard::assertHumanTriggered('写业务数据');
        $this->written($this->call(fn (PendingRequest $c): Response => $c->patch($this->url('/api/v1/forms/instances'), $this->scope() + [
            'definition_id' => $definitionId,
            'mongo_instance_id' => $recordId,
            'root_values' => $values,
            'expected_updated_at' => $expectedUpdatedAt,
        ]), true), '修改');
    }

    /** 平台的删除：标记删除，不是物理删除 */
    public function delete(int $definitionId, string $recordId): void
    {
        AiFlowGuard::assertHumanTriggered('写业务数据');
        $this->written($this->call(fn (PendingRequest $c): Response => $c->delete($this->url('/api/v1/forms/instances').'?'.http_build_query($this->scope()), $this->scope() + [
            'definition_id' => $definitionId,
            'mongo_instance_id' => $recordId,
        ]), true), '删除');
    }

    /** @param callable(PendingRequest): Response $fn */
    private function call(callable $fn, bool $write = false): Response
    {
        try {
            return $fn(Http::timeout(self::TIMEOUT)->connectTimeout(5)->acceptJson()->asJson()->withHeaders([
                'X-Company-Id' => (string) $this->companyId,
                'X-User-Id' => (string) $this->userId,
                'X-System-Id' => (string) $this->systemId,
            ] + $this->access->toFormHeaders() + ServiceAuth::token()));
        } catch (ConnectionException) {
            throw new ActionRefused($write
                ? '没有收到处理结果，可能已经生效，也可能没有。请到表单里核对后再决定要不要重做。'
                : '表单服务暂时连不上，请稍后再试。');
        }
    }

    private function readable(Response $r): void
    {
        if ($r->status() === 403) {
            throw new ActionRefused('你没有查看这张表单数据的权限，请联系系统管理员开通。');
        }
        if ($r->failed()) {
            throw new ActionRefused('暂时查不到数据，请稍后再试。');
        }
    }

    private function written(Response $r, string $verb): void
    {
        if ($r->successful()) {
            return;
        }
        $code = (string) ($r->json('code') ?? '');
        $message = trim((string) ($r->json('message') ?? ''));
        // 上游的提示有中文（表单规则、套餐用量）也有英文内部话；只有中文的才给用户看
        $readable = preg_match('/\p{Han}/u', $message) === 1 ? mb_substr($message, 0, 200) : '';

        throw new ActionRefused(match (true) {
            $code === 'INSTANCE_STALE' => '这条记录刚被别人改过，没有动它。请重新说一遍，我按最新内容列给你确认',
            $r->status() === 402 => $readable !== '' ? $readable : '套餐用量不够，没有'.$verb,
            $r->status() === 403 => '你没有'.$verb.'这条记录的权限',
            $r->status() === 404 => '这条记录已经不在了',
            $r->status() === 409 && str_contains($code, 'IDEMPOTENCY') => '这条正在处理或结果还没确认，请到表单里核对，不要重复操作',
            $r->status() === 409 => $readable !== '' ? $readable : '这条记录正在审批或已归档，不能'.$verb,
            $r->status() === 502 || $r->status() === 504 => '没有收到明确结果，请到表单里核对后再决定要不要重做',
            $readable !== '' => $readable,
            $r->status() === 422 => '内容不符合这张表单的填写要求，没有'.$verb,
            default => '系统暂时没有处理成功，请稍后核对一下再试',
        });
    }

    /** @return array{system_id: int, column_id: int} */
    private function scope(): array
    {
        return ['system_id' => $this->systemId, 'column_id' => $this->columnId];
    }

    private function url(string $path): string
    {
        return rtrim((string) config('atomic.forms_url'), '/').$path;
    }
}
