<?php

namespace App\Domain\Generation\Contract;

/**
 * 组装 POST /api/v1/forms/designer/definitions 的 schema 文档。
 *
 * 结构与前端 defaultFormSchema 一致：{ formSchema, fieldSchema, runtimeState }。
 * 蓝图里存的就是这份文档（外加 __ 前缀的中间态键），导入时剥掉中间态直接提交。
 */
class FormDocumentFactory
{
    /**
     * @param  array<int, array>  $fields  已规范化的扁平 fieldSchema
     */
    public static function make(string $title, array $fields): array
    {
        return [
            'formSchema' => [
                'title' => $title !== '' ? mb_substr($title, 0, 50) : '未命名表单',
                // 三列是设计器默认；字段默认宽度 1/3 正好贴合
                'layoutMode' => 'triple',
                'hiddenFieldPolicy' => 'recompute_on_hidden',
                'frontendCache' => false,
                'buttonConfig' => ['submit' => true, 'draft' => true],
                'externalStyle' => 'default',
                'frontendEvents' => 'default',
                // 我们发的是语义 code（customer_name），不占用设计器 field_N 的号段，
                // 所以水位留 0，用户后续在设计器加字段会从 field_1 开始
                'fieldCodeSeq' => 0,
            ],
            'fieldSchema' => array_values($fields),
            'runtimeState' => [
                'selectedFieldId' => null,
                'visibleFieldCount' => count(array_filter(
                    $fields,
                    static fn (array $f): bool => ($f['visible'] ?? true) && FieldTypeVocabulary::isDataBearing((string) ($f['type'] ?? '')),
                )),
            ],
        ];
    }

    /**
     * 剥掉蓝图中间态键（__targetFormKey / __mappingRules 等）。
     *
     * 这些键对设计器无意义，留着会被原样存进 Mongo 变成永久垃圾。
     *
     * @param  array<int, array>  $fields
     * @return array<int, array>
     */
    public static function stripInternalKeys(array $fields): array
    {
        return array_values(array_map(static function (array $field): array {
            $settings = $field['specialSettings'] ?? [];

            if (is_array($settings)) {
                foreach (array_keys($settings) as $key) {
                    if (is_string($key) && str_starts_with($key, '__')) {
                        unset($settings[$key]);
                    }
                }

                $field['specialSettings'] = $settings;
            }

            return $field;
        }, $fields));
    }
}
