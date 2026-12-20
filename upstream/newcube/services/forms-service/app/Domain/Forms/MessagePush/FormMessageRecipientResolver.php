<?php

namespace App\Domain\Forms\MessagePush;

/**
 * C 类（新数据提交）接收人：全员 / 组织 / 指定人 / 表单成员字段。
 * 一次提交算出全部接收人，由推送服务一次性交给引擎。
 */
class FormMessageRecipientResolver
{
    private int $lastResolvedTotal = 0;
    private const IGNORE_SENDMAN_KEYS = [
        'all_staff',
        'super_admin_and_admin',
        'super_admin_only',
        'specified_users',
        'org_tree',
        'form_designer',
        'all',
        'organization',
        'specifial',
        'form',
    ];

    public function __construct(
        private readonly FormMessageFieldHelper $fields,
        private readonly CompanyMemberClient $members,
    ) {}

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $rootValues
     * @param  array<string, mixed>  $meta
     * @return list<string>
     */
    public function resolve(array $task, array $rootValues, int $companyId, string $authorization, array $meta = []): array
    {
        $type = trim((string) ($task['sendmantype'] ?? ''));
        // 配置侧：指定人落库后已是 platform user_id；全员/部门接口也是 user_id
        $configIds = [];
        // 表单成员字段：运行时值多为选人组件 iam id，必须按 iam→user_id（不能 preferPlatform）
        $formIds = [];

        if ($type === 'all') {
            return $this->limit($this->members->listAllUserIds($companyId, $authorization));
        }

        if ($type === 'organization' || $type === 'form') {
            $deptRaw = (string) ($task['sendmandeptid'] ?? '');
            $parsed = $this->parseStructuredSendmanids((string) ($task['sendmanids'] ?? ''));
            $deptIds = $this->fields->uniqueIds(array_merge(
                $this->fields->splitIds($deptRaw),
                $parsed['deptIds']
            ));
            foreach ($deptIds as $deptId) {
                $configIds = array_merge(
                    $configIds,
                    $this->members->listUserIdsByDept($companyId, $deptId, $authorization)
                );
            }
        }

        if ($type === 'specifial' || $type === 'form') {
            $parsed = $this->parseStructuredSendmanids((string) ($task['sendmanids'] ?? ''));
            $configIds = array_merge($configIds, $parsed['memberIds']);
            foreach ($parsed['deptIds'] as $deptId) {
                $configIds = array_merge(
                    $configIds,
                    $this->members->listUserIdsByDept($companyId, $deptId, $authorization)
                );
            }
        }

        $fieldKeys = $this->formMemberFieldKeys($task, $meta);
        if ($type === 'form' || $fieldKeys !== []) {
            $formIds = $this->extractFormMemberIds($rootValues, $fieldKeys);
        }

        $configIds = $this->sanitizeAdminIds($this->fields->uniqueIds($configIds));
        $formIds = $this->sanitizeAdminIds($this->fields->uniqueIds($formIds));

        // 两路分别 remap：配置已是 user_id 用 preferPlatform；表单字段是 iam 必须 iam 优先
        $mappedConfig = $this->members->remapIdsToPlatformUserIds(
            $configIds,
            $companyId,
            $authorization,
            true
        );
        $mappedForm = $this->members->remapIdsToPlatformUserIds(
            $formIds,
            $companyId,
            $authorization,
            false
        );

        return $this->limit($this->fields->uniqueIds(array_merge($mappedConfig, $mappedForm)));
    }

    /**
     * @return array{memberIds: list<string>, deptIds: list<string>, fieldKeys: list<string>}
     */
    public function parseStructuredSendmanids(string $raw): array
    {
        $raw = trim($raw);
        $empty = ['memberIds' => [], 'deptIds' => [], 'fieldKeys' => []];
        if ($raw === '') {
            return $empty;
        }
        $structured = str_contains($raw, 'm:') || str_contains($raw, 'd:') || str_contains($raw, 'f:');
        if (! $structured) {
            return [
                'memberIds' => $this->sanitizeAdminIds($this->fields->splitIds($raw)),
                'deptIds' => [],
                'fieldKeys' => [],
            ];
        }
        $memberIds = [];
        $deptIds = [];
        $fieldKeys = [];
        foreach (explode(';', $raw) as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }
            $prefix = strtolower(substr($chunk, 0, 2));
            $rest = substr($chunk, 2);
            if ($prefix === 'm:') {
                $memberIds = array_merge($memberIds, $this->fields->splitIds($rest));
            } elseif ($prefix === 'd:') {
                $deptIds = array_merge($deptIds, $this->fields->splitIds($rest));
            } elseif ($prefix === 'f:') {
                $fieldKeys = array_merge($fieldKeys, $this->fields->splitIds($rest));
            } else {
                $memberIds = array_merge($memberIds, $this->fields->splitIds($chunk));
            }
        }

        return [
            'memberIds' => $this->sanitizeAdminIds($this->fields->uniqueIds($memberIds)),
            'deptIds' => $this->fields->uniqueIds($deptIds),
            'fieldKeys' => $this->fields->uniqueIds($fieldKeys),
        ];
    }

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $meta
     * @return list<string>
     */
    public function formMemberFieldKeys(array $task, array $meta = []): array
    {
        $keys = [];
        $sendman = trim((string) ($task['sendman'] ?? ''));
        if ($sendman !== '' && ! in_array($sendman, self::IGNORE_SENDMAN_KEYS, true)) {
            foreach ($this->fields->splitIds($sendman) as $key) {
                if (! in_array($key, self::IGNORE_SENDMAN_KEYS, true)) {
                    $keys[] = $key;
                }
            }
        }
        $parsed = $this->parseStructuredSendmanids((string) ($task['sendmanids'] ?? ''));
        $keys = array_merge($keys, $parsed['fieldKeys']);
        $scope = is_array($meta['receiveScope'] ?? null) ? $meta['receiveScope'] : [];
        $formFields = is_array($scope['formMemberFields'] ?? null) ? $scope['formMemberFields'] : [];
        foreach ($formFields as $item) {
            if (! is_array($item)) {
                continue;
            }
            $key = trim((string) ($item['fieldKey'] ?? ($item['field_key'] ?? '')));
            if ($key !== '') {
                $keys[] = $key;
            }
        }

        return $this->fields->uniqueIds($keys);
    }

    /**
     * @param  array<string, mixed>  $rootValues
     * @param  list<string>  $fieldKeys
     * @return list<string>
     */
    public function extractFormMemberIds(array $rootValues, array $fieldKeys): array
    {
        $ids = [];
        foreach ($fieldKeys as $key) {
            $ids = array_merge($ids, $this->fields->idsFromMixed($rootValues[$key] ?? null));
            $raw = $this->fields->fieldRaw($rootValues, $key);
            $ids = array_merge($ids, $this->fields->idsFromMixed($raw));
        }

        return $this->sanitizeAdminIds($this->fields->uniqueIds($ids));
    }

    /**
     * B 路径：Acceptfieldeditor 到点按 fields 展开 f: 成员字段。
     * 表单运行时多为选人 iam id，须写成 platform user_id，否则与 C 一样会发错人。
     *
     * @param  array<string, mixed>  $fields
     * @param  list<string>  $fieldKeys
     * @return array<string, mixed>
     */
    public function rewriteMemberFieldsToPlatformUserIds(
        array $fields,
        array $fieldKeys,
        int $companyId,
        string $authorization
    ): array {
        if ($fieldKeys === [] || $companyId <= 0) {
            return $fields;
        }
        $ids = $this->extractFormMemberIds($fields, $fieldKeys);
        if ($ids === []) {
            return $fields;
        }
        $map = $this->members->remapIdsToPlatformUserIdsMap(
            $ids,
            $companyId,
            $authorization,
            false
        );
        if ($map === []) {
            return $fields;
        }
        foreach ($fieldKeys as $key) {
            if (! array_key_exists($key, $fields)) {
                continue;
            }
            $fields[$key] = $this->rewriteMemberValueIds($fields[$key], $map);
        }

        return $fields;
    }

    /**
     * @param  array<string, string>  $map
     */
    private function rewriteMemberValueIds(mixed $value, array $map): mixed
    {
        if (is_array($value)) {
            if (array_is_list($value)) {
                return array_map(fn ($item) => $this->rewriteMemberValueIds($item, $map), $value);
            }
            $hasMemberKey = false;
            foreach (['user_id', 'userid', 'iam_user_id', 'adminid', 'admin_id', 'id', 'name', 'account', 'username'] as $key) {
                if (array_key_exists($key, $value)) {
                    $hasMemberKey = true;
                    break;
                }
            }
            if ($hasMemberKey) {
                $out = $value;
                // 先按 iam(id) 换算；勿先拿 user_id 去查 iam 表（撞号会换成别人）
                $sourceId = '';
                foreach (['id', 'iam_user_id', 'adminid', 'admin_id', 'user_id', 'userid'] as $idKey) {
                    if (! isset($out[$idKey])) {
                        continue;
                    }
                    $raw = trim((string) $out[$idKey]);
                    // 与算人一致：非数字 id（账号 sy）不参与换算
                    if ($raw === '' || preg_match('/^\d+$/', $raw) !== 1) {
                        continue;
                    }
                    if (isset($map[$raw])) {
                        $sourceId = $raw;
                        break;
                    }
                }
                if ($sourceId !== '') {
                    $mapped = $map[$sourceId];
                    $out['id'] = $mapped;
                    $out['user_id'] = $mapped;
                }

                return $out;
            }

            return $value;
        }
        if (is_scalar($value)) {
            $raw = trim((string) $value);
            if ($raw !== '' && isset($map[$raw])) {
                return $map[$raw];
            }
        }

        return $value;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function sanitizeAdminIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $id = trim((string) $id);
            if ($id !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $id)) {
                $out[] = $id;
            }
        }

        return $this->fields->uniqueIds($out);
    }

    public function lastResolvedTotal(): int
    {
        return $this->lastResolvedTotal;
    }

    /**
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function limit(array $ids): array
    {
        $this->lastResolvedTotal = count($ids);
        $limit = 500;
        try {
            $limit = max(1, (int) config('services.crontab.recipient_limit', 500));
        } catch (\Throwable) {
            // 单测无 Laravel 容器时用默认上限
        }

        return array_slice($ids, 0, $limit);
    }
}
