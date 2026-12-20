<?php

namespace App\Domain\Forms\MessagePush;

use App\Services\Tenant\AppObjectNames;
use App\Services\Tenant\TenantConnectionManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 表单实例保存成功后：先返回调用方，再判断并异步调消息推送引擎。
 * 失败只记日志，不影响已保存的单据。
 */
class FormMessagePushService
{
    public function __construct(
        private readonly FormMessageFieldHelper $fields,
        private readonly FormMessageRecipientResolver $recipients,
        private readonly CrontabMessageClient $crontab,
        private readonly CompanyMemberClient $members,
        private readonly TenantConnectionManager $connections,
        private readonly AppObjectNames $appObjectNames,
    ) {}

    /**
     * @param  array{
     *   company_id: int,
     *   system_id: int,
     *   column_id: int,
     *   instance_id: string,
     *   root_values: array<string, mixed>,
     *   old_root_values?: array<string, mixed>|null,
     *   field_schema?: array<int, array<string, mixed>>,
     *   created_by?: int|string|null,
     *   created_at?: string|null,
     *   updated_at?: string|null,
     *   submitted: bool,
     *   first_submit: bool,
     *   form_key?: string,
     *   authorization?: string
     * }  $payload
     */
    public function deferAfterInstanceSaved(array $payload): void
    {
        if (! ($payload['submitted'] ?? false)) {
            return;
        }
        if (rtrim((string) config('services.crontab.url', ''), '/') === '') {
            return;
        }
        $payload['authorization'] = $this->normalizeAuthorization((string) ($payload['authorization'] ?? ''));
        if ($payload['authorization'] === '') {
            FormMessagePushLog::warning('form_message_push.skip_missing_authorization', [
                'company_id' => (int) ($payload['company_id'] ?? 0),
                'instance_id' => (string) ($payload['instance_id'] ?? ''),
            ]);

            return;
        }

        dispatch(function () use ($payload) {
            try {
                app(self::class)->handleSaved($payload);
            } catch (\Throwable $e) {
                FormMessagePushLog::warning('form_message_push.handle_exception', [
                    'company_id' => (int) ($payload['company_id'] ?? 0),
                    'instance_id' => (string) ($payload['instance_id'] ?? ''),
                    'error' => $e->getMessage(),
                ]);
            }
        })->afterResponse();
    }

    public function captureAuthorization(): string
    {
        $req = request();
        if ($req !== null) {
            $header = trim((string) $req->header('Authorization', ''));
            if ($header !== '') {
                return $this->normalizeAuthorization($header);
            }
            $token = trim((string) $req->bearerToken());
            if ($token !== '') {
                return $this->normalizeAuthorization($token);
            }
        }

        return $this->normalizeAuthorization((string) config('services.crontab.authorization', ''));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function handleSaved(array $payload): void
    {
        $companyId = (int) ($payload['company_id'] ?? 0);
        $systemId = (int) ($payload['system_id'] ?? 0);
        $columnId = (int) ($payload['column_id'] ?? 0);
        $instanceId = trim((string) ($payload['instance_id'] ?? ''));
        $authorization = $this->normalizeAuthorization((string) ($payload['authorization'] ?? ''));
        $rootValues = is_array($payload['root_values'] ?? null) ? $payload['root_values'] : [];
        $oldRootValues = is_array($payload['old_root_values'] ?? null) ? $payload['old_root_values'] : null;
        $fieldSchema = is_array($payload['field_schema'] ?? null) ? $payload['field_schema'] : [];
        $rootValues = $this->fields->withFieldAliases($rootValues, $fieldSchema);
        $filterValues = $this->fields->withFixedFilterFieldValues($rootValues, [
            'created_by' => $payload['created_by'] ?? null,
            'created_at' => $payload['created_at'] ?? null,
            'updated_at' => $payload['updated_at'] ?? null,
        ]);
        if (is_array($oldRootValues)) {
            $oldRootValues = $this->fields->withFieldAliases($oldRootValues, $fieldSchema);
        }
        $firstSubmit = (bool) ($payload['first_submit'] ?? false);
        $formKey = trim((string) ($payload['form_key'] ?? ''));

        if ($companyId <= 0 || $instanceId === '' || $authorization === '') {
            return;
        }

        $tasks = $this->crontab->listCompanyMessages($companyId, $authorization);
        if ($tasks === []) {
            return;
        }

        // 筛选组件保存 IAM 成员 ID，实例 created_by 则是平台 user_id。只在含固定提交人条件时查一次映射。
        $submitterIds = [];
        foreach ($tasks as $task) {
            if (! $this->fields->isEnabled($task)) {
                continue;
            }
            $taskMeta = $this->fields->parseSendtypeMeta((string) ($task['sendtype'] ?? ''));
            if (! $this->fields->matchesScope($task, $systemId, $columnId, $taskMeta)) {
                continue;
            }
            if (! $this->fields->isFormDateTask($task) && ! $this->fields->isOnSubmitTask($task)) {
                continue;
            }
            foreach ($this->fields->resolveConditions($task, $taskMeta) as $condition) {
                if (! is_array($condition) || ! $this->isFixedSubmitterCondition($condition)) {
                    continue;
                }
                $submitterIds = array_merge($submitterIds, $this->fixedSubmitterIds($condition));
            }
        }
        $submitterIds = $this->fields->uniqueIds($submitterIds);
        $submitterIdMap = $submitterIds === [] ? [] : $this->members->remapIdsToPlatformUserIdsMap(
            $submitterIds, $companyId, $authorization, false, false
        );

        foreach ($tasks as $task) {
            try {
                $this->dispatchOne(
                    $task,
                    $companyId,
                    $systemId,
                    $columnId,
                    $instanceId,
                    $rootValues,
                    $filterValues,
                    $oldRootValues,
                    $firstSubmit,
                    $formKey,
                    $authorization,
                    $fieldSchema,
                    $submitterIdMap
                );
            } catch (\Throwable $e) {
                FormMessagePushLog::warning('form_message_push.task_exception', [
                    'company_id' => $companyId,
                    'task_id' => $task['id'] ?? null,
                    'instance_id' => $instanceId,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /** @param array<string, mixed> $condition */
    private function isFixedSubmitterCondition(array $condition): bool
    {
        $key = (string) ($condition['fieldKey'] ?? $condition['field_key'] ?? $condition['fieldCode'] ?? $condition['field'] ?? '');

        return in_array($key, ['__fixed:created_by', 'created_by'], true);
    }

    /**
     * @param  array<string, mixed>  $condition
     * @return list<string>
     */
    private function fixedSubmitterIds(array $condition): array
    {
        if (in_array((string) ($condition['operator'] ?? 'eq'), ['empty', 'not_empty'], true)) {
            return [];
        }

        return $this->fields->uniqueIds(array_merge(
            $this->fields->idsFromMixed($condition['memberIds'] ?? ($condition['memberRefs'] ?? [])),
            $this->fields->idsFromMixed($condition['value'] ?? '')
        ));
    }

    /**
     * 只转换固定提交人筛选；表单内成员字段仍按原有口径匹配。未解析成员不允许碰巧撞上平台 ID。
     *
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $meta
     * @param  array<string, string>  $submitterIdMap
     * @return array<string, mixed>|null
     */
    private function withMappedFixedSubmitterConditions(array $task, array $meta, array $submitterIdMap): ?array
    {
        $conditions = $this->fields->resolveConditions($task, $meta);
        $changed = false;
        foreach ($conditions as &$condition) {
            if (! is_array($condition) || ! $this->isFixedSubmitterCondition($condition)) {
                continue;
            }
            if (in_array((string) ($condition['operator'] ?? 'eq'), ['empty', 'not_empty'], true)) {
                continue;
            }
            $ids = $this->fixedSubmitterIds($condition);
            if ($ids === []) {
                return null;
            }
            $mapped = [];
            foreach ($ids as $id) {
                if (! isset($submitterIdMap[$id])) {
                    return null;
                }
                $mapped[] = $submitterIdMap[$id];
            }
            $condition['memberIds'] = $this->fields->uniqueIds($mapped);
            $condition['value'] = '';
            $changed = true;
        }
        unset($condition);
        if ($changed) {
            $task['condition'] = ['conditions' => $conditions];
        }

        return $task;
    }

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $rootValues
     * @param  array<string, mixed>  $filterValues
     * @param  array<string, mixed>|null  $oldRootValues
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @param  array<string, string>  $submitterIdMap
     */
    private function dispatchOne(
        array $task,
        int $companyId,
        int $systemId,
        int $columnId,
        string $instanceId,
        array $rootValues,
        array $filterValues,
        ?array $oldRootValues,
        bool $firstSubmit,
        string $formKey,
        string $authorization,
        array $fieldSchema = [],
        array $submitterIdMap = []
    ): void {
        if (! $this->fields->isEnabled($task)) {
            return;
        }
        $meta = $this->fields->parseSendtypeMeta((string) ($task['sendtype'] ?? ''));
        if (! $this->fields->matchesScope($task, $systemId, $columnId, $meta)) {
            return;
        }
        if (! $this->fields->isFormDateTask($task) && ! $this->fields->isOnSubmitTask($task)) {
            return;
        }
        if (! $this->fields->hasExplicitColumnScope($task, $columnId, $meta)) {
            FormMessagePushLog::warning('form_message_push.missing_column_scope', [
                'company_id' => $companyId,
                'task_id' => $task['id'] ?? null,
                'system_id' => $systemId,
                'column_id' => $columnId,
            ]);
            return;
        }
        $missingFields = $this->fields->missingPushFieldReferences(
            $task, $meta, $fieldSchema, $this->recipients->formMemberFieldKeys($task, $meta)
        );
        if ($missingFields !== []) {
            FormMessagePushLog::warning('form_message_push.field_reference_missing', [
                'company_id' => $companyId,
                'task_id' => $task['id'] ?? null,
                'system_id' => $systemId,
                'column_id' => $columnId,
                'field_keys' => $missingFields,
            ]);
            return;
        }
        $filterTask = $this->withMappedFixedSubmitterConditions($task, $meta, $submitterIdMap);
        if ($filterTask === null) {
            FormMessagePushLog::warning('form_message_push.submitter_id_unmapped', [
                'company_id' => $companyId,
                'task_id' => $task['id'] ?? null,
                'instance_id' => $instanceId,
            ]);

            return;
        }
        if (! $this->fields->conditionsMatched($filterTask, $filterValues, $meta)) {
            FormMessagePushLog::info('form_message_push.condition_not_matched', [
                'company_id' => $companyId,
                'task_id' => $task['id'] ?? null,
                'instance_id' => $instanceId,
                'types' => $task['types'] ?? null,
                'conditiontype' => $task['conditiontype'] ?? null,
            ]);

            return;
        }
        if (! $this->isActiveScenarioForm($companyId, $systemId, $columnId)) {
            FormMessagePushLog::warning('form_message_push.scenario_form_inactive', [
                'company_id' => $companyId,
                'task_id' => $task['id'] ?? null,
                'system_id' => $systemId,
                'column_id' => $columnId,
            ]);
            return;
        }

        // form_key 是业务稳定 key，不是「成绩表」这类展示名；系统/表单名按 sendtype → meta → 库表补齐
        $fromDb = $this->lookupScenarioNames($companyId, $systemId, $columnId);
        $names = $this->fields->resolveScenarioNames(
            (string) ($task['sendtype'] ?? ''),
            $meta,
            $fromDb
        );
        if ($names['system'] === '' || $names['form'] === '') {
            FormMessagePushLog::warning('form_message_push.scenario_names_incomplete', [
                'company_id' => $companyId,
                'task_id' => $task['id'] ?? null,
                'system_id' => $systemId,
                'column_id' => $columnId,
                'names' => $names,
                'from_db' => $fromDb,
                'form_key' => $formKey,
            ]);
        }
        // 仅消息推送正文：成员字段 id → 姓名；不算人、不影响表单存库
        // 名册拉取失败时降级为空 map，不能因成员服务异常阻断 C/B 推送
        try {
            $nameById = $this->members->listUserNameMap($companyId, $authorization);
        } catch (\Throwable $e) {
            FormMessagePushLog::warning('form_message_push.name_map_failed', [
                'company_id' => $companyId,
                'task_id' => $task['id'] ?? null,
                'error' => $e->getMessage(),
            ]);
            $nameById = [];
        }
        $memberFieldKeys = $this->fields->memberFieldKeysForDisplay($fieldSchema);
        $displayFields = $this->fields->enrichMemberFieldsForDisplay($rootValues, $nameById, $memberFieldKeys);
        $content = $this->fields->replaceContent((string) ($task['content'] ?? ''), $displayFields, $names, $fieldSchema);
        // 未替换干净的占位直接去掉，避免收件箱出现 {{系统名称}} / 【 】「 」
        if (preg_match('/\{\{[^}]+\}\}/u', $content) > 0) {
            FormMessagePushLog::warning('form_message_push.content_placeholders_remain', [
                'company_id' => $companyId,
                'task_id' => $task['id'] ?? null,
                'instance_id' => $instanceId,
                'content_preview' => mb_substr($content, 0, 180),
                'names' => $names,
            ]);
            $content = preg_replace('/\{\{\s*[^}]+\s*\}\}/u', '', $content) ?? $content;
            $content = preg_replace('/[【\[]\s*[】\]]/u', '', $content) ?? $content;
            $content = preg_replace('/「\s*」/u', '', $content) ?? $content;
            $content = preg_replace('/\s{2,}/u', ' ', trim($content)) ?? trim($content);
        }
        $taskId = (int) ($task['id'] ?? 0);
        if ($taskId <= 0) {
            return;
        }

        if ($this->fields->isOnSubmitTask($task) && $firstSubmit) {
            $this->sendOnSubmit(
                $task,
                $meta,
                $rootValues,
                $companyId,
                $taskId,
                $content,
                $authorization,
                $instanceId
            );

            return;
        }

        if (! $this->fields->isFormDateTask($task)) {
            return;
        }
        $dateChanged = is_array($oldRootValues)
            ? $this->fields->dateChanged($task, $oldRootValues, $rootValues, $meta, $fieldSchema)
            : true;
        if (! $firstSubmit && ! $dateChanged) {
            FormMessagePushLog::info('form_message_push.form_date_skip_unchanged', [
                'company_id' => $companyId,
                'task_id' => $taskId,
                'instance_id' => $instanceId,
            ]);

            return;
        }

        $this->scheduleFormDate(
            $task,
            $rootValues,
            $companyId,
            $taskId,
            $instanceId,
            $content,
            $authorization,
            $fieldSchema,
            $names
        );
    }

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $meta
     * @param  array<string, mixed>  $rootValues
     */
    private function sendOnSubmit(
        array $task,
        array $meta,
        array $rootValues,
        int $companyId,
        int $taskId,
        string $content,
        string $authorization,
        string $instanceId = ''
    ): void {
        $adminIds = $this->recipients->resolve($task, $rootValues, $companyId, $authorization, $meta);
        $recipientTotal = $this->recipients->lastResolvedTotal();
        if ($adminIds === []) {
            FormMessagePushLog::info('form_message_push.on_submit_recipients_empty', [
                'company_id' => $companyId,
                'task_id' => $taskId,
                'instance_id' => $instanceId,
                'recipient_total' => $recipientTotal,
            ]);

            return;
        }
        if ($recipientTotal > count($adminIds)) {
            FormMessagePushLog::warning('form_message_push.recipients_truncated', [
                'company_id' => $companyId,
                'task_id' => $taskId,
                'instance_id' => $instanceId,
                'delivered' => count($adminIds),
                'total' => $recipientTotal,
            ]);
        }
        $claimed = [];
        foreach ($adminIds as $adminId) {
            // 同任务+同单据+同接收人短时只推一次，避免双重 afterResponse / 重复算人导致双站内信
            if (! $this->claimOnSubmitPushSlot($companyId, $taskId, $instanceId, $adminId)) {
                FormMessagePushLog::info('form_message_push.on_submit_deduped', [
                    'company_id' => $companyId,
                    'task_id' => $taskId,
                    'instance_id' => $instanceId,
                    'admin_id' => $adminId,
                ]);
                continue;
            }
            $claimed[] = $adminId;
        }
        if ($claimed === []) {
            return;
        }
        $eventId = $this->submitEventId($taskId, $instanceId, $content);
        $result = $this->crontab->pushSubmission($companyId, $taskId, $claimed, $content, $authorization, [
            'event_id' => $eventId,
            'instance_id' => $instanceId,
            'trigger' => 'data_submit',
            'recipient_total' => $recipientTotal,
        ]);
        foreach ($this->retryableAdminIds($claimed, $result) as $adminId) {
            $this->releaseOnSubmitPushSlot($companyId, $taskId, $instanceId, $adminId);
            FormMessagePushLog::warning('form_message_push.on_submit_retry_released', [
                'company_id' => $companyId,
                'task_id' => $taskId,
                'instance_id' => $instanceId,
                'event_id' => $eventId,
                'admin_id' => $adminId,
                'batch_id' => (string) ($result['batch_id'] ?? ''),
                'error' => (string) ($result['error'] ?? ''),
            ]);
        }
    }

    /** @var array<string, true> */
    private static array $onSubmitSlots = [];

    /**
     * 进程内 + 短时缓存占坑：同一提交事件只允许推一次。
     * 推送失败时释放，重试仍使用原来的 event_id，不会新开批次。
     */
    private function claimOnSubmitPushSlot(
        int $companyId,
        int $taskId,
        string $instanceId,
        string $adminId
    ): bool {
        $key = $this->onSubmitSlotKey($companyId, $taskId, $instanceId, $adminId);
        if (isset(self::$onSubmitSlots[$key])) {
            return false;
        }
        self::$onSubmitSlots[$key] = true;

        try {
            if (function_exists('cache') || class_exists(\Illuminate\Support\Facades\Cache::class)) {
                // add：已存在则返回 false，跨 worker 也挡住短时重复
                return (bool) \Illuminate\Support\Facades\Cache::add($key, 1, 120);
            }
        } catch (\Throwable) {
            // 缓存不可用时退化为本次进程内去重
        }

        return true;
    }

    private function releaseOnSubmitPushSlot(
        int $companyId,
        int $taskId,
        string $instanceId,
        string $adminId
    ): void {
        $key = $this->onSubmitSlotKey($companyId, $taskId, $instanceId, $adminId);
        unset(self::$onSubmitSlots[$key]);
        try {
            if (class_exists(\Illuminate\Support\Facades\Cache::class)) {
                \Illuminate\Support\Facades\Cache::forget($key);
            }
        } catch (\Throwable) {
        }
    }

    private function onSubmitSlotKey(int $companyId, int $taskId, string $instanceId, string $adminId): string
    {
        return sprintf(
            'form_msg_push:%d:%d:%s:%s',
            $companyId,
            $taskId,
            $instanceId !== '' ? $instanceId : '-',
            $adminId
        );
    }

    private function submitEventId(int $taskId, string $instanceId, string $content): string
    {
        $raw = $instanceId !== ''
            ? 'submit-'.$instanceId
            : 'submit-'.$taskId.'-'.substr(sha1($content), 0, 16);
        $safe = preg_replace('/[^A-Za-z0-9_.:-]/', '', $raw) ?? '';
        if ($safe === '') {
            $safe = 'submit-'.substr(sha1($taskId.'|'.$content), 0, 16);
        }

        return substr($safe, 0, 80);
    }

    /**
     * @param  list<string>  $claimed
     * @param  array<string, mixed>  $result
     * @return list<string>
     */
    private function retryableAdminIds(array $claimed, array $result): array
    {
        $rows = is_array($result['recipients'] ?? null) ? $result['recipients'] : [];
        $byId = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $adminId = trim((string) ($row['adminid'] ?? ''));
            if ($adminId !== '') {
                $byId[$adminId] = $row;
            }
        }
        if ($byId === []) {
            return ! empty($result['ok']) ? [] : $claimed;
        }
        $retry = [];
        foreach ($claimed as $adminId) {
            if (! isset($byId[$adminId]) || $this->recipientNeedsRetry($byId[$adminId])) {
                $retry[] = $adminId;
            }
        }

        return $retry;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function recipientNeedsRetry(array $row): bool
    {
        $inbox = is_array($row['inbox'] ?? null) ? $row['inbox'] : [];
        $weixin = is_array($row['weixin'] ?? null) ? $row['weixin'] : [];

        return (string) ($inbox['status'] ?? '') === 'failed'
            || (string) ($weixin['status'] ?? '') === 'failed';
    }

    /**
     * @param  array<string, mixed>  $task
     * @param  array<string, mixed>  $rootValues
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @param  array{system?: string, form?: string}  $names
     */
    private function scheduleFormDate(
        array $task,
        array $rootValues,
        int $companyId,
        int $taskId,
        string $instanceId,
        string $content,
        string $authorization,
        array $fieldSchema = [],
        array $names = []
    ): void {
        $meta = $this->fields->parseSendtypeMeta((string) ($task['sendtype'] ?? ''));
        // 这里传表单日期字段原值。当前/之前/之后由引擎按任务 compare 再算 fire_at；
        // 若这里先加减，引擎会再套一次，到点时间会偏。
        $datevalue = $this->fields->dateValue($task, $rootValues, $meta, $fieldSchema);
        if ($datevalue === '') {
            FormMessagePushLog::warning('form_message_push.datevalue_empty', [
                'company_id' => $companyId,
                'task_id' => $taskId,
                'instance_id' => $instanceId,
                'datefield' => $this->fields->resolveDateFieldKey($task, $meta),
                'field_keys' => array_keys($rootValues),
            ]);
        }
        // content 已在 dispatchOne 预替换；fields 再写入系统/表单名，防引擎到点按 fields 二次套模板时缺值
        $fieldsForEngine = $rootValues;
        $systemName = trim((string) ($names['system'] ?? ''));
        $formName = trim((string) ($names['form'] ?? ''));
        if ($systemName !== '') {
            $fieldsForEngine['系统名称'] = $systemName;
        }
        if ($formName !== '') {
            $fieldsForEngine['表单名称'] = $formName;
        }
        // B 与 C 同源：表单成员字段是 iam，Acceptfieldeditor 到点扩人前须写成 platform user_id
        $memberFieldKeys = $this->recipients->formMemberFieldKeys($task, $meta);
        if ($memberFieldKeys !== []) {
            $fieldsForEngine = $this->recipients->rewriteMemberFieldsToPlatformUserIds(
                $fieldsForEngine,
                $memberFieldKeys,
                $companyId,
                $authorization
            );
        }
        $result = $this->crontab->acceptFieldEditor($companyId, $taskId, [
            'instanceid' => $instanceId,
            'fields' => $fieldsForEngine,
            'content' => $content,
            'datevalue' => $datevalue,
        ], $authorization);
        $created = (int) ($result['created'] ?? -1);
        if ($created === 0) {
            FormMessagePushLog::info('form_message_push.acceptfieldeditor_created_zero', [
                'company_id' => $companyId,
                'task_id' => $taskId,
                'instance_id' => $instanceId,
                'datevalue' => $datevalue,
                'reasons' => $result['reasons'] ?? ($result['error'] ?? null),
            ]);
        }
    }

    /** 只对企业端表单推送做发送前检查；查询失败时不猜测表单仍有效。 */
    private function isActiveScenarioForm(int $companyId, int $systemId, int $columnId): bool
    {
        if ($companyId <= 0 || $systemId <= 0 || $columnId <= 0) return false;
        try {
            $this->connections->configureMysql($companyId);
            $conn = TenantConnectionManager::MYSQL_CONNECTION;
            $table = $this->appObjectNames->columns($systemId);
            if (! Schema::connection($conn)->hasTable($table)) return false;

            return DB::connection($conn)->table($table)
                ->where('id', $columnId)
                ->where('system_app_id', $systemId)
                ->whereIn('node_type', ['form', 'flow_form'])
                ->whereNull('deleted_at')
                ->exists();
        } catch (\Throwable $e) {
            FormMessagePushLog::warning('form_message_push.scenario_form_check_failed', [
                'company_id' => $companyId,
                'system_id' => $systemId,
                'column_id' => $columnId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * 按租户库补齐系统名 / 栏目（表单）名，避免 sendtype 前缀缺失时把 form_key/栏目 ID 写进正文。
     *
     * @return array{system: string, form: string}
     */
    private function lookupScenarioNames(int $companyId, int $systemId, int $columnId): array
    {
        $empty = ['system' => '', 'form' => ''];
        if ($companyId <= 0 || $systemId <= 0) {
            return $empty;
        }
        try {
            $this->connections->configureMysql($companyId);
            $conn = TenantConnectionManager::MYSQL_CONNECTION;
            $system = '';
            if (Schema::connection($conn)->hasTable('system_apps')) {
                $system = trim((string) (DB::connection($conn)
                    ->table('system_apps')
                    ->where('id', $systemId)
                    ->value('name') ?? ''));
            }
            $form = '';
            if ($columnId > 0) {
                $columnsTable = $this->appObjectNames->columns($systemId);
                if (Schema::connection($conn)->hasTable($columnsTable)) {
                    $form = trim((string) (DB::connection($conn)
                        ->table($columnsTable)
                        ->where('id', $columnId)
                        ->value('name') ?? ''));
                }
            }

            return ['system' => $system, 'form' => $form];
        } catch (\Throwable $e) {
            FormMessagePushLog::warning('form_message_push.scenario_lookup_failed', [
                'company_id' => $companyId,
                'system_id' => $systemId,
                'column_id' => $columnId,
                'error' => $e->getMessage(),
            ]);

            return $empty;
        }
    }

    private function normalizeAuthorization(string $authorization): string
    {
        $authorization = trim($authorization);
        if ($authorization === '') {
            return '';
        }
        if (str_starts_with($authorization, 'Bearer ')) {
            return $authorization;
        }

        return 'Bearer '.$authorization;
    }
}
