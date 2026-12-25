<?php

namespace App\Services\DataFactory\Cube;

use InvalidArgumentException;
use RuntimeException;

/**
 * CUBE column browse / preview / query facade. No Mongo access from datafactory.
 */
final class CubeDataSourceAdapter
{
    public function __construct(
        private readonly CubeGatewayClient $gateway,
        private readonly CubeFieldTypeMapper $mapper,
    ) {}

    /**
     * All company system_apps (no CUBE ACL).
     *
     * @return list<array{id: int, name: string, code: string, icon: string|null}>
     */
    public function getApps(int $companyId): array
    {
        $rows = $this->gateway->listApps($companyId);
        $out = [];
        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $out[] = [
                'id' => $id,
                'name' => (string) ($row['name'] ?? ''),
                'code' => (string) ($row['code'] ?? ''),
                'icon' => isset($row['icon']) && is_string($row['icon']) ? $row['icon'] : null,
            ];
        }

        return $out;
    }

    /**
     * Column tree: drop dashboard/aggregate; group is structure only; form/flow_form selectable.
     *
     * @return list<array<string, mixed>>
     */
    public function getMenus(int $companyId, int $systemId): array
    {
        if ($systemId <= 0) {
            throw new InvalidArgumentException('system_id is required');
        }

        $tree = $this->gateway->listColumnTree($companyId, $systemId);

        return $this->pruneMenus($tree);
    }

    /**
     * Latest fields for a CUBE column (main + subform children).
     *
     * @return array{
     *   system_id: int,
     *   column_id: int,
     *   definition_id: int|null,
     *   form_title: string|null,
     *   fields: list<array<string, mixed>>
     * }
     */
    public function getFields(int $companyId, int $systemId, int $columnId): array
    {
        $this->assertIds($systemId, $columnId);
        $raw = $this->gateway->getDesignerDefinition($companyId, $systemId, $columnId);
        $definition = $raw['definition'];
        $schema = $raw['schema'];
        $fieldSchema = isset($schema['fieldSchema']) && is_array($schema['fieldSchema'])
            ? $schema['fieldSchema']
            : [];
        $fields = $this->mapper->flattenFields($fieldSchema);

        $title = null;
        if (isset($schema['formSchema']) && is_array($schema['formSchema'])) {
            $title = isset($schema['formSchema']['title']) ? (string) $schema['formSchema']['title'] : null;
        }
        if ($title === null || $title === '') {
            $title = isset($definition['title']) ? (string) $definition['title'] : null;
        }

        $definitionId = isset($definition['id']) ? (int) $definition['id'] : 0;

        return [
            'system_id' => $systemId,
            'column_id' => $columnId,
            'definition_id' => $definitionId > 0 ? $definitionId : null,
            'form_title' => $title,
            'fields' => $fields,
        ];
    }

    /**
     * Designer preview: first N flattened rows.
     *
     * @param  list<string>|null  $fieldCodes
     * @return array{columns: list<string>, rows: list<array<string, mixed>>, row_count: int, definition_id: int|null}
     */
    public function preview(int $companyId, int $systemId, int $columnId, ?array $fieldCodes = null): array
    {
        $limit = max(1, (int) config('datafactory.cube_preview_limit', 20));

        return $this->loadRows($companyId, $systemId, $columnId, $fieldCodes, $limit);
    }

    /**
     * Materialize: paginate all instances up to configured max rows.
     *
     * @param  array{system_id: int, column_id: int, field_codes?: list<string>}  $config
     * @param  array{max_rows?: int, page_size?: int}  $context
     * @return array{columns: list<string>, rows: list<array<string, mixed>>, row_count: int, definition_id: int|null}
     */
    public function query(int $companyId, array $config, array $context = []): array
    {
        $systemId = (int) ($config['system_id'] ?? 0);
        $columnId = (int) ($config['column_id'] ?? 0);
        $fieldCodes = isset($config['field_codes']) && is_array($config['field_codes'])
            ? array_values(array_map('strval', $config['field_codes']))
            : null;
        $maxRows = isset($context['max_rows'])
            ? (int) $context['max_rows']
            : (int) config('datafactory.cube_query_max_rows', 50000);

        return $this->loadRows($companyId, $systemId, $columnId, $fieldCodes, max(1, $maxRows));
    }

    /**
     * @param  list<string>|null  $fieldCodes
     * @return array{columns: list<string>, rows: list<array<string, mixed>>, row_count: int, definition_id: int|null}
     */
    private function loadRows(
        int $companyId,
        int $systemId,
        int $columnId,
        ?array $fieldCodes,
        int $maxRows,
    ): array {
        if (($shut = $this->gateway->shutReason($companyId, $systemId)) !== null) { // jdy2-close: source
            throw new RuntimeException($shut);
        }
        $meta = $this->getFields($companyId, $systemId, $columnId);
        $available = $meta['fields'];
        if ($available === []) {
            return ['columns' => [], 'rows' => [], 'row_count' => 0, 'definition_id' => $meta['definition_id']];
        }

        $explicitCodes = $fieldCodes !== null && $fieldCodes !== [];
        $selected = $this->pickFields($available, $fieldCodes);
        if ($explicitCodes) {
            $this->assertSingleSubform($selected);
        } else {
            $selected = $this->limitToSingleSubform($selected);
        }
        $columns = array_map(static fn (array $f) => $f['field_code'], $selected);
        $definitionId = $meta['definition_id'];
        if ($definitionId === null || $definitionId <= 0) {
            throw new RuntimeException('CUBE definition not found');
        }

        $pageSize = min(100, max(1, (int) config('datafactory.cube_query_page_size', 100)));
        if ($maxRows < $pageSize) {
            $pageSize = $maxRows;
        }

        $rows = [];
        $page = 1;
        $lastPage = 1;
        $expandSubformId = $this->firstSelectedSubformId($selected);
        $needSub = $expandSubformId !== null;
        // jdy2-g6：数据工厂从表单取数只取已提交的，草稿默认跳过；要算草稿设 datafactory.cube_include_drafts = true
        $includeDrafts = (bool) config('datafactory.cube_include_drafts', false);
        while (count($rows) < $maxRows && $page <= $lastPage) {
            $chunk = $this->gateway->listInstances(
                $companyId,
                $definitionId,
                $systemId,
                $page,
                $pageSize,
                $needSub,
            );
            $pagination = $chunk['pagination'];
            $lastPage = max(1, (int) ($pagination['last_page'] ?? 1));
            foreach ($chunk['items'] as $item) {
                if (count($rows) >= $maxRows) {
                    break;
                }
                if (! $includeDrafts && (string) ($item['status'] ?? '') === 'draft') {
                    continue;
                }
                $root = is_array($item['root_values'] ?? null) ? $item['root_values'] : [];
                $mainLine = [];
                foreach ($selected as $f) {
                    if (($f['table_type'] ?? 'main') === 'sub') {
                        continue;
                    }
                    $code = $f['field_code'];
                    $raw = $root[$code] ?? $root[(string) ($f['original_name'] ?? '')] ?? null;
                    $mainLine[$code] = $this->mapper->flattenCell($raw);
                }
                if (! $needSub) {
                    foreach ($selected as $f) {
                        if (($f['table_type'] ?? 'main') === 'sub') {
                            $mainLine[$f['field_code']] = '';
                        }
                    }
                    $rows[] = $mainLine;
                    continue;
                }
                $lines = $this->subformLinesFromItem($item, $expandSubformId);
                if ($lines === []) {
                    continue;
                }
                foreach ($lines as $lineValues) {
                    if (count($rows) >= $maxRows) {
                        break;
                    }
                    if (! is_array($lineValues)) {
                        continue;
                    }
                    $row = $mainLine;
                    foreach ($selected as $f) {
                        if (($f['table_type'] ?? 'main') !== 'sub') {
                            continue;
                        }
                        if ((string) ($f['subform_id'] ?? '') !== $expandSubformId) {
                            $row[$f['field_code']] = '';
                            continue;
                        }
                        $row[$f['field_code']] = $this->mapper->flattenCell(
                            $this->readSubformCell($lineValues, $f)
                        );
                    }
                    $rows[] = $row;
                }
            }
            $page++;
            if ($chunk['items'] === []) {
                break;
            }
        }

        return [
            'columns' => $columns,
            'rows' => $rows,
            'row_count' => count($rows),
            'definition_id' => $definitionId,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $available
     * @param  list<string>|null  $fieldCodes
     * @return list<array<string, mixed>>
     */
    private function pickFields(array $available, ?array $fieldCodes): array
    {
        if ($fieldCodes === null || $fieldCodes === []) {
            return $this->limitToSingleSubform($available);
        }
        $want = [];
        foreach ($fieldCodes as $code) {
            $c = trim((string) $code);
            if ($c !== '') {
                $want[$c] = true;
            }
        }
        $picked = [];
        foreach ($available as $f) {
            if (isset($want[$f['field_code']])) {
                $picked[] = $f;
            }
        }

        return $picked !== [] ? $picked : $this->limitToSingleSubform($available);
    }

    /**
     * Keep main fields plus children of the first subform only.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    private function limitToSingleSubform(array $fields): array
    {
        $keepId = null;
        foreach ($fields as $f) {
            if (($f['table_type'] ?? 'main') !== 'sub') {
                continue;
            }
            $id = trim((string) ($f['subform_id'] ?? ''));
            if ($id !== '') {
                $keepId = $id;
                break;
            }
        }
        $out = [];
        foreach ($fields as $f) {
            if (($f['table_type'] ?? 'main') !== 'sub') {
                $out[] = $f;
                continue;
            }
            if ($keepId !== null && trim((string) ($f['subform_id'] ?? '')) === $keepId) {
                $out[] = $f;
            }
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     */
    private function assertSingleSubform(array $fields): void
    {
        $ids = [];
        foreach ($fields as $f) {
            if (($f['table_type'] ?? 'main') !== 'sub') {
                continue;
            }
            $id = trim((string) ($f['subform_id'] ?? ''));
            if ($id !== '') {
                $ids[$id] = true;
            }
        }
        if (count($ids) > 1) {
            throw new InvalidArgumentException("\u{540c}\u{4e00}\u{6570}\u{636e}\u{96c6}\u{53ea}\u{80fd}\u{9009}\u{62e9}\u{4e00}\u{5f20}\u{5b50}\u{8868}");
        }
    }

    /**
     * @param  list<array<string, mixed>>  $selected
     */
    private function firstSelectedSubformId(array $selected): ?string
    {
        foreach ($selected as $f) {
            if (($f['table_type'] ?? 'main') !== 'sub') {
                continue;
            }
            $id = trim((string) ($f['subform_id'] ?? ''));
            if ($id !== '') {
                return $id;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return list<array<string, mixed>>
     */
    private function subformLinesFromItem(array $item, string $subformId): array
    {
        $bag = $item['subform_values'] ?? null;
        if (! is_array($bag)) {
            return [];
        }
        $rows = $bag[$subformId] ?? null;
        if (! is_array($rows)) {
            return [];
        }
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $field
     */
    private function readSubformCell(array $line, array $field): mixed
    {
        foreach ([
            (string) ($field['original_name'] ?? ''),
            (string) ($field['cube_field_id'] ?? ''),
            (string) ($field['field_code'] ?? ''),
        ] as $key) {
            if ($key !== '' && array_key_exists($key, $line)) {
                return $line[$key];
            }
        }

        return null;
    }

    /**
     * @param  list<array<string, mixed>>  $nodes
     * @return list<array<string, mixed>>
     */
    private function pruneMenus(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }
            $type = strtolower(trim((string) ($node['node_type'] ?? '')));
            if ($type === 'dashboard' || $type === 'aggregate') {
                continue;
            }
            $childrenIn = isset($node['children']) && is_array($node['children']) ? $node['children'] : [];
            $children = $this->pruneMenus($childrenIn);
            $selectable = $type === 'form' || $type === 'flow_form';
            if ($type === 'group' && $children === [] && ! $selectable) {
                continue;
            }
            $node['children'] = $children;
            $node['selectable'] = $selectable;
            $out[] = $node;
        }

        return $out;
    }

    private function assertIds(int $systemId, int $columnId): void
    {
        if ($systemId <= 0 || $columnId <= 0) {
            throw new InvalidArgumentException('system_id and column_id are required');
        }
    }
}
