<?php

namespace App\Domain\CubeBuild;

use App\Support\ServiceAuth;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 读真实系统的现状（契约 37 · 2：真实系统是唯一的准绳）。只读、不缓存，以操作人本人的身份读。
 * 读不到一律抛 CUBE_CHECK_FAILED，不把「查不到」当成「没有」。
 */
class SystemReader
{
    private const POOL = 10;

    /** @return array<string, mixed>|null null = 没有这个系统 */
    public function system(int $companyId, int $userId, int $app): ?array
    {
        $r = $this->get($companyId, $userId, $app, 'company', "/api/v1/system-apps/{$app}");
        if ($r->status() === 404) {
            return null;
        }
        $body = $this->body($r);

        return $body['data'] ?? $body;
    }

    /**
     * 这个人在本企业的成员状态（用户服务 user_companies.member_status）：active、frozen（停用）；
     * 不在企业里（离开了）或账号没了时是 null。回包里还有手机号，只取状态，别的不碰。查不了抛 checkFailed。
     */
    public function memberStatus(int $companyId, int $userId): ?string
    {
        $body = $this->body($this->get($companyId, $userId, 0, 'users', '/api/v1/users/batch', ['ids' => (string) $userId, 'company_id' => $companyId]));
        foreach ((array) ($body['items'] ?? []) as $item) {
            if (is_array($item) && (int) ($item['id'] ?? 0) === $userId) {
                $status = $item['member_status'] ?? null;

                return is_string($status) && $status !== '' ? $status : null;
            }
        }

        return null;
    }

    /** @return array{super: bool, maintain: bool} */
    public function permission(int $companyId, int $userId): array
    {
        $body = $this->body($this->get($companyId, $userId, 0, 'company', '/api/v1/internal/admin-perm/effective', ['user_id' => $userId]));
        $level = (string) ($body['permission_level'] ?? '');
        $super = $level === 'super_admin';

        return ['super' => $super, 'maintain' => $super || ($level === 'admin' && in_array('formDesignerMaintain', (array) ($body['perm_keys'] ?? []), true))];
    }

    /** @return list<int> 这个人能搭建的系统 */
    public function designableIds(int $companyId, int $userId): array
    {
        $body = $this->body($this->get($companyId, $userId, 0, 'company', '/api/v1/system-apps/designable'));
        $rows = is_array($body['data'] ?? null) ? $body['data'] : $body;

        return array_values(array_map(static fn ($r) => (int) ($r['id'] ?? 0), array_filter($rows, 'is_array')));
    }

    /** @return list<array<string, mixed>> 摊平的栏目 */
    public function columns(int $companyId, int $userId, int $app): array
    {
        $body = $this->body($this->get($companyId, $userId, $app, 'company', "/api/v1/system-apps/{$app}/columns/tree"));
        $out = [];
        $walk = static function (array $nodes) use (&$walk, &$out): void {
            foreach ($nodes as $n) {
                if (! is_array($n)) {
                    continue;
                }
                $children = is_array($n['children'] ?? null) ? $n['children'] : [];
                unset($n['children']);
                $out[] = $n;
                $walk($children);
            }
        };
        $walk(is_array($body['data'] ?? null) ? $body['data'] : $body);

        return $out;
    }

    /** @param list<array<string, mixed>> $columns  @return list<array<string, mixed>> */
    public static function forms(array $columns): array
    {
        return array_values(array_filter($columns, static fn ($c) => in_array($c['node_type'] ?? '', ['form', 'flow_form'], true)));
    }

    /** @param list<int> $columnIds  @return list<int> 已经发布给人用的表单 */
    public function published(int $companyId, int $userId, int $app, array $columnIds): array
    {
        $bodies = $this->many($companyId, $userId, $app, 'company', array_combine($columnIds, array_map(static fn ($id) => ["/api/v1/system-apps/{$app}/columns/{$id}/publish", []], $columnIds)));

        return array_values(array_filter($columnIds, static function ($id) use ($bodies): bool {
            $b = $bodies[$id]['data'] ?? $bodies[$id] ?? [];

            return (int) ($b['id'] ?? 0) > 0 && ($b['scopes'] ?? []) !== [];
        }));
    }

    /** 有没有给这个系统加过能用它的人。查不到（没权限、服务忙）返回 null，不影响别的 */
    public function hasMembers(int $companyId, int $userId, int $app): ?bool
    {
        try {
            $b = $this->body($this->get($companyId, $userId, $app, 'company', "/api/v1/system-apps/{$app}/access-members"));
        } catch (Throwable) {
            return null;
        }
        $list = $b['data'] ?? $b['items'] ?? $b['members'] ?? $b;

        return is_array($list) && array_is_list($list) ? $list !== [] : null;
    }

    /** @return array{id: int|null, title: ?string, fields: list<array<string, mixed>>} id 为 null = 还没保存过 */
    public function definition(int $companyId, int $userId, int $app, int $columnId): array
    {
        return $this->definitions($companyId, $userId, $app, [$columnId])[$columnId];
    }

    /** @param list<int> $columnIds  @return array<int, array{id: int|null, title: ?string, fields: list<array<string, mixed>>}> */
    public function definitions(int $companyId, int $userId, int $app, array $columnIds): array
    {
        $bodies = $this->many($companyId, $userId, $app, 'forms', array_combine($columnIds, array_map(static fn ($id) => ['/api/v1/forms/designer/definitions', ['system_id' => $app, 'column_id' => $id]], $columnIds)));
        $out = [];
        foreach ($columnIds as $id) {
            $b = $bodies[$id]['data'] ?? $bodies[$id];
            $fields = [];
            foreach ((array) ($b['schema']['fieldSchema'] ?? []) as $f) {
                if (is_array($f) && is_string($f['id'] ?? null)) {
                    $special = is_array($f['specialSettings'] ?? null) ? $f['specialSettings'] : [];
                    $fields[] = [
                        'id' => $f['id'], 'label' => (string) ($f['label'] ?? ''), 'type' => (string) ($f['type'] ?? ''), 'required' => (bool) ($f['required'] ?? false),
                        'parent' => is_string($f['parentId'] ?? null) ? $f['parentId'] : null,
                        'options' => array_values(array_filter(array_map(static fn ($o) => is_array($o) ? (string) ($o['label'] ?? '') : '', (array) ($special['options'] ?? [])))),
                        'source_column_id' => is_numeric($special['sourceFormId'] ?? null) ? (int) $special['sourceFormId'] : null,
                    ];
                }
            }
            // 表单服务回的是 {definition: {id, title…}, schema}；没保存过是 404
            $d = (array) ($b['definition'] ?? []);
            if ($b !== [] && (int) ($d['id'] ?? 0) <= 0) {
                throw $this->failed('forms', 'definition without id'); // 认不出版本就不能说「没人存过」，否则会盖掉人的
            }
            $out[$id] = ['id' => (int) ($d['id'] ?? 0) ?: null, 'title' => isset($d['title']) ? (string) $d['title'] : null, 'fields' => $fields];
        }

        return $out;
    }

    /**
     * AI 该照着哪一版改：平台默认给启用中那版；人启用后又点了「新增版本」的话，最新一版是「设计中」，就用它。更早留下的设计中版本不算。
     *
     * @return array{id: int|null, status: ?string, mark: ?string, nodes: list<array<string, mixed>>}
     */
    public function flow(int $companyId, int $userId, int $app, int $columnId): array
    {
        $at = ['system_id' => $app, 'column_id' => $columnId];
        $r = $this->get($companyId, $userId, $app, 'workflow', '/api/v1/approval-flows/current', $at);
        $b = $r->status() === 404 ? [] : $this->body($r);
        $b = is_array($b['data'] ?? null) ? $b['data'] : $b;
        if (! in_array($b['status'] ?? 'draft', ['draft', null], true)) {
            $list = $this->body($this->get($companyId, $userId, $app, 'workflow', '/api/v1/approval-flows', $at));
            $all = array_values(array_filter((array) ($list['items'] ?? []), 'is_array'));
            usort($all, static fn ($x, $y) => (int) ($y['version'] ?? 0) <=> (int) ($x['version'] ?? 0));
            if (($all[0]['status'] ?? '') === 'draft') {
                $b = $this->body($this->get($companyId, $userId, $app, 'workflow', '/api/v1/approval-flows/'.(int) $all[0]['id'], ['system_id' => $app]));
                $b = is_array($b['data'] ?? null) ? $b['data'] : $b;
            }
        }

        return [
            'id' => (int) ($b['id'] ?? 0) ?: null,
            'status' => isset($b['status']) ? (string) $b['status'] : null,
            'mark' => isset($b['updated_at']) ? (string) $b['updated_at'] : null,
            'nodes' => array_values(array_filter((array) ($b['flow']['nodes'] ?? $b['nodes'] ?? []), 'is_array')),
        ];
    }

    /** 栏目目录，给规划用 @return array<string, mixed> */
    public function catalog(int $companyId, int $userId, int $app, bool $versions = false): array
    {
        $system = $this->system($companyId, $userId, $app) ?? throw CubeError::notFound();
        $columns = $this->columns($companyId, $userId, $app);
        $forms = self::forms($columns);
        $defs = $versions ? $this->definitions($companyId, $userId, $app, array_map(static fn ($f) => (int) $f['id'], $forms)) : [];
        $short = static fn (array $c): array => ['column_id' => (int) $c['id'], 'name' => (string) ($c['name'] ?? ''), 'parent_id' => ($c['parent_id'] ?? null) !== null ? (int) $c['parent_id'] : null];

        return [
            'system' => ['id' => $app, 'name' => (string) ($system['name'] ?? '')],
            'groups' => array_values(array_map($short, array_filter($columns, static fn ($c) => ($c['node_type'] ?? '') === 'group'))),
            'forms' => array_map(static fn ($c) => $short($c) + ['node_type' => (string) $c['node_type']] + ($versions ? ['definition_id' => $defs[(int) $c['id']]['id'], 'fields' => $defs[(int) $c['id']]['fields']] : []), $forms),
        ];
    }

    /**
     * @param  array<int, array{0: string, 1: array<string, mixed>}>  $calls
     * @return array<int, array<string, mixed>> 404 记成空数组
     */
    private function many(int $companyId, int $userId, int $app, string $service, array $calls): array
    {
        $out = [];
        foreach (array_chunk($calls, self::POOL, true) as $chunk) {
            try {
                $responses = Http::pool(fn (Pool $pool) => array_map(
                    fn ($id) => $pool->as((string) $id)->timeout(10)->acceptJson()->withHeaders($this->headers($companyId, $userId, $app))->get($this->base($service).$chunk[$id][0], $chunk[$id][1]),
                    array_keys($chunk),
                ));
            } catch (Throwable $e) {
                throw $this->failed($service, $e->getMessage());
            }
            foreach (array_keys($chunk) as $id) {
                $r = $responses[(string) $id] ?? null;
                if (! $r instanceof Response) {
                    throw $this->failed($service, $r instanceof Throwable ? $r->getMessage() : 'no response');
                }
                if ($r->status() === 403) {
                    // 自己建的、但没放进可搭建范围的系统：平台不让看发布情况，没法确认有没有人在用
                    throw CubeError::forbidden('这个系统不在您的可搭建范围里，请让企业超级管理员加上以后再试。');
                }
                $out[$id] = $r->status() === 404 ? [] : $this->body($r);
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $query */
    private function get(int $companyId, int $userId, int $app, string $service, string $path, array $query = []): Response
    {
        try {
            return Http::timeout(10)->acceptJson()->withHeaders($this->headers($companyId, $userId, $app))->get($this->base($service).$path, $query);
        } catch (Throwable $e) {
            throw $this->failed($service, $e->getMessage());
        }
    }

    /** @return array<mixed> */
    private function body(Response $r): array
    {
        $b = $r->json();
        if (! $r->successful() || ! is_array($b)) {
            throw $this->failed('http', 'status '.$r->status());
        }

        return $b;
    }

    private function base(string $service): string
    {
        return rtrim((string) config('atomic.'.$service.'_url'), '/');
    }

    private function failed(string $service, string $why): CubeError
    {
        Log::warning('ai.cube.read_failed', ['service' => $service, 'error' => mb_substr($why, 0, 200)]);

        return CubeError::checkFailed();
    }

    /** @return array<string, string> */
    private function headers(int $companyId, int $userId, int $app): array
    {
        return ['X-Company-Id' => (string) $companyId, 'X-User-Id' => (string) $userId] + ($app > 0 ? ['X-System-Id' => (string) $app] : []) + ServiceAuth::token();
    }
}
