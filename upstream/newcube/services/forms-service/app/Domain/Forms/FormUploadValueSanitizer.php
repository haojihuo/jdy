<?php

namespace App\Domain\Forms;

/**
 * 表单实例写入前剔除仍在上传中的附件/图片条目。
 *
 * 前端在文件上传完成前就把条目放进表单值（status=uploading，尚无文件 id 与下载地址），
 * 若此时提交会落下无法下载的半截记录。前端已在提交/存草稿时拦截，这里作为服务端兜底。
 * 只按条目自身的 status 判断，不依赖字段 schema，非上传类数组值不受影响。
 */
class FormUploadValueSanitizer
{
    private const STATUS_UPLOADING = 'uploading';

    /**
     * @param  array<string, mixed>  $values  root_values 或子表单行 values
     * @return array<string, mixed>
     */
    public function stripUploadingFiles(array $values): array
    {
        foreach ($values as $key => $value) {
            if (is_array($value) && array_is_list($value) && $this->hasUploadingItem($value)) {
                $values[$key] = array_values(array_filter(
                    $value,
                    fn (mixed $item): bool => ! $this->isUploadingItem($item)
                ));
            }
        }

        return $values;
    }

    /**
     * @param  array<string|int, mixed>  $subformValues  子表字段 id => 行列表
     * @return array<string|int, mixed>
     */
    public function stripUploadingFilesInSubforms(array $subformValues): array
    {
        foreach ($subformValues as $subformFieldId => $rows) {
            if (! is_array($rows)) {
                continue;
            }
            foreach ($rows as $index => $row) {
                if (is_array($row)) {
                    $rows[$index] = $this->stripUploadingFiles($row);
                }
            }
            $subformValues[$subformFieldId] = $rows;
        }

        return $subformValues;
    }

    /**
     * @param  array<int, mixed>  $items
     */
    private function hasUploadingItem(array $items): bool
    {
        foreach ($items as $item) {
            if ($this->isUploadingItem($item)) {
                return true;
            }
        }

        return false;
    }

    private function isUploadingItem(mixed $item): bool
    {
        return is_array($item) && ($item['status'] ?? null) === self::STATUS_UPLOADING;
    }
}
