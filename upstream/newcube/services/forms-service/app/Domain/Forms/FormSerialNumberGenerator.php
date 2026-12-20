<?php

namespace App\Domain\Forms;

use App\Services\Tenant\AppObjectNames;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * 表单流水号（serial_number）服务端生成器。
 *
 * 生成规则：按字段 specialSettings.rules 顺序拼装：
 * - literal：固定字符
 * - date：按提交时间格式化（preset / customFormat，token: yyyy/yy/MM/dd/HH/mm/ss，其余字符原样输出）
 * - counter：按「重置周期」派生周期键，按 (system_id, column_id, field_code, rule_id, period_key)
 *   维度在租户库序列表中原子自增，周期键变化即天然从起始值重新计数（无需定时清零）。
 *
 * 计数器唯一性/连续性由租户库序列表的唯一索引 + 行锁保证；生成在服务端进行，客户端不可篡改。
 * 分隔符与设计器预览保持一致（使用 '-' 连接各段）。
 */
class FormSerialNumberGenerator
{
    /** 各规则段之间的连接符，与前端 getSerialPreview 保持一致。 */
    private const PART_SEPARATOR = '-';

    /** 日期令牌 → PHP 日期格式符；与前端 serial-display 的令牌集合保持一致。 */
    private const DATE_TOKEN_FORMATS = [
        'yyyy' => 'Y',
        'yy' => 'y',
        'MM' => 'm',
        'dd' => 'd',
        'HH' => 'H',
        'mm' => 'i',
        'ss' => 's',
    ];

    public function __construct(private readonly AppObjectNames $appObjectNames) {}

    /**
     * 为 root_values 中的流水号字段填充生成值。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema  扁平的 PersistedFieldSchema 列表
     * @param  array<string, mixed>  $rootValues
     * @param  bool  $onlyEmpty  仅对当前为空的流水号字段生成（草稿转提交场景用）
     * @return array<string, mixed>
     */
    public function fillRootValues(
        string $conn,
        int $systemId,
        int $columnId,
        array $fieldSchema,
        array $rootValues,
        ?\DateTimeInterface $now = null,
        bool $onlyEmpty = false
    ): array {
        $serialFields = $this->collectSerialFields($fieldSchema);
        if ($serialFields === []) {
            return $rootValues;
        }

        $now ??= now(\App\Jdy2\SerialCounter::timezone()); // jdy2-audit: Z-069 business timezone
        $seqTable = $this->appObjectNames->formSerialSequences($systemId);
        \App\Jdy2\SerialCounter::ensureTable($conn, $seqTable); // jdy2-audit: Z-185 sequence table race

        foreach ($serialFields as $field) {
            $code = trim((string) ($field['code'] ?? ($field['name'] ?? '')));
            if ($code === '') {
                continue;
            }
            if ($onlyEmpty && $this->hasValue($rootValues[$code] ?? null)) {
                continue;
            }

            $rules = $this->extractRules($field);
            if ($rules === []) {
                continue;
            }

            $rootValues[$code] = $this->buildSerial($conn, $seqTable, $systemId, $columnId, $code, $rules, $now);
        }

        return $rootValues;
    }

    /**
     * 收集扁平 schema 中的流水号字段，排除位于子表(subform)内的字段（子表逐行流水号暂不支持）。
     *
     * @param  array<int, array<string, mixed>>  $fieldSchema
     * @return array<int, array<string, mixed>>
     */
    private function collectSerialFields(array $fieldSchema): array
    {
        $byId = [];
        foreach ($fieldSchema as $field) {
            if (! is_array($field)) {
                continue;
            }
            $id = (string) ($field['id'] ?? '');
            if ($id !== '') {
                $byId[$id] = $field;
            }
        }

        $result = [];
        foreach ($fieldSchema as $field) {
            if (! is_array($field) || (string) ($field['type'] ?? '') !== 'serial_number') {
                continue;
            }
            if ($this->hasSubformAncestor($field, $byId)) {
                continue;
            }
            $result[] = $field;
        }

        return $result;
    }

    /**
     * 沿 parentId 向上判断字段是否位于子表内。
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, array<string, mixed>>  $byId
     */
    private function hasSubformAncestor(array $field, array $byId): bool
    {
        $guard = 0;
        $parentId = (string) ($field['parentId'] ?? '');
        while ($parentId !== '' && isset($byId[$parentId]) && $guard < 64) {
            $parent = $byId[$parentId];
            if ((string) ($parent['type'] ?? '') === 'subform') {
                return true;
            }
            $parentId = (string) ($parent['parentId'] ?? '');
            $guard++;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<int, array<string, mixed>>
     */
    private function extractRules(array $field): array
    {
        $special = $field['specialSettings'] ?? null;
        $rules = is_array($special) ? ($special['rules'] ?? null) : null;
        if (! is_array($rules)) {
            return [];
        }

        $normalized = [];
        foreach ($rules as $rule) {
            if (is_array($rule)) {
                $normalized[] = $rule;
            }
        }

        return $normalized;
    }

    /**
     * @param  array<int, array<string, mixed>>  $rules
     */
    private function buildSerial(
        string $conn,
        string $seqTable,
        int $systemId,
        int $columnId,
        string $fieldCode,
        array $rules,
        \DateTimeInterface $now
    ): string {
        $parts = [];
        foreach ($rules as $rule) {
            $type = (string) ($rule['type'] ?? '');
            if ($type === 'literal') {
                $parts[] = (string) ($rule['value'] ?? '');
            } elseif ($type === 'date') {
                $parts[] = $this->formatDatePart($rule, $now);
            } elseif ($type === 'counter') {
                $parts[] = $this->formatCounterPart($conn, $seqTable, $systemId, $columnId, $fieldCode, $rule, $now);
            }
        }

        return $this->joinSerialParts($parts);
    }

    /**
     * 用分隔符连接各段；空白段（如未填内容的固定字符）不参与拼接，
     * 否则会出现 "--" 或首尾多余的分隔符。
     *
     * @param  array<int, string>  $parts
     */
    public function joinSerialParts(array $parts): string
    {
        $kept = array_filter($parts, fn (string $part): bool => trim($part) !== '');

        return implode(self::PART_SEPARATOR, $kept);
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function formatDatePart(array $rule, \DateTimeInterface $now): string
    {
        $formatMode = (string) ($rule['formatMode'] ?? 'custom');
        $pattern = $formatMode === 'preset'
            ? (string) ($rule['preset'] ?? 'yyyy')
            : (string) ($rule['customFormat'] ?? 'yyyyMMdd');

        return $this->formatDatePattern($pattern, $now);
    }

    /**
     * 按 yyyy/yy/MM/dd/HH/mm/ss 令牌格式化日期；令牌以外的字符原样输出，
     * 不交给 PHP date() 解释（否则 a、c、D 等字母会被当成格式符）。
     * 不含任何令牌时回退为 yyyyMMdd，与设计器预览一致。
     */
    public function formatDatePattern(string $pattern, \DateTimeInterface $now): string
    {
        $tokenRegex = '/yyyy|yy|MM|dd|HH|mm|ss/u';
        if (preg_match($tokenRegex, $pattern) !== 1) {
            $pattern = 'yyyyMMdd';
        }

        return (string) preg_replace_callback(
            $tokenRegex,
            fn (array $m): string => $now->format(self::DATE_TOKEN_FORMATS[$m[0]]),
            $pattern
        );
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function formatCounterPart(
        string $conn,
        string $seqTable,
        int $systemId,
        int $columnId,
        string $fieldCode,
        array $rule,
        \DateTimeInterface $now
    ): string {
        $ruleId = (string) ($rule['id'] ?? 'counter');
        $resetCycle = (string) ($rule['resetCycle'] ?? 'none');
        $periodKey = $this->resolvePeriodKey($resetCycle, $now);
        $initialValue = (int) ($rule['initialValue'] ?? 1);
        $next = $this->nextCounterValue($conn, $seqTable, $systemId, $columnId, $fieldCode, $ruleId, $periodKey, $initialValue);

        $fixedDigits = ($rule['fixedDigits'] ?? true) !== false;
        $digits = max(1, (int) ($rule['digits'] ?? 5));

        $text = (string) $next;

        return $fixedDigits ? str_pad($text, $digits, '0', STR_PAD_LEFT) : $text;
    }

    private function resolvePeriodKey(string $resetCycle, \DateTimeInterface $now): string
    {
        return match ($resetCycle) {
            'day' => $now->format('Ymd'),
            'month' => $now->format('Ym'),
            'year' => $now->format('Y'),
            default => 'none',
        };
    }

    /**
     * 原子取下一个计数值：行锁自增，行不存在则以起始值建行。
     * 并发下若插入命中唯一键冲突，回退为再次锁定自增，保证不重号。
     */
    private function nextCounterValue(
        string $conn,
        string $seqTable,
        int $systemId,
        int $columnId,
        string $fieldCode,
        string $ruleId,
        string $periodKey,
        int $initialValue
    ): int {
        // jdy2-audit: Z-185 atomic counter —— 一条 INSERT … ON DUPLICATE KEY UPDATE 取号；下面上游原来的写法不再执行
        return \App\Jdy2\SerialCounter::next($conn, $seqTable, $systemId, $columnId, $fieldCode, $ruleId, $periodKey, $initialValue);

        return DB::connection($conn)->transaction(function () use (
            $conn,
            $seqTable,
            $systemId,
            $columnId,
            $fieldCode,
            $ruleId,
            $periodKey,
            $initialValue
        ): int {
            $keys = [
                'system_id' => $systemId,
                'column_id' => $columnId,
                'field_code' => $fieldCode,
                'rule_id' => $ruleId,
                'period_key' => $periodKey,
            ];

            $row = DB::connection($conn)->table($seqTable)
                ->where($keys)
                ->lockForUpdate()
                ->first();

            if ($row !== null) {
                $next = (int) $row->current_value + 1;
                DB::connection($conn)->table($seqTable)
                    ->where('id', (int) $row->id)
                    ->update(['current_value' => $next, 'updated_at' => now()]);

                return $next;
            }

            $next = max(1, $initialValue);
            try {
                DB::connection($conn)->table($seqTable)->insert(array_merge($keys, [
                    'current_value' => $next,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]));

                return $next;
            } catch (QueryException $e) {
                // 并发首插冲突：改为锁定既有行自增。
                $existing = DB::connection($conn)->table($seqTable)
                    ->where($keys)
                    ->lockForUpdate()
                    ->first();
                if ($existing === null) {
                    throw $e;
                }
                $next = (int) $existing->current_value + 1;
                DB::connection($conn)->table($seqTable)
                    ->where('id', (int) $existing->id)
                    ->update(['current_value' => $next, 'updated_at' => now()]);

                return $next;
            }
        });
    }

    private function ensureSequenceTable(string $conn, string $table): void
    {
        if (Schema::connection($conn)->hasTable($table)) {
            return;
        }

        Schema::connection($conn)->create($table, function (Blueprint $t): void {
            $t->id();
            $t->unsignedInteger('system_id')->default(0);
            $t->unsignedInteger('column_id')->default(0);
            $t->string('field_code', 128);
            $t->string('rule_id', 64);
            $t->string('period_key', 32);
            $t->unsignedBigInteger('current_value')->default(0);
            $t->timestamps();
            $t->unique(
                ['system_id', 'column_id', 'field_code', 'rule_id', 'period_key'],
                'uk_serial_seq_scope'
            );
        });
    }

    private function hasValue(mixed $value): bool
    {
        if ($value === null) {
            return false;
        }
        if (is_string($value)) {
            return trim($value) !== '';
        }
        if (is_array($value)) {
            return $value !== [];
        }

        return true;
    }
}
